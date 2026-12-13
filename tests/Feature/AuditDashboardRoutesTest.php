<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Data\MenuItem;
use Hashox\AuditTrail\Http\Controllers\AuditLogController;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Tests secure configurable dashboard routes and
 * controllers.
 *
 * Path/domain/name-prefix/middleware/register_routes take effect;
 * Default access = web + auth + the configured view permission;
 * Disabling package routes keeps controller reuse available;
 * Missing records 404; list/detail/diff enforce their own permissions;
 * Menu helpers return configured URL/permission; export landed,
 * restore stays behind its opt-in flag.
 *
 * Response-type note (supersession): the routed list/detail/diff
 * actions now return the themed Blade dashboard instead of the interim JSON
 * payload, so the HTML-facing evidence moved to
 * tests/Feature/TailwindDashboardTest and this file asserts the routing,
 * access and parameter-validation behavior plus the interim payload through
 * the still-public `AuditLogController::json()` action mounted on a host
 * route. Routes, middleware, permissions and the data
 * pipeline asserted here are unchanged.
 */
final class AuditDashboardRoutesTest extends TestCase
{
    private const MVP_ROUTES = ['audit-trail.index', 'audit-trail.show', 'audit-trail.diff'];

    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // Consumer-owned publishable stub, executed as `migrate` would after
        // publishing (anonymous class cached — re-require would re-declare).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    // ------------------------------------------------------------------
    // Configuration takes effect
    // ------------------------------------------------------------------

    public function test_default_routes_register_with_mvp_names_uris_and_domain_null(): void
    {
        $routes = $this->app['router']->getRoutes();

        foreach (self::MVP_ROUTES as $name) {
            self::assertNotNull($routes->getByName($name), "Route {$name} must be registered by default.");
        }

        self::assertSame('audit-trail', $routes->getByName('audit-trail.index')->uri());
        self::assertSame('audit-trail/{audit}', $routes->getByName('audit-trail.show')->uri());
        self::assertSame('audit-trail/{audit}/diff', $routes->getByName('audit-trail.diff')->uri());
        self::assertNull($routes->getByName('audit-trail.index')->getDomain(), 'No domain by default, so the route domain stays null.');
    }

    public function test_custom_path_and_name_prefix_take_effect(): void
    {
        $this->rebootPackageRoutes([
            'dashboard.path' => 'admin/audit-logs',
            'route_name_prefix' => 'audits',
        ]);

        $routes = $this->app['router']->getRoutes();

        self::assertNull($routes->getByName('audit-trail.index'), 'Old name prefix must be gone.');
        self::assertSame('admin/audit-logs', $routes->getByName('audits.index')->uri());
        self::assertSame('admin/audit-logs/{audit}/diff', $routes->getByName('audits.diff')->uri());
        self::assertSame('http://localhost/admin/audit-logs', route('audits.index'));
    }

    public function test_custom_domain_takes_effect(): void
    {
        $this->rebootPackageRoutes(['dashboard.domain' => 'admin.example.test']);

        $route = $this->app['router']->getRoutes()->getByName('audit-trail.index');

        self::assertSame('admin.example.test', $route->getDomain());

        // A request on another host must not match the domain-bound route.
        $this->actingAsUser();
        $this->get('http://localhost/audit-trail')->assertNotFound();
    }

    public function test_custom_middleware_replaces_the_default_stack(): void
    {
        // The configured list is the route middleware. `can:` proves
        // the custom stack is really mounted — a registered denying ability
        // blocks even though the package's own gate check would pass.
        $this->rebootPackageRoutes(['dashboard.middleware' => ['web', 'can:view-audit']]);
        $this->defineLoginRoute();

        Gate::define('view-audit', static fn (User $user): bool => false);
        $this->actingAsUser();

        $middleware = $this->app['router']->getRoutes()->getByName('audit-trail.index')->middleware();
        self::assertContains('can:view-audit', $middleware);
        self::assertNotContains('auth', $middleware);

        $this->get('/audit-trail')->assertForbidden();
    }

    public function test_register_routes_false_registers_no_package_route(): void
    {
        $this->rebootPackageRoutes(['register_routes' => false]);

        $names = array_keys($this->app['router']->getRoutes()->getRoutesByName());
        self::assertSame([], array_intersect(self::MVP_ROUTES, $names), 'No package route may exist.');

        $this->defineLoginRoute();
        $this->actingAsUser();
        $this->get('/audit-trail')->assertNotFound();
    }

