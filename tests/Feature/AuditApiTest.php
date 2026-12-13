<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Tests the disabled-by-default JSON API
 * (the API-and-tenant decision — the frozen contract).
 *
 * No API route registers unless `api.enabled` is true, and a stale route
 * table cannot keep a disabled API reachable (request-time re-check).
 * The configured prefix, `api.middleware` stack, per-operation ability
 * guard and `api.pagination_limit` ceiling are all enforced.
 * The five operations match the OpenAPI envelope/schema and reuse the
 * *identical* web filter/sort/pagination, masking and export predicates
 * (parity is proven against the dashboard request class and the web
 * export artifact, never a hand-copied expectation).
 * Permissions, masking and tenant isolation answer exactly like the
 * dashboard seams (AuditGate, AuditValueSanitizer, TenantContext).
 * Validation, unauthorized, forbidden, missing and disabled responses
 * are generic and reveal no stored data, FQCN or secret.
 *
 * The suite turns `api.enabled` on in {@see self::defineEnvironment()} (routes
 * register at boot); scenarios that need a different switch/prefix rebuild the
 * route table through {@see self::rebootRoutes()}, the code-level equivalent of
 * "set config, then rebuild the route cache". Every caller is an authenticated
 * principal — the API carries no `web`/guest seam — so guests are asserted to
 * fail closed with 401. `app.debug` is off so error bodies render exactly as a
 * production host would (the leak assertions are meaningful only then).
 */
final class AuditApiTest extends TestCase
{
    private static ?object $baseMigration = null;

    private bool $probeRegistered = false;

