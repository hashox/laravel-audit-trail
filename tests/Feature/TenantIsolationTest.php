<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\TenantContext;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Schema;

/**
 * Tests tenant capture, global isolation and filtering
 * (`tenant_id`; the API-and-tenant decision — the frozen contract).
 *
 * The runtime migration is additive/idempotent and never reassigns an
 * existing row's tenant.
 * Capture resolves the tenant by the API-and-tenant decision's precedence
 * (context > resolver > subject attribute > null) for authenticated,
 * system/console, queue and null-tenant events; a throwing resolver
 * degrades to null (fail-safe, never mis-attribution).
 * Every package read path (list, model-history, user-activity incl. the
 * cached actor label, export) composes the one isolation predicate.
 * No client-supplied tenant parameter can widen or redirect the scope;
 * isolation is composed server-side only, and a null-scope caller on an
 * isolated deployment is denied (403, fail-closed).
 * Cross-tenant direct URLs (show/diff/restore) are a 404, never a 403,
 * so another tenant's row existence is not disclosed.
 *
 * Tenancy is OFF by default (the API-and-tenant decision); the disabled-regression test
 * proves the shipped v1.1 behavior is untouched (context passthrough only, no
 * read scoping). Browser-level QA is asserted here at the HTTP
 * contract level; the manual visual pass is reported not-run in the handoff.
 */
