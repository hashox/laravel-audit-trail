<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\AuthAuditRecorder;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Listeners\AuthAuditListener;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;

/**
 * Tests the optional authentication-audit module
 * (optional login/logout/failed events, "login/authentication
 * audit", v2.0).
 *
 * The module is disabled by default and registers only when enabled: at
 * the shipped defaults no listener is attached and nothing records;
 * flipping `auth.enabled` on and re-booting attaches the listener.
 * Every type is covered: the four native Laravel events
 * (Login/Logout/Failed/PasswordReset) map to their audit names, and the
 * three change types with no native event (password/email/two-factor)
 * record through the same recorder as documented extension events. An
 * unknown type is refused, so the vocabulary stays closed.
 * Passwords, tokens, secrets and reset credentials never enter a payload:
 * the listener never reads `Failed::$credentials`, and the recorder
 * stores no old/new value snapshot at all, so a dispatched secret has
 * nowhere to land.
 * A failed login keeps only minimal safe actor data and cannot enumerate
 * accounts: an attempt against a real account records the SUBJECT (the
 * user key) without the attempted identifier; an attempt against a
 * NONEXISTENT account records nothing rather than fabricating a subject.
 * Guard, IP, source, actor, queue behavior and tenant scope match normal
 * audit capture, because the module writes through the same
 * recordCustom seam and the shared context.
 *
 * The vocabulary and both safety rules live in the internal
 * {@see AuthAuditRecorder}; these tests drive it directly for the rule evidence
 * and through the listener/provider for the wiring evidence. Native events are
 * dispatched as the real framework event objects (the exact instances Laravel
 * hands a listener), and the actor-timing cases set the guard with the
 * side-effect-free `setUser()` (which fires `Authenticated`, not `Login`, so it
 * never produces an audit row of its own). Fixture resolver/event classes ship
 * in this file (in-file-fixture precedent).
 */
final class AuthAuditTest extends TestCase
{
    private static ?object $baseMigration = null;

    /** @var array<string, mixed> */
    private array $serverSnapshot = [];

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The read/write paths hit the real audit table, so the publishable
        // consumer stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Snapshot + clear the process-level HTTP/console baseline so no test
        // inherits a fabricated request shape (harness rule); restored
        // in tearDown because $_SERVER is process-global across the run.
        foreach (['argv', 'argc', 'REQUEST_METHOD'] as $key) {
            $this->serverSnapshot[$key] ??= $_SERVER[$key] ?? null;
        }

        unset($_SERVER['argv'], $_SERVER['REQUEST_METHOD']);

        // No test order may decide the config or the fixtures' static state:
        // start from the shipped defaults (auth OFF, tenancy OFF).
        AuthFixedTenantResolver::$current = null;