    /**
     * Enable the opt-in JSON API before the provider boots and pin the
     * rendering timezone/debug so the schema and leak assertions are
     * deterministic. The full `api` sub-array is written because the
     * provider's `mergeConfigFrom()` is a shallow `array_merge` — a partial
     * key here would drop its siblings.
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
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The read paths query the real audit table, so the publishable
        // consumer stub runs exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: start from the shipped defaults
        // with the API on, tenancy off and the resolver static cleared.
        ApiTestTenantResolver::$current = null;

        $this->packageConfig([
            'enabled' => true,
            'api.enabled' => true,
            'api.prefix' => 'api/audit-trail',
            'api.middleware' => ['auth', 'api'],
            'api.pagination_limit' => 50,
            'dashboard.enabled' => true,
            'permissions.enabled' => true,
            'permissions.view' => 'audit-trail.view',
            'permissions.view_detail' => 'audit-trail.view-detail',
            'permissions.export' => 'audit-trail.export',
            'export.enabled' => true,
            'export.formats' => ['csv', 'json'],
            'export.max_rows' => 5000,
            'export.permission_required' => true,
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
            'models' => [],
            'restore.enabled' => false,
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Disabled by default; no reachable surface while off
    // ------------------------------------------------------------------

    public function test_no_api_route_registers_while_the_api_is_disabled(): void
    {
        // Flip the shipped default (off) and rebuild the route table: none of
        // the five names may exist, and the URL is a generic 404.
        $this->rebootRoutes(['api.enabled' => false]);

        $names = array_keys($this->app['router']->getRoutes()->getRoutesByName());

        foreach ($this->apiRouteNames() as $name) {
            self::assertNotContains($name, $names, "{$name} must not register while api.enabled is false.");
        }

        $this->actingAsUser();
        $this->getJson('/api/audit-trail/logs')->assertNotFound();
    }

    public function test_a_stale_route_table_cannot_keep_a_disabled_api_reachable(): void
    {
        // Routes registered at boot (api.enabled was true). Flip the switch OFF
        // WITHOUT rebuilding — the request-time re-check must still 404, so a
        // stale `route:cache` never leaves a disabled API reachable.
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->packageConfig(['api.enabled' => false]);

        $this->getJson(route('audit-trail.api.index'))->assertNotFound();
        $this->getJson(route('audit-trail.api.show', ['id' => $audit->id]))->assertNotFound();
        $this->getJson(route('audit-trail.api.export', ['format' => 'json']))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Prefix, middleware, ability guard, pagination limit
    // ------------------------------------------------------------------

    public function test_the_five_operations_register_under_the_configured_prefix_names_and_middleware(): void
    {
        $routes = $this->app['router']->getRoutes();

        $expected = [
            'audit-trail.api.index' => ['api/audit-trail/logs', 'audit-trail.authorize:view'],
            'audit-trail.api.model-history' => ['api/audit-trail/model/{type}/{id}', 'audit-trail.authorize:view'],
            'audit-trail.api.user-activity' => ['api/audit-trail/user/{type}/{id}', 'audit-trail.authorize:view'],
            'audit-trail.api.export' => ['api/audit-trail/export', 'audit-trail.authorize:export'],
            'audit-trail.api.show' => ['api/audit-trail/logs/{id}', 'audit-trail.authorize:view_detail'],
        ];

        foreach ($expected as $name => [$uri, $ability]) {
            $route = $routes->getByName($name);

            self::assertNotNull($route, "{$name} must register while api.enabled is true.");
            self::assertSame($uri, $route->uri(), "{$name} carries the configured prefix.");
            self::assertSame(['GET', 'HEAD'], $route->methods(), 'Every API operation is a safe GET.');

            $middleware = $route->gatherMiddleware();
            self::assertContains('auth', $middleware, 'The api.middleware auth guard is applied.');
            self::assertContains('api', $middleware, 'The api.middleware api group is applied.');
            self::assertContains($ability, $middleware, "{$name} enforces its ability.");
            self::assertNotContains('web', $middleware, 'The API never carries the web group (no session, no CSRF).');
        }
    }

    public function test_a_custom_prefix_is_honored(): void
    {
        $this->rebootRoutes(['api.prefix' => 'v2/audit']);

        $route = $this->app['router']->getRoutes()->getByName('audit-trail.api.index');
        self::assertNotNull($route);
        self::assertSame('v2/audit/logs', $route->uri(), 'Api.prefix drives the mount point.');

        $this->actingAsUser();
        $this->seedAudit();
        $this->getJson('/v2/audit/logs')->assertOk();
    }

    public function test_the_default_pagination_limit_caps_per_page_below_the_query_ceiling(): void
    {
        $this->actingAsUser();
        $this->seedBulk(60);

        // Default page size is api.pagination_limit (50), not the dashboard 25.
        $response = $this->getJson(route('audit-trail.api.index'))->assertOk();
        self::assertSame(50, $response->json('meta.per_page'), 'The default page size is api.pagination_limit.');
        self::assertCount(50, $response->json('data'));
        self::assertSame(60, $response->json('meta.total'));

        // A per_page above the API cap (50) — yet within the frozen query
        // ceiling (100) — is rejected, proving the API cap is the tighter one.
        $this->getJson(route('audit-trail.api.index', ['per_page' => 100]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_a_configured_pagination_limit_lowers_the_cap(): void
    {
        // pagination_limit is read live by the request seam, so no rebuild is
        // needed; a lower cap both sets the default and rejects larger sizes.
        $this->packageConfig(['api.pagination_limit' => 5]);
        $this->actingAsUser();
        $this->seedBulk(20);

        $response = $this->getJson(route('audit-trail.api.index'))->assertOk();
        self::assertSame(5, $response->json('meta.per_page'), 'Api.pagination_limit lowers the default page size.');

        $this->getJson(route('audit-trail.api.index', ['per_page' => 6]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    // ------------------------------------------------------------------
    // Five operations, OpenAPI schema, web filter parity
    // ------------------------------------------------------------------

    public function test_index_returns_the_envelope_and_the_dashboard_row_set(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['auditable_id' => 'P-1']);
        $this->seedAudit(['auditable_id' => 'P-2']);
        $this->seedAudit(['auditable_id' => 'P-3']);

        $response = $this->getJson(route('audit-trail.api.index'))->assertOk();
        $json = $response->json();

        self::assertSame(['data', 'meta', 'links'], array_keys($json), 'The list envelope is {data, meta, links}.');
        self::assertSame(
            ['current_page', 'per_page', 'total', 'last_page', 'from', 'to'],
            array_keys($json['meta']),
            'Meta carries the paginator facts (no tenant_id while isolation is off).',
        );
        self::assertSame(['self', 'first', 'last', 'prev', 'next'], array_keys($json['links']));
        self::assertSame(3, $json['meta']['total']);
        self::assertSame(1, $json['meta']['from']);
        self::assertSame(3, $json['meta']['to']);

        // Parity is proven against the dashboard's own request class, never a
        // hand-copied expectation (the API-and-tenant decision).
        self::assertSame(
            $this->dashboardIds([]),
            array_column($json['data'], 'auditable_id'),
            'The API list is the dashboard row set, in the same order.',
        );
    }

    public function test_index_serializes_created_at_as_iso8601_utc(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['created_at' => '2026-03-04 05:06:07']);

        $data = $this->getJson(route('audit-trail.api.index'))->assertOk()->json('data');

        self::assertSame('2026-03-04T05:06:07Z', $data[0]['created_at'], 'API reads emit ISO-8601 UTC, independent of the host timezone.');
    }

    public function test_index_honors_the_shared_filter_vocabulary(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['auditable_id' => 'C-1', 'source' => 'console']);
        $this->seedAudit(['auditable_id' => 'H-1', 'source' => 'http']);

        $query = ['source' => 'console'];
        $apiIds = array_column($this->getJson(route('audit-trail.api.index', $query))->assertOk()->json('data'), 'auditable_id');

        self::assertSame(['C-1'], $apiIds);
        self::assertSame($this->dashboardIds($query), $apiIds, 'The API applies the identical filter predicate as the dashboard.');
    }

    public function test_show_returns_one_entry_with_the_frozen_column_schema(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit(['auditable_id' => 'DETAIL-1']);

        $response = $this->getJson(route('audit-trail.api.show', ['id' => $audit->id]))->assertOk();
        $json = $response->json();

        self::assertSame(['data', 'links'], array_keys($json), 'The detail envelope is {data, links}.');
        self::assertSame(ExportAuditLogs::COLUMNS, array_keys($json['data']), 'The resource schema is the frozen  column order (== the export columns).');
        self::assertArrayNotHasKey('checksum', $json['data'], 'The unwritten checksum seam never reaches the wire.');
        self::assertSame('DETAIL-1', $json['data']['auditable_id']);
        self::assertSame($audit->id, $json['data']['id']);
        self::assertStringEndsWith('/api/audit-trail/logs/' . $audit->id, $json['links']['self']);
    }

    public function test_model_history_returns_only_the_requested_record(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['auditable_type' => ApiTestSubject::class, 'auditable_id' => '7']);
        $this->seedAudit(['auditable_type' => ApiTestSubject::class, 'auditable_id' => '8']);

        $response = $this->getJson(route('audit-trail.api.model-history', ['type' => ApiTestSubject::class, 'id' => '7']))->assertOk();

        self::assertSame(['data', 'meta', 'links'], array_keys($response->json()));
        self::assertSame(['7'], array_column($response->json('data'), 'auditable_id'), 'History is scoped to the exact type+id pair (web parity).');
        self::assertSame(1, $response->json('meta.total'));
    }

    public function test_user_activity_returns_only_the_requested_actor_and_honors_guard(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_id' => 5, 'user_type' => User::class, 'guard' => 'web', 'auditable_id' => 'U5-WEB']);
        $this->seedAudit(['user_id' => 5, 'user_type' => User::class, 'guard' => 'api', 'auditable_id' => 'U5-API']);
        $this->seedAudit(['user_id' => 6, 'user_type' => User::class, 'guard' => 'web', 'auditable_id' => 'U6-WEB']);

        $all = $this->getJson(route('audit-trail.api.user-activity', ['type' => User::class, 'id' => '5']))->assertOk();
        $allIds = array_column($all->json('data'), 'auditable_id');
        sort($allIds);
        self::assertSame(['U5-API', 'U5-WEB'], $allIds, 'Activity is scoped to the exact actor identity (web parity).');

        $webOnly = $this->getJson(route('audit-trail.api.user-activity', ['type' => User::class, 'id' => '5', 'guard' => 'web']))->assertOk();
        self::assertSame(['U5-WEB'], array_column($webOnly->json('data'), 'auditable_id'), 'The validated guard filter narrows the actor.');
    }

    public function test_export_streams_the_same_artifact_as_the_web_export(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['auditable_id' => 'EXP-1', 'source' => 'console']);
        $this->seedAudit(['auditable_id' => 'EXP-2', 'source' => 'http']);

        $apiBody = $this->getJson(route('audit-trail.api.export', ['format' => 'json']))->assertOk()->streamedContent();
        $webBody = $this->get(route('audit-trail.export') . '?format=json')->assertOk()->streamedContent();

        // The API-and-tenant decision: the export operation delegates to the frozen
        // artifact unchanged, so the API and web documents are identical.
        self::assertSame($this->jsonRows($webBody), $this->jsonRows($apiBody), 'The API export is the web export artifact.');

        $ids = array_column($this->jsonRows($apiBody), 'auditable_id');
        sort($ids);
        self::assertSame(['EXP-1', 'EXP-2'], $ids);
    }

    // ------------------------------------------------------------------
    // Permissions, masking, tenant isolation match the dashboard
    // ------------------------------------------------------------------

    public function test_a_denied_view_ability_is_forbidden_on_the_list(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();
        $this->seedAudit();

        // The same AuditGate seam the dashboard uses (the API-and-tenant decision): a denied
        // ability is a generic 403 with no ability list or record content.
        $response = $this->getJson(route('audit-trail.api.index'))->assertForbidden();
        self::assertNull($response->json('data'), 'A forbidden response carries no resource payload.');
    }

    public function test_view_detail_gates_show_while_view_still_allows_the_list(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => true);
        Gate::define('audit-trail.view-detail', static fn (): bool => false);
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $this->getJson(route('audit-trail.api.index'))->assertOk();
        $this->getJson(route('audit-trail.api.show', ['id' => $audit->id]))->assertForbidden();
    }

    public function test_the_export_ability_gates_export(): void
    {
        Gate::define('audit-trail.export', static fn (): bool => false);
        $this->actingAsUser();
        $this->seedAudit();

        $this->getJson(route('audit-trail.api.export', ['format' => 'json']))->assertForbidden();
    }

    public function test_hidden_and_masked_values_never_reach_the_wire(): void
    {
        $this->packageConfig(['masked_fields' => ['salary']]);
        $this->actingAsUser();
        $audit = $this->seedAudit([
            'auditable_id' => 'MASK-1',
            'old_values' => ['password' => 'secret-placeholder', 'salary' => 'RAW-SALARY-999', 'title' => 'old'],
            'new_values' => ['password' => 'secret-placeholder', 'salary' => 'RAW-SALARY-999', 'title' => 'new'],
            'changed_fields' => ['password', 'salary', 'title'],
        ]);

        $response = $this->getJson(route('audit-trail.api.show', ['id' => $audit->id]))->assertOk();
        $data = $response->json('data');

        // The hidden+excluded name is gone from every value column.
        self::assertArrayNotHasKey('password', $data['new_values']);
        self::assertArrayNotHasKey('password', $data['old_values']);
        self::assertNotContains('password', $data['changed_fields']);

        // The masked name keeps its key but never its raw value.
        self::assertArrayHasKey('salary', $data['new_values']);
        self::assertNotSame('RAW-SALARY-999', $data['new_values']['salary']);
        self::assertSame('new', $data['new_values']['title'], 'A normal field is untouched.');

        // Neither secret appears anywhere in the serialized response — the
        // resource renders through the identical sanitizer pass as the web.
        $body = $response->getContent();
        self::assertStringNotContainsString('secret-placeholder', $body);
        self::assertStringNotContainsString('RAW-SALARY-999', $body);
    }

    public function test_index_is_tenant_scoped_and_reports_the_scope(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $this->seedAudit(['auditable_id' => 'ACME-1', 'tenant_id' => 'acme']);
        $this->seedAudit(['auditable_id' => 'GLOBEX-1', 'tenant_id' => 'globex']);
        $this->asTenant('acme');

        $response = $this->getJson(route('audit-trail.api.index'))->assertOk();

        self::assertSame(['ACME-1'], array_column($response->json('data'), 'auditable_id'), 'The list inherits the one isolation predicate (the API-and-tenant decision).');
        self::assertSame('acme', $response->json('meta.tenant_id'), 'Meta reports the read scope so a client can verify it.');
        self::assertStringNotContainsString('GLOBEX-1', $response->getContent(), "Another tenant's row must never serialize.");
    }

    public function test_model_history_user_activity_and_export_are_tenant_scoped(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $this->seedAudit(['auditable_type' => ApiTestSubject::class, 'auditable_id' => '7', 'tenant_id' => 'acme', 'url' => '/acme']);
        $this->seedAudit(['auditable_type' => ApiTestSubject::class, 'auditable_id' => '7', 'tenant_id' => 'globex', 'url' => '/globex']);
        $this->seedAudit(['user_id' => 5, 'user_type' => User::class, 'tenant_id' => 'acme', 'auditable_id' => 'A5']);
        $this->seedAudit(['user_id' => 5, 'user_type' => User::class, 'tenant_id' => 'globex', 'auditable_id' => 'G5']);
        $this->asTenant('acme');

        $history = $this->getJson(route('audit-trail.api.model-history', ['type' => ApiTestSubject::class, 'id' => '7']))->assertOk();
        self::assertSame(['/acme'], array_column($history->json('data'), 'url'), 'Model history is tenant-bounded.');

        $activity = $this->getJson(route('audit-trail.api.user-activity', ['type' => User::class, 'id' => '5']))->assertOk();
        self::assertSame(['A5'], array_column($activity->json('data'), 'auditable_id'), 'User activity is tenant-bounded.');

        $rows = $this->jsonRows($this->getJson(route('audit-trail.api.export', ['format' => 'json']))->assertOk()->streamedContent());
        self::assertSame(['acme', 'acme'], array_column($rows, 'tenant_id'), 'Export is tenant-bounded and carries the tenant column (the API-and-tenant decision).');
    }

    public function test_show_of_another_tenant_record_is_a_404(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $other = $this->seedAudit(['tenant_id' => 'globex']);
        $this->asTenant('acme');

        // The API-and-tenant decision: a cross-tenant record is a 404, never a 403 —
        // another tenant's row existence is not disclosed.
        $this->getJson(route('audit-trail.api.show', ['id' => $other->id]))->assertNotFound();
    }

    public function test_a_null_scope_caller_is_denied_403(): void
    {
        $this->enableTenancy();
        $this->actingAsUser();
        $mine = $this->seedAudit(['tenant_id' => 'acme']);
        $this->asTenant(null);

        // Isolation on but the caller resolves to no tenant: fail closed on both
        // the FormRequest path (list) and the record path (show), the API-and-tenant decision.
        $this->getJson(route('audit-trail.api.index'))->assertForbidden();
        $this->getJson(route('audit-trail.api.show', ['id' => $mine->id]))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Generic, non-leaking error responses
    // ------------------------------------------------------------------

    public function test_a_guest_is_denied_401_on_every_operation(): void
    {
        $this->asGuest();
        $this->seedAudit();

        // The API carries no guest seam (the API-and-tenant decision): every caller must be
        // an authenticated principal, so the auth guard fails closed with 401.
        $this->getJson(route('audit-trail.api.index'))->assertUnauthorized();
        $this->getJson(route('audit-trail.api.show', ['id' => 1]))->assertUnauthorized();
        $this->getJson(route('audit-trail.api.model-history', ['type' => ApiTestSubject::class, 'id' => '1']))->assertUnauthorized();
        $this->getJson(route('audit-trail.api.user-activity', ['type' => User::class, 'id' => '1']))->assertUnauthorized();
        $this->getJson(route('audit-trail.api.export', ['format' => 'json']))->assertUnauthorized();
    }

    public function test_validation_errors_are_generic_and_leak_nothing(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['auditable_id' => 'SECRET-REC']);

        $response = $this->getJson(route('audit-trail.api.index', ['sort' => 'bogus', 'per_page' => 9999]))->assertStatus(422);
        $response->assertJsonValidationErrors(['sort', 'per_page']);

        // A rejected request echoes only field errors, never stored data.
        self::assertStringNotContainsString('SECRET-REC', $response->getContent());
        self::assertNull($response->json('data'));
    }

    public function test_a_missing_record_is_a_generic_404(): void
    {
        $this->actingAsUser();

        $response = $this->getJson(route('audit-trail.api.show', ['id' => 999999]))->assertNotFound();

        // The API-and-tenant decision: one generic 404 — no id echo, no FQCN, no trace.
        $body = $response->getContent();
        self::assertStringNotContainsString('999999', $body);
        self::assertStringNotContainsString('Audit', $body);
        self::assertNull($response->json('data'));
    }

    public function test_an_unresolvable_type_or_non_numeric_id_is_a_generic_404(): void
    {
        $this->actingAsUser();
        $this->seedAudit();

        // A non-audited / non-existent subject type never resolves and never
        // echoes the value (reused verbatim by the API).
        $this->getJson(route('audit-trail.api.model-history', ['type' => 'Not\\A\\Real\\Model', 'id' => '1']))->assertNotFound();

        // The actor label words can never resolve as an identity.
        $this->getJson(route('audit-trail.api.user-activity', ['type' => 'guest', 'id' => '1']))->assertNotFound();

        // A non-numeric actor id is outside the identity shape.
        $this->getJson(route('audit-trail.api.user-activity', ['type' => User::class, 'id' => 'abc']))->assertNotFound();

        // The {id} numeric constraint keeps a non-numeric detail id off the
        // show route entirely — a generic 404, not a model-not-found echo.
        $this->getJson('/api/audit-trail/logs/abc')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return list<string> the five API route names (the API-and-tenant decision). */
    private function apiRouteNames(): array
    {
        return [
            'audit-trail.api.index',
            'audit-trail.api.show',
            'audit-trail.api.model-history',
            'audit-trail.api.user-activity',
            'audit-trail.api.export',
        ];
    }

