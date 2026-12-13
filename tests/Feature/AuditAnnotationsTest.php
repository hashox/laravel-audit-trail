<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;

/**
 * Tests the optional audit-comment and audit-tag
 * surface — five authorized API operations plus the theme-neutral
 * `<x-audit-trail::audit.annotations>` component. Annotations ship
 * OUTSIDE every earlier release: the routes register only while `api.enabled`
 * AND `annotations.enabled` (default **false**) are both on, so a default install
 * creates the inert tables and reads/writes nothing.
 *
 * An authorized principal creates a comment (201) carrying its author +
 * timestamp metadata, and lists the comments on one record.
 * Tags attach/detach against the configurable `annotations.tags.allowed`
 * taxonomy (`Rule::in`); a value outside it is a 422, attach is idempotent
 * and capped per record by `annotations.tags.max_per_audit`.
 * Guests fail closed (401) on every operation; a denied `annotate` ability
 * forbids writes (403) while a denied `view_detail` forbids reads (403).
 * The parent record is tenant-gated BEFORE any annotation row is touched:
 * a cross-tenant annotation is one generic 404, a null scope is a 403, and
 * stored annotations inherit the record's tenant.
 * Comment/tag output is escaped by the shared component under either
 * theme, and no annotation route exists while the feature is disabled.
 *
 * The suite turns both switches on in {@see self::defineEnvironment()} (routes
 * register at boot); the disabled-route scenario rebuilds the table through
 * {@see self::rebootRoutes()} — the code-level equivalent of "set config, then
 * rebuild the route cache". `app.debug` is off so error bodies render exactly as
 * a production host would (the non-leak assertions are meaningful then).
 */
final class AuditAnnotationsTest extends TestCase
{
    private static ?object $baseMigration = null;

    private static ?object $annotationMigration = null;

