<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Http\Middleware\AuthorizeAuditAccess;
use Hashox\AuditTrail\Http\Middleware\ValidateGuestAccess;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Policies\AuditLogPolicy;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Facades\Gate;

/**
 * Tests authentication + configurable Gate/Policy
 * permissions and optional, disabled-by-default,
 * read-only guest access with token/IP restrictions and leak-free denials.
 *
 * The dashboard routes land in a later, so the middleware aliases
 * registered by the provider are exercised through probe routes — the same
 * pipeline (`audit-trail.guest` → `audit-trail.authorize`) the routing tests
 * will mount on the defaults.
 *
 * Token values here are non-secret placeholders (a deliberate safeguard); every "denies"
 * test doubles as an leak check via the record/token markers.
 */
final class AuditAccessControlTest extends TestCase
{
    private const TOKEN = 'guest-token-placeholder';

    private const LEAK_MARKER = 'record-body-leak-marker';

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
    // Login required, guest denied by default
    // ------------------------------------------------------------------

    public function test_guest_is_denied_by_default_and_denial_reveals_nothing(): void
    {
        $this->seedAudit();
        $this->registerProbes();

        $response = $this->get('/_probe/list');

        $response->assertStatus(403);
        $this->assertDenialRevealsNothing($response);
    }

    public function test_default_config_requires_authentication_end_to_end(): void
    {
        // The shipped default middleware keeps `auth` (safe default);
        // a guest hitting the default group never reaches the action route.
        // Authenticate's guest redirect needs the host's `login` route — the
        // package owns no login route, the host does (placeholder here).
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->registerRoute('/_probe/authgroup', fn (): string => 'list', ['web', 'auth']);

        $this->get('/_probe/authgroup')->assertRedirect();

        $this->actingAsUser();
        $this->get('/_probe/authgroup')->assertOk();
    }

    // ------------------------------------------------------------------
    // Configurable Gate/Policy permissions, no package needed
    //
    // ------------------------------------------------------------------

    public function test_authenticated_user_passes_when_no_ability_is_registered(): void
    {
        $this->registerProbes();
        $this->actingAsUser();

        $this->get('/_probe/list')->assertOk();
    }

    public function test_registered_denying_gate_blocks_the_authenticated_user(): void
    {
        Gate::define('audit-trail.view', static fn (User $user): bool => false);
        $this->registerProbes();
        $this->actingAsUser();

        $response = $this->get('/_probe/list');

        $response->assertStatus(403);
        $this->assertDenialRevealsNothing($response);
    }

    public function test_registered_allowing_gate_passes_and_permission_names_are_configurable(): void
    {
        // The ability name comes from config; renaming it must move
        // the check to the new name without touching package code.
        config()->set('audit-trail.permissions.view', 'custom.view-audit');
        Gate::define('custom.view-audit', static fn (User $user): bool => true);
        $this->registerProbes();
        $this->actingAsUser();

        $this->get('/_probe/list')->assertOk();
    }

    public function test_permissions_disabled_skips_the_gate_but_not_login(): void
    {
        // simple mode off: a registered denying gate is not consulted.
        config()->set('audit-trail.permissions.enabled', false);
        Gate::define('audit-trail.view', static fn (User $user): bool => false);
        $this->registerProbes();
        $this->actingAsUser();

        $this->get('/_probe/list')->assertOk();

        // Login is still enforced (is not a permission concern).
        $this->asGuest();
        $this->get('/_probe/list')->assertStatus(403);
    }

    public function test_policy_grants_and_denies_through_the_same_configured_ability(): void
    {
        // Gate::allows($ability, $audit) resolves the registered
        // AuditLogPolicy; the policy and the string-ability seam agree.
        $audit = $this->seedAudit();

        $this->assertFalse(Gate::allows('audit-trail.delete', $audit), 'Guest policy check must deny.');

        Gate::define('audit-trail.delete', static fn (User $user): bool => $user->exists);
        $this->actingAsUser();

        $this->assertTrue(Gate::allows('audit-trail.delete', $audit));
        $this->assertTrue(app(AuditGate::class)->permits('delete', auth()->user()));
    }