    public function test_dashboard_disabled_and_master_switch_skip_route_registration(): void
    {
        $this->rebootPackageRoutes(['dashboard.enabled' => false, 'enabled' => true]);
        self::assertNull($this->app['router']->getRoutes()->getByName('audit-trail.index'), ' dashboard.enabled=false skips routes.');

        $this->rebootPackageRoutes(['dashboard.enabled' => true, 'enabled' => false]);
        self::assertNull($this->app['router']->getRoutes()->getByName('audit-trail.index'), ' enabled=false skips routes.');
    }

    public function test_runtime_config_flip_does_not_change_the_registered_table(): void
    {
        // known risk note: registration is boot-time only — a stale runtime
        // flip (or a stale route cache) never silently adds/removes routes;
        // the operator must re-boot (route:clear / route:cache).
        $this->assertTrue($this->app['router']->getRoutes()->getByName('audit-trail.index') !== null);

        config(['audit-trail.register_routes' => false, 'audit-trail.dashboard.path' => 'moved']);

        $this->assertTrue($this->app['router']->getRoutes()->getByName('audit-trail.index') !== null);
        self::assertSame('audit-trail', $this->app['router']->getRoutes()->getByName('audit-trail.index')->uri());
    }

    // ------------------------------------------------------------------
    // Default access: web + auth + configured view permission
    // ------------------------------------------------------------------

    public function test_default_group_carries_web_auth_and_the_access_seam(): void
    {
        $middleware = $this->app['router']->getRoutes()->getByName('audit-trail.index')->middleware();

        self::assertContains('web', $middleware, 'default stack.');
        self::assertContains('auth', $middleware, 'default stack.');
        self::assertContains('audit-trail.guest', $middleware, 'guest seam must ride the group.');
        self::assertContains('audit-trail.authorize:view', $middleware, 'per-action permission.');

        $detail = $this->app['router']->getRoutes()->getByName('audit-trail.show')->middleware();
        self::assertContains('audit-trail.authorize:view_detail', $detail);
    }

    public function test_guest_hits_the_auth_wall_by_default(): void
    {
        $this->defineLoginRoute();
        $this->seedAudit();

        // `auth` precedes the package seams, so a guest is redirected to the
        // host login route — never a data response.
        $this->asGuest();
        $this->get('/audit-trail')->assertRedirect('/login');
    }

    public function test_authenticated_user_gets_the_list_with_schema_and_meta(): void
    {
        $this->defineLoginRoute();
        $this->seedAudit(title: 'Alpha');
        $newest = $this->seedAudit(title: 'Beta');
        $this->actingAsUser();

        // The routed response is now HTML; the interim payload and
        // its schema/meta contract stay reachable through the public action.
        $this->defineJsonRoute();

        $this->getJson('/host/audit-json')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('schema.pagination.size_param', 'per_page')
            ->assertJsonPath('data.0.id', $newest->id);
    }

    public function test_registered_denying_view_gate_blocks_the_list(): void
    {
        $this->defineLoginRoute();
        Gate::define('audit-trail.view', static fn (User $user): bool => false);
        $this->actingAsUser();

        $response = $this->get('/audit-trail');

        $response->assertForbidden();
        $response->assertDontSee('Alpha', false);
    }

    public function test_guest_pair_config_opens_read_only_list_access(): void
    {
        // relaxation pair + allowlist: the effective middleware
        // drops `auth` (AuditConfig::routeMiddleware) and the guest
        // seam admits the allowlisted IP for GET only.
        $this->rebootPackageRoutes([
            'dashboard.middleware' => ['web'],
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['10.0.0.5'],
        ]);
        $this->seedAudit(title: 'Alpha');

        $this->asGuest();
        $middleware = $this->app['router']->getRoutes()->getByName('audit-trail.index')->middleware();
        self::assertNotContains('auth', $middleware, 'Only the conservative pair may drop auth.');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->get('/audit-trail')
            ->assertOk()
            ->assertSee('Showing 1 to 1 of 1 entries', false);

        // A non-allowlisted source stays denied.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->get('/audit-trail')
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Host route + controller reuse with package routes disabled
    // ------------------------------------------------------------------

    public function test_controller_is_reusable_on_a_host_route_with_package_routes_off(): void
    {
        $this->rebootPackageRoutes(['register_routes' => false]);
        $this->defineLoginRoute();

        // method 3: the public controller mounts into a host route;
        // the host owns the middleware stack (here: the package aliases).
        // `index` now answers HTML, `json` keeps the interim payload —
        // both are reusable without the package routes.
        $this->app['router']->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:view'])
            ->get('/host/audit-list', [AuditLogController::class, 'index'])
            ->name('host.audit-list');
        $this->app['router']->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:view'])
            ->get('/host/audit-json', [AuditLogController::class, 'json'])
            ->name('host.audit-json');

        $audit = $this->seedAudit(title: 'Alpha');
        $this->actingAsUser();

        $this->get('/host/audit-list')
            ->assertOk()
            ->assertSee('rec-1', false)
            ->assertSee('Showing 1 to 1 of 1 entries', false);

        $this->getJson('/host/audit-json')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $audit->id);
    }