    /**
     * Re-register the package routes after a config flip — the code-level
     * equivalent of "set the value, then rebuild the route cache" (mirrors
     * AuditExportTest::bootExportRoutes / TenantIsolationTest::bootRestore).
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

        // The route table was rebuilt, so the probe route is gone too.
        $this->probeRegistered = false;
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
            'tenant.resolver' => ApiTestTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        ApiTestTenantResolver::$current = $tenant;
    }

    /**
     * The visible dashboard row ids for the same parameters, produced by the
     * list-page request class (validation, normalization and pagination
     * included) through a probe route registered once per test. This is the
     * parity oracle: the API must return the identical row set.
     *
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function dashboardIds(array $query): array
    {
        if (! $this->probeRegistered) {
            $this->probeRegistered = true;

            Route::middleware(['web', 'auth'])->get('/_probe/dashboard', static function (AuditListRequest $request): array {
                return $request->auditQuery()->paginate()->getCollection()->pluck('auditable_id')->all();
            })->name('probe.dashboard');
            $this->app['router']->getRoutes()->refreshNameLookups();
        }

        $response = $this->get('/_probe/dashboard?' . http_build_query($query));
        $response->assertOk();

        return array_values(array_map('strval', $response->json() ?? []));
    }

    /**
     * Seed one audit row. Timestamps rise with a monotonic per-call sequence so
     * the `newest` sort has one deterministic answer across tests.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAudit(array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => ApiTestSubject::class,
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

    /**
     * Bulk seed without N individual Eloquent writes (pagination-cap tests).
     * Ids and timestamps rise together, so the sort is deterministic.
     */
    private function seedBulk(int $count): void
    {
        $rows = [];

        foreach (range(1, $count) as $n) {
            $rows[] = [
                'event' => 'updated',
                'auditable_type' => ApiTestSubject::class,
                'auditable_id' => sprintf('BULK-%05d', $n),
                'old_values' => json_encode(['title' => 'old ' . $n]),
                'new_values' => json_encode(['title' => 'new ' . $n]),
                'changed_fields' => json_encode(['title']),
                'created_at' => sprintf('2026-01-01 %02d:%02d:00', intdiv($n, 60) % 24, $n % 60),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table((string) config('audit-trail.table_name'))->insert($chunk);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonRows(string $body): array
    {
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        return $decoded['data'] ?? [];
    }
}

/**
 * A controllable {@see TenantResolver} fixture: the current tenant is a static
 * the test flips per scenario, so the real provider binding (config →
 * container) is exercised end to end. Reset in setUp; never holds a secret.
 * Uniquely named to avoid a redeclaration clash with TenantIsolationTest's
 * resolver fixture in the shared Feature namespace.
 */
final class ApiTestTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * An audited fixture subject so the model-history `{type}` segment resolves
 * through the {@see Auditable} trait (convention: no table, no rows —
 * the history surface reads only `audit_logs`). Uniquely named to avoid a
 * redeclaration clash in the shared Feature namespace.
 */
class ApiTestSubject extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'api_test_subjects';
}