    public function test_policy_denies_writes_and_unregistered_action_abilities(): void
    {
        // Create/update are never permitted through the policy.
        $audit = $this->seedAudit();
        $this->actingAsUser();

        Gate::define('audit-trail.delete', static fn (User $user): bool => true);

        $this->assertTrue(Gate::allows('delete', $audit));
        $this->assertFalse(Gate::allows('create', $audit));
        $this->assertFalse(Gate::allows('update', $audit));
    }

    // ------------------------------------------------------------------
    // Guest mode is read-only
    // ------------------------------------------------------------------

    public function test_enabled_guest_cannot_reach_destructive_actions(): void
    {
        $this->configureGuest(allowlist: ['198.51.100.7']);
        $this->registerProbes();
        $this->asGuest();

        $this->requestFrom('GET', '/_probe/list', '198.51.100.7')->assertOk();
        $this->requestFrom('POST', '/_probe/write', '198.51.100.7')->assertStatus(403);
        $this->requestFrom('PUT', '/_probe/write', '198.51.100.7')->assertStatus(403);
        $this->requestFrom('DELETE', '/_probe/write', '198.51.100.7')->assertStatus(403);
    }

    public function test_guest_read_only_floor_holds_even_if_host_grants_guest_abilities(): void
    {
        // is a config floor: a host-registered ability cannot unlock
        // a destructive action for a guest while read_only_for_guest is on.
        $this->configureGuest(allowlist: ['198.51.100.7']);
        Gate::define('audit-trail.delete', static fn (): bool => true);
        $this->asGuest();

        $this->assertFalse(app(AuditGate::class)->permits('delete', null));
        $this->assertFalse(app(AuditGate::class)->permits('restore', null));
        $this->assertTrue(app(AuditGate::class)->permits('view', null));
    }

    // ------------------------------------------------------------------
    // Configured tokens and IP allowlists
    // ------------------------------------------------------------------

    public function test_guest_mode_denies_when_conservative_pair_is_incomplete(): void
    {
        // allow_guest alone must not open the dashboard (stays default
        // true; requiresAuthentication() needs BOTH flags relaxed).
        config()->set('audit-trail.dashboard.allow_guest', true);
        $this->registerProbes();
        $this->asGuest();

        $this->get('/_probe/list')->assertStatus(403);
    }

    public function test_empty_ip_allowlist_denies_every_guest(): void
    {
        $this->configureGuest();
        $this->registerProbes();
        $this->asGuest();

        $this->requestFrom('GET', '/_probe/list', '10.0.0.5')->assertStatus(403);
    }

    public function test_exact_ip_allowlist_admits_only_matching_addresses(): void
    {
        $this->configureGuest(allowlist: ['10.0.0.5']);
        $this->registerProbes();
        $this->asGuest();

        $this->requestFrom('GET', '/_probe/list', '10.0.0.5')->assertOk();
        $this->requestFrom('GET', '/_probe/list', '10.0.0.6')->assertStatus(403);
    }

    public function test_cidr_allowlist_matches_network_members_only(): void
    {
        // example ranges: 192.168.1.0/24 plus a single host.
        $this->configureGuest(allowlist: ['192.168.1.0/24', '10.0.0.5']);
        $this->registerProbes();
        $this->asGuest();

        $this->requestFrom('GET', '/_probe/list', '192.168.1.42')->assertOk();
        $this->requestFrom('GET', '/_probe/list', '192.168.2.42')->assertStatus(403);
        $this->requestFrom('GET', '/_probe/list', '10.0.0.5')->assertOk();
    }