    // ------------------------------------------------------------------
    // 404s and per-action permissions
    // ------------------------------------------------------------------

    public function test_missing_records_return_404_on_detail_and_diff(): void
    {
        $this->defineLoginRoute();
        $this->actingAsUser();

        $this->get('/audit-trail/999999')->assertNotFound();
        $this->get('/audit-trail/999999/diff')->assertNotFound();

        // Non-numeric segments never reach the bound model (whereNumber):
        // a not-yet-landed static route under the prefix cannot collide (risk
        // note). `/export` itself became a real route in v1.1.
        $this->get('/audit-trail/retention')->assertNotFound();
    }

    public function test_detail_permission_is_enforced_independently_of_view(): void
    {
        $this->defineLoginRoute();
        Gate::define('audit-trail.view', static fn (User $user): bool => true);
        Gate::define('audit-trail.view-detail', static fn (User $user): bool => false);

        $audit = $this->seedAudit(title: 'Alpha');
        $this->actingAsUser();

        $this->get('/audit-trail')->assertOk();
        $this->get('/audit-trail/' . $audit->id)->assertForbidden();
        $this->get('/audit-trail/' . $audit->id . '/diff')->assertForbidden();
    }

    public function test_detail_and_diff_render_the_sanitized_record(): void
    {
        $this->defineLoginRoute();
        $audit = $this->seedAudit(title: 'Alpha');
        $this->actingAsUser();

        // Detail/diff are themed pages now — the sanitized old/new
        // values must be present, and the record must not leak anything the
        // display surface hides (the seeded row carries no user/IP columns).
        $this->get('/audit-trail/' . $audit->id)
            ->assertOk()
            ->assertSee('old-title', false)
            ->assertSee('Alpha', false)
            ->assertSee('rec-1', false);

        $this->get('/audit-trail/' . $audit->id . '/diff')
            ->assertOk()
            ->assertSee('old-title', false)
            ->assertSee('Alpha', false);
    }