final class TenantIsolationTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The read paths query the real audit table, so the publishable
        // consumer stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: start from the shipped defaults,
        // tenancy OFF, and the resolver static cleared.
        FixedTenantResolver::$current = null;

        $this->packageConfig([
            'models' => [],
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
            'failure.mode' => 'report',
            'permissions.view' => 'audit-trail.view',
            'permissions.view_detail' => 'audit-trail.view-detail',
            'permissions.export' => 'audit-trail.export',
            'permissions.restore' => 'audit-trail.restore',
            'export.enabled' => true,
            'export.formats' => ['csv', 'json'],
            'export.max_rows' => 5000,
            'export.permission_required' => true,
            'restore.enabled' => false,
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Capture precedence (the API-and-tenant decision)
    // ------------------------------------------------------------------

    public function test_capture_precedence_is_context_then_resolver_then_model_then_null(): void
    {
        $this->enableTenancy();
        $tenants = app(TenantContext::class);

        $subject = $this->makeArticle();
        $subject->setAttribute('tenant_id', 'model-tenant');
        $bare = $this->makeArticle();

        // 1. explicit caller context beats everything.
        $this->asTenant('resolver-tenant');
        self::assertSame('context-tenant', $tenants->resolveForCapture(['tenant_id' => 'context-tenant'], $subject));

        // 2. resolver next.
        self::assertSame('resolver-tenant', $tenants->resolveForCapture([], $subject));

        // 3. subject model attribute next (resolver null).
        $this->asTenant(null);
        self::assertSame('model-tenant', $tenants->resolveForCapture([], $subject));

        // 4. null when nothing resolves.
        self::assertNull($tenants->resolveForCapture([], $bare));
    }

    public function test_capture_is_caller_passthrough_only_while_tenancy_is_disabled(): void
    {
        // Tenancy OFF (setUp default): an explicit context still stores, but the
        // resolver/subject chain never runs — the shipped v1.1 behavior.
        $this->packageConfig(['tenant.resolver' => FixedTenantResolver::class]);
        $this->app->forgetInstance(TenantResolver::class);
        $this->asTenant('resolver-tenant');

        $subject = $this->makeArticle();
        $subject->setAttribute('tenant_id', 'model-tenant');

        $tenants = app(TenantContext::class);
        self::assertSame('ctx', $tenants->resolveForCapture(['tenant_id' => 'ctx'], $subject));
        self::assertNull($tenants->resolveForCapture([], $subject), 'Disabled tenancy must not consult the resolver or the model.');
    }

    public function test_a_throwing_resolver_degrades_capture_to_null_and_never_mis_attributes(): void
    {
        $this->enableTenancy(['resolver' => ThrowingTenantResolver::class]);

        $subject = $this->makeArticle();
        $subject->setAttribute('tenant_id', 'model-tenant');

        // A broken resolver falls through to the subject attribute, then null —
        // it never stores a wrong tenant (the console/backfill risk).
        self::assertSame('model-tenant', app(TenantContext::class)->resolveForCapture([], $subject));

        $bare = $this->makeArticle();
        self::assertNull(app(TenantContext::class)->resolveForCapture([], $bare));
    }

    public function test_the_manager_stores_the_resolved_tenant_end_to_end(): void
    {
        $this->enableTenancy();
        $this->asTenant('acme');

        $article = $this->makeArticle(['title' => 'Alpha']);
        $audit = app(AuditManager::class)->recordCustom('updated', $article, ['title' => 'Alpha'], ['title' => 'Beta']);

        self::assertInstanceOf(Audit::class, $audit);
        self::assertSame('acme', $audit->tenant_id, 'The captured row carries the resolved tenant.');
        self::assertSame('acme', Audit::query()->find($audit->id)->tenant_id);
    }

    public function test_an_explicit_context_tenant_wins_over_the_resolver_end_to_end(): void
    {
        $this->enableTenancy();
        $this->asTenant('acme');

        $article = $this->makeArticle(['title' => 'Alpha']);
        $audit = app(AuditManager::class)->recordCustom('updated', $article, ['title' => 'Alpha'], ['title' => 'Beta'], ['tenant_id' => 'globex']);

        self::assertSame('globex', $audit?->tenant_id, 'Caller context is the top of the precedence chain.');
    }

    // ------------------------------------------------------------------
    // Every read path composes the one isolation predicate
    // ------------------------------------------------------------------

    public function test_the_list_shows_only_the_current_tenant_rows(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);
        $this->seedAudit('globex', ['auditable_id' => 'GLOBEX-1']);
        $this->asTenant('acme');

        $html = $this->get(route('audit-trail.index'))->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'The list is tenant-bounded.');
        self::assertStringContainsString('ACME-1', $html);
        self::assertStringNotContainsString('GLOBEX-1', $html, 'Another tenant\'s row must never render.');
    }

    public function test_model_history_is_tenant_scoped(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $this->seedAudit('acme', ['auditable_type' => TenantIsolationPost::class, 'auditable_id' => '7', 'url' => '/acme']);
        $this->seedAudit('globex', ['auditable_type' => TenantIsolationPost::class, 'auditable_id' => '7', 'url' => '/globex']);
        $this->asTenant('acme');

        $html = $this->get(route('audit-trail.model-history', ['type' => TenantIsolationPost::class, 'id' => '7']))
            ->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'History is tenant-bounded.');
        self::assertStringNotContainsString('/globex', $html);
    }

    public function test_user_activity_is_tenant_scoped_and_the_cached_actor_does_not_leak(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        // Same actor id in both tenants; the OTHER tenant's row is more recent
        // and carries a distinctive cached name — an unscoped cachedActor() read
        // would surface it in this tenant's heading.
        $this->seedAudit('acme', [
            'user_id' => 5, 'user_type' => User::class, 'user_name' => 'Acme Actor',
            'created_at' => '2026-11-25 09:00:00',
        ]);
        $this->seedAudit('globex', [
            'user_id' => 5, 'user_type' => User::class, 'user_name' => 'Globex Actor',
            'created_at' => '2026-11-26 09:00:00',
        ]);
        $this->asTenant('acme');

        $html = $this->get(route('audit-trail.user-activity', ['type' => User::class, 'id' => 5]))
            ->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'Activity is tenant-bounded.');
        self::assertStringContainsString('Activity for Acme Actor', $html);
        self::assertStringNotContainsString('Globex Actor', $html, 'The cached actor label must not cross the tenant boundary.');
    }

    public function test_export_is_tenant_scoped_and_carries_the_tenant_column(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);
        $this->seedAudit('globex', ['auditable_id' => 'GLOBEX-1']);
        $this->asTenant('acme');

        $body = $this->get('/audit-trail/export?format=json')->assertOk()->streamedContent();
        $rows = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['data'];

        self::assertSame(['ACME-1'], array_column($rows, 'auditable_id'), 'Export is tenant-bounded.');
        self::assertSame(['acme'], array_column($rows, 'tenant_id'), 'Tenant_id joins the export columns.');
    }

    // ------------------------------------------------------------------
    // Cross-tenant record routes are a 404, never a 403
    // ------------------------------------------------------------------

    public function test_show_of_another_tenant_record_is_a_404(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $other = $this->seedAudit('globex');
        $this->asTenant('acme');

        $this->get(route('audit-trail.show', ['audit' => $other->id]))->assertNotFound();
    }

    public function test_diff_of_another_tenant_record_is_a_404(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $other = $this->seedAudit('globex');
        $this->asTenant('acme');

        $this->get(route('audit-trail.diff', ['audit' => $other->id]))->assertNotFound();
    }

    public function test_show_of_the_callers_own_record_succeeds(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $mine = $this->seedAudit('acme');
        $this->asTenant('acme');

        $this->get(route('audit-trail.show', ['audit' => $mine->id]))->assertOk();
    }

    public function test_restore_of_another_tenant_record_is_a_404_and_writes_nothing(): void
    {
        $this->enableTenancy();
        $this->bootRestore();
        $this->actingAsUser();

        $other = $this->seedAudit('globex', ['auditable_type' => Article::class, 'auditable_id' => '999']);
        $this->asTenant('acme');

        $this->post(route('audit-trail.restore', ['audit' => $other->id]), ['confirm' => 'RESTORE'])->assertNotFound();
        self::assertSame(0, Audit::query()->where('event', 'restored')->count(), 'A cross-tenant restore must never write.');
    }

    // ------------------------------------------------------------------
    // Null-scope fails closed; no client tenant parameter exists
    // ------------------------------------------------------------------

    public function test_a_null_scope_caller_is_denied_403_on_the_list(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $this->seedAudit('acme');
        $this->asTenant(null);

        // Isolation is on but the caller resolves to no tenant: fail closed.
        $this->get(route('audit-trail.index'))->assertForbidden();
    }

    public function test_a_null_scope_caller_is_denied_403_on_a_record_route(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $mine = $this->seedAudit('acme');
        $this->asTenant(null);

        $this->get(route('audit-trail.show', ['audit' => $mine->id]))->assertForbidden();
    }

    public function test_a_client_supplied_tenant_parameter_never_widens_the_scope(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);
        $this->seedAudit('globex', ['auditable_id' => 'GLOBEX-1']);
        $this->asTenant('acme');

        // There is no tenant filter parameter — a smuggled one is ignored
        // and the server-composed scope still binds the result to the caller.
        $html = $this->get(route('audit-trail.index') . '?tenant_id=globex&tenant=globex')->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html);
        self::assertStringNotContainsString('GLOBEX-1', $html);
    }

    // ------------------------------------------------------------------
    // Null-tenant rows hidden by default, opt-in via include_null
    // ------------------------------------------------------------------

    public function test_null_tenant_rows_are_hidden_by_default_and_shown_with_include_null(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();

        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);
        $this->seedAudit(null, ['auditable_id' => 'LEGACY-1']);
        $this->asTenant('acme');

        $hidden = $this->get(route('audit-trail.index'))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $hidden, 'A pre-tenancy null row is hidden by default.');
        self::assertStringNotContainsString('LEGACY-1', $hidden);

        $this->packageConfig(['tenant.include_null' => true]);
        $shown = $this->get(route('audit-trail.index'))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 2 of 2 entries', $shown, 'include_null re-admits null-tenant rows.');
        self::assertStringContainsString('LEGACY-1', $shown);
    }

    // ------------------------------------------------------------------
    // Disabled regression — shipped v1.1 behavior is untouched
    // ------------------------------------------------------------------

    public function test_disabled_tenancy_shows_every_row_and_stores_context_passthrough(): void
    {
        // Tenancy OFF (setUp default): no scoping, every row visible.
        $this->actingAsUser();
        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);
        $this->seedAudit('globex', ['auditable_id' => 'GLOBEX-1']);
        $this->seedAudit(null, ['auditable_id' => 'LEGACY-1']);

        $html = $this->get(route('audit-trail.index'))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 3 of 3 entries', $html, 'Disabled tenancy applies no read scope.');

        // A record route is reachable regardless of stored tenant.
        $other = Audit::query()->where('auditable_id', 'GLOBEX-1')->firstOrFail();
        $this->get(route('audit-trail.show', ['audit' => $other->id]))->assertOk();
    }

    // ------------------------------------------------------------------
    // The runtime migration is additive, idempotent, non-reassigning
    // ------------------------------------------------------------------

    public function test_the_runtime_migration_adds_the_tenant_index_idempotently(): void
    {
        $table = (string) config('audit-trail.table_name');
        self::assertFalse(Schema::hasIndex($table, 'audit_tenant_index'), 'The base stub ships no tenant index ( optional).');

        $migration = require __DIR__ . '/../../database/migrations-runtime/2026_11_30_000001_add_tenant_index_to_audit_logs_table.php';
        $migration->up();
        self::assertTrue(Schema::hasIndex($table, 'audit_tenant_index'), 'The additive index lands.');

        // A second run is a guarded no-op (hosts that added their own index).
        $migration->up();
        self::assertTrue(Schema::hasIndex($table, 'audit_tenant_index'));

        $migration->down();
        self::assertFalse(Schema::hasIndex($table, 'audit_tenant_index'), 'down() reverses exactly this addition.');
    }

    public function test_the_migration_never_reassigns_existing_rows(): void
    {
        $this->seedAudit(null, ['auditable_id' => 'LEGACY-1']);
        $this->seedAudit('acme', ['auditable_id' => 'ACME-1']);

        $migration = require __DIR__ . '/../../database/migrations-runtime/2026_11_30_000001_add_tenant_index_to_audit_logs_table.php';
        $migration->up();

        self::assertNull(Audit::query()->where('auditable_id', 'LEGACY-1')->value('tenant_id'), 'A null row stays null.');
        self::assertSame('acme', Audit::query()->where('auditable_id', 'ACME-1')->value('tenant_id'), 'An existing tenant is untouched.');
    }

    // ------------------------------------------------------------------
    // Provider binding + tenant-agnostic privacy commands
    // ------------------------------------------------------------------

    public function test_the_provider_binds_the_configured_resolver_and_defaults_to_null(): void
    {
        $this->packageConfig(['tenant.resolver' => FixedTenantResolver::class]);
        $this->app->forgetInstance(TenantResolver::class);
        self::assertInstanceOf(FixedTenantResolver::class, app(TenantResolver::class));

        // No/invalid resolver degrades to a null-resolver — app() always resolves.
        $this->packageConfig(['tenant.resolver' => null]);
        $this->app->forgetInstance(TenantResolver::class);
        $fallback = app(TenantResolver::class);
        self::assertInstanceOf(TenantResolver::class, $fallback);
        self::assertNull($fallback->resolve());
    }

    public function test_prune_stays_tenant_agnostic(): void
    {
        $this->enableTenancy();
        $this->asTenant('acme');

        // The API-and-tenant decision: privacy commands are cross-cutting; a current tenant
        // must never narrow them (the console/backfill risk).
        $this->seedAudit('acme', ['created_at' => '2020-01-01 00:00:00']);
        $this->seedAudit('globex', ['created_at' => '2020-01-01 00:00:00']);
        $this->seedAudit(null, ['created_at' => '2020-01-01 00:00:00']);

        $this->artisan('audit-trail:prune', ['--days' => 1, '--force' => true, '--no-interaction' => true])->assertSuccessful();

        self::assertSame(0, Audit::query()->count(), 'Prune deletes across every tenant regardless of the current scope.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Turn tenancy on and point it at the controllable test resolver (the real
     * provider binding path — `tenant.resolver` is read at resolution time).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableTenancy(array $overrides = []): void
    {
        $this->packageConfig(array_merge([
            'tenant.enabled' => true,
            'tenant.resolver' => FixedTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        // The resolver singleton reads config lazily; drop any resolved copy so
        // the new binding takes effect this test.
        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        FixedTenantResolver::$current = $tenant;
    }

    /**
     * Enable restore and re-register the package routes (the code-level
     * equivalent of "set restore.enabled, then rebuild the route cache";
     * mirrors RestoreAuditTest::bootRestore — refreshNameLookups is required
     * because this runs after the app has booted).
     */
    private function bootRestore(): void
    {
        $this->packageConfig(['restore.enabled' => true]);
        $this->app->forgetInstance(AuditConfig::class);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    private function packageConfig(array $overrides): void
    {
        $config = [];

        foreach ($overrides as $key => $value) {
            data_set($config, $key, $value);
        }

        $this->app['config']->set('audit-trail', array_replace_recursive((array) config('audit-trail'), $config));
        $this->app->forgetInstance(AuditConfig::class);
    }

    /**
     * Seed one audit row with an explicit tenant. `$tenant === null` produces a
     * pre-tenancy/legacy-shaped row (the API-and-tenant decision).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAudit(?string $tenant, array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => Article::class,
            'auditable_id' => 'REC-' . $sequence,
            'old_values' => ['title' => 'old'],
            'new_values' => ['title' => 'new'],
            'changed_fields' => ['title'],
            'user_id' => null,
            'user_type' => null,
            'user_name' => null,
            'user_email' => null,
            'ip_address' => '203.0.113.9',
            'url' => '/probe/' . $sequence,
            'method' => 'POST',
            'source' => 'http',
            'guard' => 'web',
            'tenant_id' => $tenant,
            'created_at' => '2026-11-25 09:00:00',
        ], $attributes));

        $audit->save();

        return $audit;
    }
}

/**
 * A controllable {@see TenantResolver} fixture: the current tenant is a static
 * the test flips per scenario, so the real provider binding (config →
 * container) is exercised end to end. Reset in setUp; never holds a secret.
 */
final class FixedTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * A resolver that always throws, to prove the queue decision's failure semantics: a
 * broken resolver never takes down a capture or a read (it degrades to null).
 */
final class ThrowingTenantResolver implements TenantResolver
{
    public function resolve(): int|string|null
    {
        throw new \RuntimeException('tenant backend unavailable');
    }
}

/**
 * An audited fixture subject so the model-history `{type}` segment resolves
 * through the {@see Auditable} trait (convention: no table, no rows —
 * the history page reads only `audit_logs`).
 */
class TenantIsolationPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'tenant_isolation_posts';
}