    /**
     * Enable the opt-in JSON API and the annotation surface before the provider
     * boots, and pin the rendering timezone/debug so the schema and leak
     * assertions are deterministic. Both sub-arrays are written whole because the
     * provider's `mergeConfigFrom()` is a shallow `array_merge` — a partial key
     * here would drop its siblings.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.debug', false);
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('audit-trail.api', [
            'enabled' => true,
            'prefix' => 'api/audit-trail',
            'middleware' => ['auth', 'api'],
            'pagination_limit' => 50,
        ]);
        $app['config']->set('audit-trail.annotations', [
            'enabled' => true,
            'comments' => ['max_length' => 2000],
            'tags' => [
                'allowed' => ['billing', 'security', 'content', 'pricing', 'user-data'],
                'max_per_audit' => 10,
            ],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The parent audit rows live in the real audit table, and the annotation
        // rows in the two derived runtime tables, so both migrations run exactly
        // as `migrate` would (anonymous classes cached — a re-require would
        // re-declare them). The runtime migration is `hasTable`-guarded, so an
        // auto-load plus this explicit `up()` can never double-create.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        self::$annotationMigration ??= (require __DIR__ . '/../../database/migrations-runtime/2026_12_11_000001_create_audit_comments_and_tags.php');
        self::$annotationMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: start from the shipped defaults
        // with the API + annotations on, tenancy off and the resolver cleared.
        AnnotationTestTenantResolver::$current = null;

        $this->packageConfig([
            'enabled' => true,
            'api.enabled' => true,
            'api.prefix' => 'api/audit-trail',
            'api.middleware' => ['auth', 'api'],
            'api.pagination_limit' => 50,
            'annotations.enabled' => true,
            'annotations.comments.max_length' => 2000,
            'annotations.tags.allowed' => ['billing', 'security', 'content', 'pricing', 'user-data'],
            'annotations.tags.max_per_audit' => 10,
            'permissions.enabled' => true,
            'permissions.view' => 'audit-trail.view',
            'permissions.view_detail' => 'audit-trail.view-detail',
            'permissions.annotate' => 'audit-trail.annotate',
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'models' => [],
        ]);
    }

    // ------------------------------------------------------------------
    // Comments: create + list with author and timestamp metadata
    // ------------------------------------------------------------------

    public function test_an_authorized_user_creates_and_lists_a_comment_with_author_metadata(): void
    {
        $user = $this->actingAsUser(['name' => 'Auditor One']);
        $audit = $this->seedAudit();

        $created = $this->postJson(
            route('audit-trail.api.comments.store', ['id' => $audit->id]),
            ['body' => 'Reviewed and approved.'],
        )->assertCreated();

        $data = $created->json('data');
        self::assertSame('Reviewed and approved.', $data['body'], 'The body round-trips verbatim.');
        self::assertSame($audit->id, $data['audit_id'], 'The comment is bound to the parent record.');
        self::assertSame($user->getAuthIdentifier(), $data['user_id'], 'The author is the authenticated principal, never a client-supplied identity.');
        self::assertSame('Auditor One', $data['user_name'], 'Author metadata carries the resolved display name.');
        self::assertNotNull($data['created_at'], 'A timestamp is recorded.');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', (string) $data['created_at'], 'Created_at is ISO-8601 UTC.');

        $list = $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))->assertOk();
        self::assertSame(1, $list->json('meta.count'), 'The list reports the one stored comment.');
        self::assertSame(['Reviewed and approved.'], array_column($list->json('data'), 'body'));
        self::assertSame(['Auditor One'], array_column($list->json('data'), 'user_name'));
    }

    public function test_a_comment_body_over_the_configured_max_length_is_rejected(): void
    {
        // known risk "unmoderated comment content": the only content control is
        // the length bound, read live from annotations.comments.max_length.
        $this->packageConfig(['annotations.comments.max_length' => 10]);
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->postJson(
            route('audit-trail.api.comments.store', ['id' => $audit->id]),
            ['body' => 'this body is far too long'],
        )->assertStatus(422)->assertJsonValidationErrors('body');

        // A missing body is likewise rejected — never stored as an empty note.
        $this->postJson(route('audit-trail.api.comments.store', ['id' => $audit->id]), [])
            ->assertStatus(422)->assertJsonValidationErrors('body');
    }

    // ------------------------------------------------------------------
    // Tags: attach/detach against a configurable taxonomy
    // ------------------------------------------------------------------

    public function test_tags_attach_and_detach_within_the_configured_taxonomy(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $attach = $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'billing'])
            ->assertCreated();
        self::assertSame(['billing'], array_column($attach->json('data'), 'tag'), 'Attach returns the resulting tag set.');

        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'security'])->assertCreated();

        $list = $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))->assertOk();
        self::assertSame(['billing', 'security'], array_column($list->json('data'), 'tag'), 'The list is the attached taxonomy set, stably ordered.');

        $detach = $this->deleteJson(route('audit-trail.api.tags.detach', ['id' => $audit->id, 'tag' => 'billing']))->assertOk();
        self::assertSame(['security'], array_column($detach->json('data'), 'tag'), 'Detach removes exactly the named tag and returns the remaining set.');
    }

    public function test_a_tag_outside_the_taxonomy_is_rejected(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        // The closed vocabulary (Rule::in) is the taxonomy-growth control: an
        // unlisted value is a 422 and is never stored.
        $response = $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'not-in-taxonomy'])
            ->assertStatus(422);
        $response->assertJsonValidationErrors('tag');

        $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))
            ->assertOk()
            ->assertJsonPath('meta.count', 0);
    }

    public function test_attach_is_idempotent_and_capped_per_record(): void
    {
        // A narrower taxonomy + cap so the growth bound is reachable in a few
        // calls (known risk "tag taxonomy grows without controls").
        $this->packageConfig([
            'annotations.tags.allowed' => ['billing', 'security', 'content'],
            'annotations.tags.max_per_audit' => 2,
        ]);
        $this->actingAsUser();
        $audit = $this->seedAudit();
        $route = route('audit-trail.api.tags.attach', ['id' => $audit->id]);

        $this->postJson($route, ['tag' => 'billing'])->assertCreated();

        // A replayed attach of the same tag is a no-op (unique arbiter) — 200,
        // never a duplicate row.
        $this->postJson($route, ['tag' => 'billing'])->assertOk();
        $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))
            ->assertOk()
            ->assertJsonPath('meta.count', 1);

        $this->postJson($route, ['tag' => 'security'])->assertCreated();

        // The record is now at the cap (2); a further distinct tag is a 422.
        $this->postJson($route, ['tag' => 'content'])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Guests and unauthorized users cannot touch annotations
    // ------------------------------------------------------------------

    public function test_a_guest_is_denied_on_every_annotation_operation(): void
    {
        $this->asGuest();
        $audit = $this->seedAudit();

        // The API carries no guest seam (the API-and-tenant decision): the auth guard fails
        // closed with 401 before any ability or tenant check runs.
        $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))->assertUnauthorized();
        $this->postJson(route('audit-trail.api.comments.store', ['id' => $audit->id]), ['body' => 'x'])->assertUnauthorized();
        $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))->assertUnauthorized();
        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'billing'])->assertUnauthorized();
        $this->deleteJson(route('audit-trail.api.tags.detach', ['id' => $audit->id, 'tag' => 'billing']))->assertUnauthorized();
    }

    public function test_a_denied_annotate_ability_forbids_writes_while_reads_stay_on_view_detail(): void
    {
        // Writes are gated by the dedicated permissions.annotate ability; reads
        // reuse view_detail. Denying only `annotate` forbids writes but still
        // lets an authorized reader list existing annotations.
        Gate::define('audit-trail.annotate', static fn (): bool => false);
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->postJson(route('audit-trail.api.comments.store', ['id' => $audit->id]), ['body' => 'blocked'])
            ->assertForbidden();
        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'billing'])
            ->assertForbidden();
        $this->deleteJson(route('audit-trail.api.tags.detach', ['id' => $audit->id, 'tag' => 'billing'])
        )->assertForbidden();

        $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))->assertOk();
        $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))->assertOk();
    }

    public function test_a_denied_view_detail_ability_forbids_annotation_reads(): void
    {
        Gate::define('audit-trail.view-detail', static fn (): bool => false);
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))->assertForbidden();
        $this->getJson(route('audit-trail.api.tags.index', ['id' => $audit->id]))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Tenant isolation on annotations and the parent record
    // ------------------------------------------------------------------

    public function test_a_cross_tenant_annotation_attempt_is_a_generic_404(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $other = $this->seedAudit(['tenant_id' => 'globex']);
        $this->asTenant('acme');

        // The parent record is tenant-gated before any annotation row is
        // touched, so a cross-tenant attempt is one 404 that discloses no
        // existence (the API-and-tenant decision) — on reads AND writes alike.
        $this->getJson(route('audit-trail.api.comments.index', ['id' => $other->id]))->assertNotFound();
        $this->postJson(route('audit-trail.api.comments.store', ['id' => $other->id]), ['body' => 'x'])->assertNotFound();
        $this->getJson(route('audit-trail.api.tags.index', ['id' => $other->id]))->assertNotFound();
        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $other->id]), ['tag' => 'billing'])->assertNotFound();
    }

    public function test_a_null_scope_caller_is_denied_403_on_annotations(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $mine = $this->seedAudit(['tenant_id' => 'acme']);
        $this->asTenant(null);

        // Isolation on but the caller resolves to no tenant: fail closed (403)
        // on both the read and write annotation paths (the API-and-tenant decision).
        $this->getJson(route('audit-trail.api.comments.index', ['id' => $mine->id]))->assertForbidden();
        $this->postJson(route('audit-trail.api.comments.store', ['id' => $mine->id]), ['body' => 'x'])->assertForbidden();
    }

    public function test_stored_annotations_inherit_the_parent_record_tenant(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $audit = $this->seedAudit(['tenant_id' => 'acme']);
        $this->asTenant('acme');

        $this->postJson(route('audit-trail.api.comments.store', ['id' => $audit->id]), ['body' => 'scoped note'])->assertCreated();
        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'billing'])->assertCreated();

        $comments = \Illuminate\Support\Facades\DB::table(config('audit-trail.table_name') . '_comments')->get();
        $tags = \Illuminate\Support\Facades\DB::table(config('audit-trail.table_name') . '_tags')->get();

        self::assertSame(['acme'], $comments->pluck('tenant_id')->all(), 'A comment carries the parent record tenant.');
        self::assertSame(['acme'], $tags->pluck('tenant_id')->all(), 'A tag carries the parent record tenant.');

        // The list reports the read scope so a client can verify isolation.
        $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))
            ->assertOk()
            ->assertJsonPath('meta.tenant_id', 'acme');
    }

    // ------------------------------------------------------------------
    // Escaped output under either theme; disabled by default
    // ------------------------------------------------------------------

    public function test_comment_and_tag_output_is_escaped_under_both_themes(): void
    {
        $comments = [[
            'body' => '<script>alert(1)</script>',
            'user_name' => '<b>Attacker</b>',
            'created_at' => '2026-03-04T05:06:07Z',
        ]];
        $tags = [['tag' => '<img src=x onerror=alert(2)>']];

        foreach (['tailwind', 'bootstrap'] as $theme) {
            $this->packageConfig(['ui.theme' => $theme]);

            // The component-frame syntax both themes and a custom host resolve
            // (`<x-audit-trail::audit.annotations>`, theming.md). The
            // markup is theme-neutral (only `at-*` classes), so it renders the
            // same escaped semantics under either theme.
            $html = Blade::render(
                '<x-audit-trail::audit.annotations :comments="$comments" :tags="$tags" />',
                ['comments' => $comments, 'tags' => $tags],
            );

            self::assertStringContainsString('class="at-annotations"', $html, "the shared component renders under the {$theme} theme.");
            self::assertStringNotContainsString('<script>alert(1)</script>', $html, "no live script under {$theme}.");
            self::assertStringNotContainsString('<img src=x onerror=alert(2)>', $html, "no live tag markup under {$theme}.");
            self::assertStringNotContainsString('<b>Attacker</b>', $html, "the author name is escaped under {$theme}.");
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html, "the body is escaped text under {$theme}.");
            self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html, "the tag is escaped text under {$theme}.");
        }
    }

    public function test_the_component_renders_localized_empty_states(): void
    {
        $html = view('audit-trail::components.audit.annotations', ['comments' => [], 'tags' => []])->render();

        // Localized empty states from the frozen messages
        // namespace — no hardcoded English, no comment/tag rows.
        self::assertStringContainsString(trans('audit-trail::messages.no_comments'), $html);
        self::assertStringContainsString(trans('audit-trail::messages.no_tags'), $html);
        self::assertStringNotContainsString('<article', $html);
    }

    public function test_no_annotation_route_registers_while_the_feature_is_disabled(): void
    {
        // Flip the shipped default (off) and rebuild the route table: none of the
        // five annotation names may exist, and the URL is a generic 404 — the
        // default-boot inventory is unchanged while annotations.enabled is false.
        $this->rebootRoutes(['annotations.enabled' => false]);

        $names = array_keys($this->app['router']->getRoutes()->getRoutesByName());

        foreach ($this->annotationRouteNames() as $name) {
            self::assertNotContains($name, $names, "{$name} must not register while annotations.enabled is false.");
        }

        $this->actingAsUser();
        $audit = $this->seedAudit();
        $this->getJson('/api/audit-trail/logs/' . $audit->id . '/comments')->assertNotFound();
        $this->postJson('/api/audit-trail/logs/' . $audit->id . '/comments', ['body' => 'x'])->assertNotFound();
    }

    public function test_a_stale_route_table_cannot_keep_disabled_annotations_reachable(): void
    {
        // Routes registered at boot (annotations on). Flip the switch OFF WITHOUT
        // rebuilding — the request-time re-check must still 404, so a stale
        // `route:cache` never leaves a disabled annotation surface reachable.
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->packageConfig(['annotations.enabled' => false]);

        $this->getJson(route('audit-trail.api.comments.index', ['id' => $audit->id]))->assertNotFound();
        $this->postJson(route('audit-trail.api.comments.store', ['id' => $audit->id]), ['body' => 'x'])->assertNotFound();
        $this->postJson(route('audit-trail.api.tags.attach', ['id' => $audit->id]), ['tag' => 'billing'])->assertNotFound();
    }

    public function test_a_missing_parent_record_is_a_generic_404(): void
    {
        $this->actingAsUser();

        $response = $this->getJson(route('audit-trail.api.comments.index', ['id' => 999999]))->assertNotFound();

        // The API-and-tenant decision: one generic 404 — no id echo, no FQCN, no trace.
        $body = $response->getContent();
        self::assertStringNotContainsString('999999', $body);
        self::assertStringNotContainsString('Audit', $body);
    }

    // ------------------------------------------------------------------
    // Helpers (mirror AuditApiTest's harness conventions)
    // ------------------------------------------------------------------

    /** @return list<string> the five annotation route names. */
    private function annotationRouteNames(): array
    {
        return [
            'audit-trail.api.comments.index',
            'audit-trail.api.comments.store',
            'audit-trail.api.tags.index',
            'audit-trail.api.tags.attach',
            'audit-trail.api.tags.detach',
        ];
    }