    public function test_list_honors_validated_search_and_pagination(): void
    {
        $this->defineLoginRoute();
        $this->seedAudit(title: 'Alpha', recordId: 'rec-alpha');
        $this->seedAudit(title: 'Beta', recordId: 'rec-beta');
        $this->actingAsUser();

        // The controller consumes the seam end-to-end: search narrows
        // (columns include auditable_id) and per_page bounds the page;
        // a malformed sort is still rejected with 422 before any render.
        // Owner decision 2026-12-12 (session list state): a GET with query
        // params syncs them into the session, so the independent-parameter
        // probe runs first on a clean session; the search probe then rides
        // the synced per_page/sort state and still narrows to 1 of 1.
        $this->get('/audit-trail?per_page=1&sort=oldest')
            ->assertOk()
            ->assertSee('Showing 1 to 1 of 2 entries', false);

        $this->get('/audit-trail?search=rec-alpha')
            ->assertOk()
            ->assertSee('rec-alpha', false)
            ->assertSee('Showing 1 to 1 of 1 entries', false)
            ->assertDontSee('rec-beta', false);

        $this->getJson('/audit-trail?sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    // ------------------------------------------------------------------
    // Menu helper data; export landed, restore still flag-bound
    // ------------------------------------------------------------------

    public function test_the_export_route_lands_and_no_restore_route_does(): void
    {
        $names = array_keys($this->app['router']->getRoutes()->getRoutesByName());

        self::assertSame(self::MVP_ROUTES, array_values(array_intersect($names, self::MVP_ROUTES)));

        // superseded the v1.0 "no export route" guard: ships
        // `export.enabled` on, so the export route is part of the default
        // surface. Restore stays opt-in-off, so it still may not
        // appear here.
        self::assertSame(
            ['audit-trail.export'],
            array_values(array_filter(
                $names,
                static fn (string $name): bool => str_contains($name, 'export') || str_contains($name, 'restore'),
            )),
            'Only export landed ; restore stays behind its flag.',
        );
        self::assertNotNull($this->app['router']->getRoutes()->getByName('audit-trail.export'));

        $this->defineLoginRoute();
        $this->actingAsUser();
        $this->post('/audit-trail/1/restore')->assertNotFound();
        $this->get('/audit-trail/export')->assertOk();
    }

    public function test_menu_helper_returns_configured_url_and_permission(): void
    {
        $this->actingAsUser();

        $item = \Hashox\AuditTrail\menu();

        self::assertInstanceOf(MenuItem::class, $item);
        self::assertSame('Audit Trail', $item->label);
        self::assertSame('http://localhost/audit-trail', $item->url);
        self::assertSame('audit-trail.view', $item->permission);
        self::assertSame('history', $item->icon);
    }

    public function test_menu_helper_follows_custom_prefix_and_permission_name(): void
    {
        $this->rebootPackageRoutes([
            'dashboard.path' => 'admin/audit-logs',
            'permissions.view' => 'custom.view-audit',
        ]);
        $this->actingAsUser();

        $item = \Hashox\AuditTrail\menu();

        self::assertInstanceOf(MenuItem::class, $item);
        self::assertSame('http://localhost/admin/audit-logs', $item->url);
        self::assertSame('custom.view-audit', $item->permission);
    }

    public function test_menu_helper_is_null_when_denied_or_disabled(): void
    {
        Gate::define('audit-trail.view', static fn (User $user): bool => false);
        $this->actingAsUser();
        self::assertNull(\Hashox\AuditTrail\menu(), 'A registered denying ability hides the menu.');

        $this->rebootPackageRoutes(['register_routes' => false]);
        Gate::define('audit-trail.view', static fn (User $user): bool => true);
        $this->actingAsUser();
        self::assertNull(\Hashox\AuditTrail\menu(), 'No package routes → no package menu entry.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Apply route-config overrides and re-register the package routes — the
     * code-level equivalent of "edit config, then clear the route cache"
     * (QA note). Route registration reads config once at provider boot, so
     * the table is wiped, the AuditConfig singleton is reset to the new
     * values, and a fresh provider instance re-runs the registration.
     *
     * (refreshApplication() is NOT usable here: Testbench's migration
     * processors roll back against the already-recreated in-memory DB.)
     *
     * @param  array<string, mixed>  $overrides
     */
    private function rebootPackageRoutes(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            config(['audit-trail.' . $key => $value]);
        }

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());

        // The provider boot reads the AuditConfig singleton — drop it so the
        // re-registration (and every later middleware resolution) sees the
        // new values instead of the stale snapshot.
        $this->app->forgetInstance(AuditConfig::class);

        (new AuditTrailServiceProvider($this->app))->boot();

        // A real app (and a normal Testbench boot) refreshes route-name
        // lookups in a booted() callback (RouteServiceProvider) or via
        // route:cache AFTER every provider has registered its routes, so
        // fluent ->name() suffixes resolve. This manual re-boot runs after
        // the app already booted — those callbacks will not re-fire — so the
        // test mirrors the framework and refreshes the lookups itself.
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * The package owns no login route; an `auth` redirect needs the host's own,
     * so the suite declares a placeholder here.
     */
    private function defineLoginRoute(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
    }

    /**
     * Mounts the interim payload action on a host route. This supersedes the
     * earlier setup: the package's own `index` route answers HTML now, so the
     * JSON contract evidence runs through method-3 reuse.
     */
    private function defineJsonRoute(): void
    {
        $this->app['router']->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:view'])
            ->get('/host/audit-json', [AuditLogController::class, 'json'])
            ->name('host.audit-json');
    }

    private function seedAudit(string $title = 'Alpha', string $recordId = 'rec-1'): Audit
    {
        $audit = Audit::newFromEvent([
            'event' => 'updated',
            'auditable_type' => 'App\\Model\\Thing',
            'auditable_id' => $recordId,
            'old_values' => ['title' => 'old-title'],
            'new_values' => ['title' => $title],
            'changed_fields' => ['title'],
            'created_at' => '2026-11-25 09:00:00',
        ]);

        $audit->save();

        return $audit;
    }
}