    public function test_spoofed_forwarded_header_does_not_pass_the_allowlist(): void
    {
        // Risk "proxy configuration undermines IP allowlists": with no
        // trusted proxies configured (the Laravel default), X-Forwarded-For
        // is attacker-controlled and must never satisfy the allowlist.
        $this->configureGuest(allowlist: ['192.168.1.0/24']);
        $this->registerProbes();
        $this->asGuest();

        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '192.168.1.5',
        ])->get('/_probe/list')->assertStatus(403);
    }

    public function test_missing_and_invalid_tokens_are_rejected(): void
    {
        $this->configureGuest(allowlist: ['198.51.100.7'], token: self::TOKEN);
        $this->registerProbes();
        $this->asGuest();

        // Allowed IP, no token presented at all.
        $this->requestFrom('GET', '/_probe/list', '198.51.100.7')->assertStatus(403);

        $wrong = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader(ValidateGuestAccess::TOKEN_HEADER, 'wrong-token')
            ->get('/_probe/list');

        $wrong->assertStatus(403);
        // Neither the configured secret nor the presented value appears.
        $this->assertStringNotContainsString(self::TOKEN, $wrong->getContent());
        $this->assertStringNotContainsString('wrong-token', $wrong->getContent());
    }

    public function test_valid_token_via_query_header_and_bearer_are_accepted(): void
    {
        $this->configureGuest(allowlist: ['198.51.100.7'], token: self::TOKEN);
        $this->registerProbes();
        $this->asGuest();

        // Query input is supported (wire name) but carries the secret
        // into URLs/logs — host-side concern; tests use headers where the
        // value must not surface in any error body.
        $this->requestFrom('GET', '/_probe/list?access_token=' . rawurlencode(self::TOKEN), '198.51.100.7')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader(ValidateGuestAccess::TOKEN_HEADER, self::TOKEN)
            ->get('/_probe/list')->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->get('/_probe/list')->assertOk();
    }

    public function test_authenticated_users_bypass_guest_token_and_ip_checks(): void
    {
        // The guest gate only decides guests; a logged-in user is not
        // required to carry the guest token (and an over-restrictive
        // allowlist must not lock out authorized staff).
        $this->configureGuest(allowlist: ['198.51.100.7'], token: self::TOKEN);
        $this->registerProbes();
        $this->actingAsUser();

        $this->requestFrom('GET', '/_probe/list', '203.0.113.9')->assertOk();
    }

    public function test_denied_guest_response_contains_no_records_or_secrets(): void
    {
        $this->seedAudit();
        $this->configureGuest(allowlist: ['198.51.100.7'], token: self::TOKEN);
        $this->registerProbes();
        $this->asGuest();

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader(ValidateGuestAccess::TOKEN_HEADER, 'near-miss')
            ->get('/_probe/list');

        $response->assertStatus(403);
        $this->assertDenialRevealsNothing($response);
    }

    // ------------------------------------------------------------------
    // Provider wiring (aliases exist without editing package core)
    // ------------------------------------------------------------------

    public function test_provider_registers_aliases_policy_and_only_mvp_routes(): void
    {
        $router = $this->app['router'];

        $this->assertSame(ValidateGuestAccess::class, $router->getMiddleware()['audit-trail.guest'] ?? null);
        $this->assertSame(AuthorizeAuditAccess::class, $router->getMiddleware()['audit-trail.authorize'] ?? null);

        $mapped = (fn (): ?string => $this->policies[Audit::class] ?? null)->call(app(\Illuminate\Contracts\Auth\Access\Gate::class));
        $this->assertSame(AuditLogPolicy::class, $mapped);

        // wiring (aliases + policy) activates no route of its own. The
        // only registered routes are the MVP dashboard set
        // (list/detail/diff) plus the package-stylesheet route, the
        // export route (ships export.enabled on),
        // model-history route and the user-activity route
        // the latter two unconditional like index/show/diff, added
        // separately by registerPackageRoutes(); full route behavior lives in
        // tests/Feature/AuditDashboardRoutesTest, export behavior in
        // tests/Feature/AuditExportTest, model history in
        // tests/Feature/ModelHistoryTest, user activity in
        // tests/Feature/UserActivityTest and asset behavior in
        // tests/Feature/TailwindDashboardTest.
        // Scope to the package's own routes: the framework registers extra named
        // routes that vary by Laravel version (storage.local / storage.local.upload
        // exist on Laravel 12, not on Laravel 13), and they must not decide whether
        // this package-ownership guard passes. Same scoping as the other
        // route-inventory guards in ServiceProviderTest/ConfigPublishingTest.
        $names = array_values(array_filter(
            array_keys($router->getRoutes()->getRoutesByName()),
            static fn (string $name): bool => str_starts_with($name, 'audit-trail.'),
        ));
        sort($names);
        // audit-trail.filters: the session-state filter-apply POST route
        // (owner decision 2026-12-12, "without get method").
        $this->assertSame(['audit-trail.asset', 'audit-trail.diff', 'audit-trail.export', 'audit-trail.filters', 'audit-trail.index', 'audit-trail.model-history', 'audit-trail.show', 'audit-trail.user-activity'], $names);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Apply the conservative guest relaxation pair plus optional
     * token/IP configuration.
     *
     * @param  list<string>  $allowlist
     */
    private function configureGuest(array $allowlist = [], ?string $token = null): void
    {
        config()->set([
            'audit-trail.dashboard.requires_login' => false,
            'audit-trail.dashboard.allow_guest' => true,
            'audit-trail.dashboard.guest_ip_allowlist' => $allowlist,
            'audit-trail.dashboard.guest_access_token' => $token,
        ]);
    }

    /**
     * Probe routes mounted exactly as the routing tests will mount the
     * dashboard group: guest validation first, then per-action authorization.
     * No `web` group — these probes isolate the package middleware (session
     * plumbing is covered by the authgroup probe).
     */
    private function registerProbes(): void
    {
        $this->registerRoute(
            '/_probe/list',
            fn (): string => 'list',
            ['audit-trail.guest', 'audit-trail.authorize:view'],
            ['GET', 'HEAD'],
        );

        $this->registerRoute(
            '/_probe/write',
            fn (): string => 'write',
            ['audit-trail.guest', 'audit-trail.authorize:delete'],
            ['POST', 'PUT', 'DELETE'],
        );
    }

    /**
     * @param  list<string>  $middleware
     * @param  list<string>  $methods
     */
    private function registerRoute(string $uri, callable $handler, array $middleware = [], array $methods = ['GET']): void
    {
        $route = $this->app['router'];

        foreach ($methods as $method) {
            $route->addRoute($method, $uri, $handler)->middleware($middleware);
        }
    }

    private function seedAudit(): Audit
    {
        $audit = Audit::newFromEvent([
            'event' => 'updated',
            'auditable_type' => 'App\\Model\\Thing',
            'auditable_id' => 'rec-1',
            'old_values' => ['title' => 'old'],
            'new_values' => ['title' => self::LEAK_MARKER],
            'changed_fields' => ['title'],
            'created_at' => '2026-11-25 09:00:00',
        ]);

        $audit->save();

        return $audit;
    }

    /**
     * One request with a controlled client IP ($request->ip() reads exactly
     * this while no trusted proxies are configured — the Laravel default).
     */
    private function requestFrom(string $method, string $uri, string $ip): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->$method($uri);
    }

    /**
     * A denial must carry no audit content, no configured token, and no
     * presented-secret reflection.
     */
    private function assertDenialRevealsNothing(\Illuminate\Testing\TestResponse $response): void
    {
        $body = $response->getContent();

        $this->assertIsString($body);
        $this->assertStringNotContainsString(self::LEAK_MARKER, $body);
        $this->assertStringNotContainsString(self::TOKEN, $body);
        $this->assertStringNotContainsString('audit_logs', $body);
    }
}