        $this->packageConfig([
            'models' => [],
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
            'failure.mode' => 'report',
            'queue.enabled' => false,
            'auth.enabled' => false,
            'auth.event_prefix' => 'auth',
            'auth.events' => AuditConfig::SPEC_DEFAULTS['auth.events'],
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['argv', 'argc', 'REQUEST_METHOD'] as $key) {
            $value = $this->serverSnapshot[$key] ?? null;

            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Disabled by default, registers only when enabled
    // ------------------------------------------------------------------

    public function test_module_is_disabled_by_default_and_records_nothing(): void
    {
        // The shipped default is off.
        self::assertFalse((bool) config('audit-trail.auth.enabled'));

        // No listener is attached to any native auth event at the default boot.
        $events = $this->events();
        self::assertFalse($events->hasListeners(Login::class), 'Login is not wired while the module is off.');
        self::assertFalse($events->hasListeners(Logout::class));
        self::assertFalse($events->hasListeners(Failed::class));
        self::assertFalse($events->hasListeners(PasswordReset::class));

        // Dispatching the real events records nothing (no listener exists).
        $user = $this->makeUser();
        event(new Login('web', $user, false));
        event(new Logout('web', $user));
        event(new Failed('web', $user, ['password' => 'ignored-placeholder']));
        event(new PasswordReset($user));
        self::assertSame(0, Audit::query()->count(), 'A default install records no authentication event.');

        // Even a DIRECT recorder call is fail-closed while the module is off.
        self::assertNull($this->recorder()->record('login', $user));
        self::assertSame(0, Audit::query()->count());
    }

    public function test_enabling_the_module_registers_the_listener_and_records_login(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $events = $this->events();
        self::assertTrue($events->hasListeners(Login::class), 'Enabling attaches the Login listener.');
        self::assertTrue($events->hasListeners(Logout::class));
        self::assertTrue($events->hasListeners(Failed::class));
        self::assertTrue($events->hasListeners(PasswordReset::class));

        $user = $this->makeUser();
        event(new Login('web', $user, false));

        $row = Audit::query()->where('event', 'auth.login')->sole();
        self::assertSame(User::class, $row->auditable_type);
        self::assertSame((string) $user->getKey(), $row->auditable_id);
    }

    // ------------------------------------------------------------------
    // Every type is covered
    // ------------------------------------------------------------------

    public function test_the_four_native_events_map_to_their_audit_names(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser();
        event(new Login('web', $user, false));
        event(new Logout('web', $user));
        event(new Failed('web', $user, ['password' => 'ignored-placeholder']));
        event(new PasswordReset($user));

        foreach (['auth.login', 'auth.logout', 'auth.login-failed', 'auth.password-reset'] as $name) {
            self::assertSame(1, Audit::query()->where('event', $name)->count(), "one {$name} entry.");
        }

        self::assertSame(4, Audit::query()->count());
    }

    public function test_the_three_extension_types_record_through_the_recorder(): void
    {
        // password-changed / email-changed / two-factor-changed have no native
        // Laravel event; they are documented extension events a host records
        // through the custom_events/logCustom seam, which lands on the
        // same recorder. The recorder accepts all three directly.
        $this->enableAuth();

        $user = $this->makeUser();
        $this->recorder()->record('password-changed', $user);
        $this->recorder()->record('email-changed', $user);
        $this->recorder()->record('two-factor-changed', $user);

        foreach (['auth.password-changed', 'auth.email-changed', 'auth.two-factor-changed'] as $name) {
            self::assertSame(1, Audit::query()->where('event', $name)->count(), "one {$name} entry.");
        }

        // The subject is the acting/targeted user for every extension type.
        self::assertSame(
            [(string) $user->getKey(), (string) $user->getKey(), (string) $user->getKey()],
            array_map('strval', Audit::query()->orderBy('id')->pluck('auditable_id')->all()),
        );
    }

    public function test_per_type_opt_out_drops_only_the_removed_type(): void
    {
        // `auth.events` narrows which types record while the module is on. The
        // provider still registers all four native listeners (the set is fixed
        // to the framework events); the recorder enforces the opt-out per type.
        $this->enableAuth(['auth.events' => ['login', 'logout']]);
        $this->rebootProvider();

        $user = $this->makeUser();
        event(new Login('web', $user, false));
        event(new Failed('web', $user, ['password' => 'ignored-placeholder']));

        self::assertSame(1, Audit::query()->where('event', 'auth.login')->count());
        self::assertSame(0, Audit::query()->where('event', 'auth.login-failed')->count(), 'An opted-out type records nothing.');
    }

    public function test_the_recorder_rejects_an_unknown_type(): void
    {
        $this->enableAuth();

        // A closed vocabulary: only the seven types are recordable, so a
        // typo cannot silently invent an auth event name.
        $this->expectException(InvalidArgumentException::class);
        $this->recorder()->record('not-an-auth-type', $this->makeUser());
    }

    // ------------------------------------------------------------------
    // No credential, token or secret ever enters a payload
    // ------------------------------------------------------------------

    public function test_a_failed_login_never_stores_credentials_or_secrets(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser();
        $password = 'Sup3r-Secret-Placeholder!';
        $token = 'reset-token-placeholder-9f3c';

        // The Failed event carries the credentials array (a
        // #[SensitiveParameter]); the listener must never read it.
        event(new Failed('web', $user, [
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
            'token' => $token,
        ]));

        $row = Audit::query()->where('event', 'auth.login-failed')->sole();

        // The whole persisted row (raw attributes, JSON columns encoded) must
        // not contain the secret values anywhere.
        $persisted = json_encode($row->getAttributes(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($password, $persisted, 'The password never lands in the row.');
        self::assertStringNotContainsString($token, $persisted, 'A reset/token credential never lands in the row.');

        // An auth entry carries no value snapshot at all — the event NAME is the
        // whole record, so there is no diff for a secret to ride in.
        self::assertEmpty($row->old_values);
        self::assertEmpty($row->new_values);

        // Metadata carries the safe type marker (plus, at most, the shared
        // resolver's own non-secret actor_label for the null actor) and no
        // credential key of any kind.
        $metadata = (array) $row->metadata;
        self::assertSame('login-failed', $metadata['auth_type'] ?? null);
        foreach (['email', 'password', 'password_confirmation', 'token'] as $secretKey) {
            self::assertArrayNotHasKey($secretKey, $metadata, "no {$secretKey} key in metadata.");
        }
    }

    public function test_no_native_event_stores_a_value_snapshot(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser();
        event(new Login('web', $user, false));
        event(new Logout('web', $user));
        event(new PasswordReset($user));

        foreach (Audit::query()->get() as $row) {
            self::assertEmpty($row->old_values, "{$row->event} stores no old snapshot.");
            self::assertEmpty($row->new_values, "{$row->event} stores no new snapshot.");
        }
    }

    // ------------------------------------------------------------------
    // Failed logins are enumeration-safe
    // ------------------------------------------------------------------

    public function test_failed_login_for_an_existing_account_records_the_subject_without_the_identifier(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser(['email' => 'known@example.test']);
        event(new Failed('web', $user, ['email' => 'known@example.test', 'password' => 'wrong-placeholder']));

        $row = Audit::query()->where('event', 'auth.login-failed')->sole();

        // Minimal safe data: the subject is the real account's key, nothing more.
        self::assertSame(User::class, $row->auditable_type);
        self::assertSame((string) $user->getKey(), $row->auditable_id);

        // The attempted identifier and password are never stored (no actor was
        // resolved, so no user_email either) — the trail is not an oracle for
        // "which identifier was tried".
        $persisted = json_encode($row->getAttributes(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('wrong-placeholder', $persisted);
        self::assertNull($row->user_email, 'No attempted identifier is captured as an actor email.');
    }

    public function test_failed_login_for_a_nonexistent_account_records_nothing(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        // A Failed event for an unknown account carries a null user. makes
        // auditable_type/auditable_id required and the package never fabricates
        // a subject, so the row is SKIPPED (a bounded decision) rather than
        // inventing an anchor or storing the ghost identifier.
        event(new Failed('web', null, ['email' => 'ghost@example.test', 'password' => 'wrong-placeholder']));

        self::assertSame(0, Audit::query()->count(), 'A nonexistent-account failure writes no row.');
    }

    // ------------------------------------------------------------------
    // Guard / IP / source / actor / queue / tenant match normal capture
    // ------------------------------------------------------------------

    public function test_login_captures_the_event_guard_without_an_actor(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        // The guard name comes from the event, so it is captured even though no
        // actor is authenticated on any configured guard at that instant.
        $user = $this->makeUser();
        event(new Login('api', $user, false));

        $row = Audit::query()->where('event', 'auth.login')->sole();
        self::assertSame('api', $row->guard, 'The event guard is stored.');
        self::assertNull($row->user_id, 'No actor is fabricated for an empty guard.');
    }

    public function test_logout_resolves_the_actor_while_the_guard_holds_the_user(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser();

        // setUser() is side-effect-free for auditing: it fires Authenticated
        // (unmapped), never Login, so it produces no row of its own.
        Auth::guard('web')->setUser($user);
        self::assertSame(0, Audit::query()->count());

        event(new Logout('web', $user));

        $row = Audit::query()->where('event', 'auth.logout')->sole();
        self::assertSame((int) $user->getKey(), (int) $row->user_id, 'The actor resolves while the guard holds the user.');
        self::assertSame(User::class, $row->user_type);
        self::assertSame('web', $row->guard);
        self::assertSame((string) $user->getKey(), $row->auditable_id);
    }

    public function test_login_keeps_the_subject_but_no_actor_before_the_guard_holds_the_user(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        // Laravel fires Login BEFORE the session guard holds the user, so the
        // shared resolver sees no actor at that instant (exactly what normal
        // capture would see); the targeted user is preserved through the
        // SUBJECT columns (a bounded decision).
        $user = $this->makeUser();
        event(new Login('web', $user, false));

        $row = Audit::query()->where('event', 'auth.login')->sole();
        self::assertNull($row->user_id, 'No actor at the Login instant.');
        self::assertSame(User::class, $row->auditable_type, 'The subject still names the authenticating user.');
        self::assertSame((string) $user->getKey(), $row->auditable_id);
    }

    public function test_request_context_matches_normal_capture_inside_a_live_request(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        // A real in-flight request (source=http) resolves IP/method/url/agent
        // through the same RequestSource path every other capture uses.
        $this->bindHttpRequest('/login', 'POST', '203.0.113.7', 'agent');

        $user = $this->makeUser();
        event(new Login('web', $user, false));

        $row = Audit::query()->where('event', 'auth.login')->sole();
        self::assertSame('http', $row->source, 'Source matches a live HTTP capture.');
        self::assertSame('203.0.113.7', $row->ip_address, 'The client IP is captured.');
        self::assertSame('POST', $row->method);
        self::assertSame('agent', $row->user_agent);
        self::assertStringContainsString('/login', (string) $row->url);
        self::assertSame('web', $row->guard);
    }

    public function test_the_resolved_tenant_is_stored(): void
    {
        $this->enableTenancy();
        $this->asTenant('acme');
        $this->enableAuth();
        $this->rebootProvider();

        $user = $this->makeUser();
        event(new Login('web', $user, false));

        $row = Audit::query()->where('event', 'auth.login')->sole();
        self::assertSame('acme', $row->tenant_id, 'Tenant scope matches normal capture.');
    }

    public function test_queued_mode_defers_the_write(): void
    {
        Queue::fake();
        config([
            'queue.default' => 'at043-fake',
            'queue.connections.at043-fake' => ['driver' => 'database', 'table' => 'jobs'],
        ]);
        $this->enableAuth(['queue.enabled' => true]);
        $this->rebootProvider();

        $user = $this->makeUser();
        event(new Login('web', $user, false));

        // The recordCustom contract: a queued write dispatches the job
        // and returns null, so no row exists yet — identical to any other
        // capture in queued mode.
        self::assertSame(0, Audit::query()->count(), 'Queued mode defers the write.');
        Queue::assertPushed(StoreAuditLog::class);
    }

    // ------------------------------------------------------------------
    // Listener robustness
    // ------------------------------------------------------------------

    public function test_the_listener_ignores_an_unmapped_event(): void
    {
        $this->enableAuth();
        $this->rebootProvider();

        // The listener is a thin translator keyed on EVENT_MAP: an event that is
        // not one of the four native auth events is skipped, never reflected
        // into (the ApprovalAuditListener no-reflection precedent).
        $events = $this->events();
        $events->listen(UnmappedAuthEvent::class, AuthAuditListener::class . '@handle');

        event(new UnmappedAuthEvent());

        self::assertSame(0, Audit::query()->count(), 'an unmapped event records nothing.');
    }

    // ------------------------------------------------------------------
    // Harness helpers
    // ------------------------------------------------------------------

    private function recorder(): AuthAuditRecorder
    {
        return app(AuthAuditRecorder::class);
    }

    private function events(): EventsDispatcher
    {
        return $this->app->make(EventsDispatcher::class);
    }

    /**
     * Enable the module (and optionally set auth.* overrides), dropping any
     * resolved config singleton so the new values take effect this test.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableAuth(array $overrides = []): void
    {
        $this->packageConfig(array_merge(['auth.enabled' => true], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function enableTenancy(array $overrides = []): void
    {
        $this->packageConfig(array_merge([
            'tenant.enabled' => true,
            'tenant.resolver' => AuthFixedTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        AuthFixedTenantResolver::$current = $tenant;
    }

    /**
     * Re-run provider boot() so the boot-time listener registration picks up a
     * changed `auth.enabled` (the code-level equivalent of a fresh boot;
     * mirrors the ApprovalWorkflowTest re-registration pattern).
     */
    private function rebootProvider(): void
    {
        $this->app->forgetInstance(AuditConfig::class);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * Bind a live HTTP request into the container so RequestSource::detect()
     * reads source=http and resolves IP/method/url/agent (the
     * AuditBatchQueueTest bindHttpRequest precedent).
     */
    private function bindHttpRequest(string $uri, string $method = 'GET', string $ip = '127.0.0.1', ?string $agent = null): void
    {
        $server = [
            'REMOTE_ADDR' => $ip,
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'SERVER_NAME' => 'localhost',
        ];

        if ($agent !== null) {
            $server['HTTP_USER_AGENT'] = $agent;
        }

        $_SERVER['REQUEST_METHOD'] = $method;

        $this->app->instance('request', Request::create('http://localhost' . $uri, $method, server: $server));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        $config = [];

        foreach ($overrides as $key => $value) {
            data_set($config, $key, $value);
        }

        $this->app['config']->set('audit-trail', array_replace_recursive((array) config('audit-trail'), $config));
        $this->app->forgetInstance(AuditConfig::class);
    }
}

/**
 * A {@see TenantResolver} fixture the test flips per scenario, so the real
 * provider binding (config → container) is exercised end to end. Reset in
 * setUp; never holds a secret.
 */
final class AuthFixedTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * An event that is NOT one of the four native Laravel auth events, proving the
 * listener skips anything outside its fixed {@see AuthAuditListener::EVENT_MAP}
 * rather than reflecting into host properties.
 */
final class UnmappedAuthEvent
{
    public string $note = 'not a native authentication event';
}