    /**
     * Re-register the package routes after a config flip — the code-level
     * equivalent of "set the value, then rebuild the route cache".
     *
     * @param  array<string, mixed>  $overrides
     */
    private function rebootRoutes(array $overrides = []): void
    {
        $this->packageConfig($overrides);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * Dot-key config writes: a list override replaces the shipped list instead
     * of merging index by index. Anything caching a config snapshot is dropped.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('audit-trail.' . $key, $value);
        }

        $this->app->forgetInstance(AuditConfig::class);
        $this->app->forgetInstance(AuditGate::class);
        $this->app->forgetInstance(ExportAuditLogs::class);
    }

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
            'tenant.resolver' => AnnotationTestTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        AnnotationTestTenantResolver::$current = $tenant;
    }

    /**
     * Seed one audit row (the annotation parent). Timestamps rise with a
     * monotonic per-call sequence so ordering is deterministic across tests.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAudit(array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => AnnotationTestSubject::class,
            'auditable_id' => 'REC-' . $sequence,
            'old_values' => ['title' => 'old ' . $sequence],
            'new_values' => ['title' => 'new ' . $sequence],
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
            'tenant_id' => null,
            'created_at' => Carbon::parse('2026-01-01 00:00:00')->addSeconds($sequence)->format('Y-m-d H:i:s'),
        ], $attributes));

        $audit->save();

        return $audit;
    }
}

/**
 * A controllable {@see TenantResolver} fixture: the current tenant is a static
 * the test flips per scenario, so the real provider binding (config →
 * container) is exercised end to end. Reset in setUp; never holds a secret.
 * Uniquely named to avoid a redeclaration clash in the shared Feature namespace.
 */
final class AnnotationTestTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * An audited fixture subject so a seeded row has a valid `auditable_type`
 * (the annotation surface reads only the parent id/tenant, never the subject
 * table — convention: no table, no rows). Uniquely named to avoid a
 * redeclaration clash in the shared Feature namespace.
 */
class AnnotationTestSubject extends Model
{
    /** @var string */
    protected $table = 'annotation_test_subjects';
}
