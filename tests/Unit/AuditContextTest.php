<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\Actions\ResolveAuditContext;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Data\AuditUser;
use Hashox\AuditTrail\Resolvers\GuardUserResolver;
use Hashox\AuditTrail\Tests\Fixtures\Models\Admin;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * Tests actor resolution across configured guards,
 * custom user models and a custom resolver, plus request/console/queue/
 * system context capture with the toggles varied.
 *
 * Persistence is evidenced at the resolver/context seam — the capture
 * feature (AuditManagerImpl::log) is not landed yet, so no DB rows are
 * asserted here, the same convention the other unit tests follow.
 */
final class AuditContextTest extends TestCase
{
    private ResolveAuditContext $context;

    /**
     * $_SERVER keys mutated to simulate console/queue/http processes.
     *
     * @var array<string, mixed>
     */
    private array $serverSnapshot = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Second authenticatable model + guard for multi-resolution, with its
        // own provider/table so ids can collide with `users`.
        $app['config']->set('auth.providers.admins', [
            'driver' => 'eloquent',
            'model' => Admin::class,
        ]);
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'admins']);

        $app['config']->set('audit-trail.user.guards', ['web', 'admin']);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (Schema::hasTable('admin_users')) {
            return;
        }

        Schema::create('admin_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['argv', 'argc', 'REQUEST_METHOD'] as $key) {
            $this->serverSnapshot[$key] = $_SERVER[$key] ?? null;
        }

        // Default: no in-flight HTTP request, no worker bindings, no argv —
        // the neutral "system-ish console" baseline each test reshapes.
        unset($_SERVER['argv'], $_SERVER['REQUEST_METHOD']);
        $this->app->offsetUnset('queue.job');

        $this->context = new ResolveAuditContext();
    }

    protected function tearDown(): void
    {
        foreach ($this->serverSnapshot as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Disabled user tracking stores no user identity
    // ------------------------------------------------------------------

    public function test_disabled_user_tracking_resolves_no_actor_even_when_logged_in(): void
    {
        config()->set('audit-trail.user.enabled', false);
        $this->actingAsUser();

        self::assertNull((new GuardUserResolver())->resolve());

        $context = $this->context->handle();

        self::assertNull($context->actor);
        self::assertNull($context->guard);
        // Strictness: not even an actor label appears.
        self::assertArrayNotHasKey('actor_label', $context->metadata);
        self::assertArrayNotHasKey('user', $context->toContextArray());
    }

    public function test_disabled_tracking_strips_a_caller_supplied_actor_override(): void
    {
        config()->set('audit-trail.user.enabled', false);

        // Overrides carry the resolved-context keys (capture-side seam).
        $context = $this->context->handle([
            'guard' => 'web',
            'metadata' => ['user' => ['id' => 1, 'type' => User::class]],
        ]);

        self::assertNull($context->actor);
        self::assertNull($context->guard);
    }

    // ------------------------------------------------------------------
    // Deterministic guard order; custom resolver takes precedence
    // ------------------------------------------------------------------

    public function test_configured_guard_order_is_deterministic_and_first_match_wins(): void
    {
        config()->set('audit-trail.user.guards', ['web', 'admin']);

        $web = $this->makeUser(['name' => 'Web Person', 'email' => 'web-person@example.test']);
        $admin = $this->makeAdmin(['name' => 'Admin Person', 'email' => 'admin-person@example.test']);

        $this->actingAs($web, 'web');
        $this->actingAs($admin, 'admin');

        $actor = (new GuardUserResolver())->resolve();

        self::assertNotNull($actor);
        self::assertSame($web->getKey(), $actor->id);
        self::assertSame('web', $actor->guard);

        // Same state, second resolution: identical result (deterministic).
        self::assertEquals($actor, (new GuardUserResolver())->resolve());

        // Emptying the first guard falls through to the second, in order.
        Auth::guard('web')->logout();

        $actor = (new GuardUserResolver())->resolve();

        self::assertNotNull($actor);
        self::assertSame($admin->getKey(), $actor->id);
        self::assertSame('admin', $actor->guard);
    }

    public function test_same_numeric_id_under_two_guards_yields_distinct_identities(): void
    {
        config()->set('audit-trail.user.guards', ['web', 'admin']);

        // QA scenario: identical numeric id, different identity spaces.
        $web = $this->makeUser();
        $admin = Admin::query()->create([
            'id' => $web->getKey(),
            'name' => 'Same-Id Admin',
            'email' => 'same-id@example.test',
            'password' => 'secret-placeholder',
        ]);

        $this->actingAs($web, 'web');
        $webIdentity = (new GuardUserResolver())->resolve();

        // Second pass: web guard empty, only the admin guard holds a user, so
        // the same numeric id resolves through Admin's provider instead.
        Auth::guard('web')->logout();
        $this->actingAs($admin, 'admin');
        $adminIdentity = (new GuardUserResolver())->resolve();

        self::assertNotNull($webIdentity);
        self::assertNotNull($adminIdentity);
        self::assertSame($webIdentity->id, $adminIdentity->id);
        self::assertNotSame($webIdentity->type, $adminIdentity->type);
        self::assertNotSame($webIdentity->guard, $adminIdentity->guard);
        self::assertSame(User::class, $webIdentity->type);
        self::assertSame(Admin::class, $adminIdentity->type);
    }

    public function test_guard_resolution_has_no_authentication_side_effects(): void
    {
        $this->actingAsUser();

        // Faked after the test act itself (actingAs legitimately authenticates
        // the user): the assertion covers only what the resolver adds.
        Event::fake();

        (new GuardUserResolver())->resolve();

        // Reading guard state must never dispatch auth events (a known risk).
        Event::assertNotDispatched(\Illuminate\Auth\Events\Attempting::class);
        Event::assertNotDispatched(\Illuminate\Auth\Events\Authenticated::class);
        Event::assertNotDispatched(\Illuminate\Auth\Events\Failed::class);
    }

    public function test_unknown_guard_names_are_skipped_without_breaking_resolution(): void
    {
        config()->set('audit-trail.user.guards', ['nonexistent', 'web']);

        $user = $this->actingAsUser();

        $actor = (new GuardUserResolver())->resolve();

        self::assertNotNull($actor);
        self::assertSame($user->getKey(), $actor->id);
        self::assertSame('web', $actor->guard);
    }

    public function test_custom_resolver_config_takes_precedence_over_guards(): void
    {
        config()->set('audit-trail.user.resolver', FakeImpersonatingResolver::class);

        // Re-register so the provider binding sees the configured class.
        $this->app->register(AuditTrailServiceProvider::class);

        $user = $this->actingAsUser();

        $resolved = $this->app->make(UserResolver::class);
        self::assertInstanceOf(FakeImpersonatingResolver::class, $resolved);

        $actor = $resolved->resolve();

        self::assertNotNull($actor);
        self::assertNotSame($user->getKey(), $actor->id);
        self::assertSame(99, $actor->id);
        self::assertSame('admin', $actor->guard);

        // The context action consumes the same container binding.
        $context = (new ResolveAuditContext($resolved))->handle();
        self::assertSame(99, $context->actor?->id);
    }

    public function test_unusable_custom_resolver_config_falls_back_to_default(): void
    {
        config()->set('audit-trail.user.resolver', 'Not\\A\\Real\\Class');

        $this->app->register(AuditTrailServiceProvider::class);

        self::assertInstanceOf(GuardUserResolver::class, $this->app->make(UserResolver::class));
    }

    // ------------------------------------------------------------------
    // Id, morph type, guard, only configured display fields
    // ------------------------------------------------------------------

    public function test_retains_id_type_guard_and_only_configured_display_fields(): void
    {
        config()->set('audit-trail.user.display_fields', ['name']);

        $user = $this->actingAsUser(['name' => 'Jane Reporter', 'email' => 'jane@example.test']);

        $actor = (new GuardUserResolver())->resolve();

        self::assertInstanceOf(AuditUser::class, $actor);
        self::assertSame($user->getKey(), $actor->id);
        self::assertSame(User::class, $actor->type);
        self::assertSame('web', $actor->guard);
        self::assertSame('Jane Reporter', $actor->name);
        // 'email' not in display_fields → not retained ("track only").
        self::assertNull($actor->email);
    }

    public function test_display_fields_are_masked_when_configured_masked(): void
    {
        config()->set('audit-trail.masked_fields', ['email' => 'email']);

        $this->actingAsUser(['email' => 'jane@example.test']);

        $actor = (new GuardUserResolver())->resolve();

        self::assertSame('j***@example.test', $actor->email);
    }

    public function test_user_model_config_restricts_accepted_actor_classes(): void
    {
        config()->set('audit-trail.user.model', Admin::class);

        $this->actingAs($this->makeUser(), 'web');

        // Logged-in web user is not an Admin → no identity, guest label instead.
        self::assertNull((new GuardUserResolver())->resolve());

        $context = $this->context->handle();
        self::assertNull($context->actor);
        self::assertNull($context->guard);
    }

    // ------------------------------------------------------------------
    // Guest and system actors use explicit labels, no invention
    // ------------------------------------------------------------------

    public function test_guest_uses_configured_label_without_inventing_a_user(): void
    {
        config()->set('audit-trail.user.resolver', null);

        $this->asGuest();
        $this->bindHttpRequest('/articles', method: 'GET');

        $context = $this->context->handle();

        self::assertNull($context->actor);
        self::assertNull($context->guard);
        self::assertSame('Guest', $context->metadata['actor_label'] ?? null);
        self::assertArrayNotHasKey('user', $context->toContextArray());
    }

    public function test_actor_labels_are_customizable_and_disableable(): void
    {
        config()->set('audit-trail.user.actor_labels.system', 'Cron Runner');
        config()->set('audit-trail.user.actor_labels.http', null);

        $system = $this->context->handle();
        self::assertSame('system', $system->source);
        self::assertSame('Cron Runner', $system->metadata['actor_label'] ?? null);

        $this->bindHttpRequest('/articles');
        $guest = $this->context->handle();
        self::assertArrayNotHasKey('actor_label', $guest->metadata);
    }

    // ------------------------------------------------------------------
    // Metadata toggles; console/queue context; no HTTP fabrication
    // ------------------------------------------------------------------

    public function test_web_event_captures_ip_user_agent_url_method_request_id(): void
    {
        $request = $this->bindHttpRequest(
            '/articles/5',
            method: 'PATCH',
            ip: '203.0.113.7',
            agent: 'Mozilla/5.0 (Test Harness)',
            headers: ['X-Request-Id' => 'req-abc-123'],
        );

        $context = $this->context->handle();

        self::assertSame('http', $context->source);
        self::assertSame('203.0.113.7', $context->ip);
        self::assertSame('Mozilla/5.0 (Test Harness)', $context->userAgent);
        self::assertSame('http://localhost/articles/5', $context->url);
        self::assertSame('PATCH', $context->method);
        self::assertSame('req-abc-123', $context->requestId);
        self::assertStringContainsString('req-abc-123', $request->header('X-Request-Id'));
    }

    public function test_ipv6_address_is_supported(): void
    {
        $this->bindHttpRequest('/x', ip: '2001:db8::1');

        self::assertSame('2001:db8::1', $this->context->handle()->ip);
    }

    public function test_metadata_toggles_drop_values_including_overrides(): void
    {
        $this->bindHttpRequest(
            '/articles',
            ip: '198.51.100.9',
            agent: 'HarnessAgent',
            headers: ['X-Request-Id' => 'req-1'],
        );

        config()->set('audit-trail.user.store_ip', false);
        config()->set('audit-trail.user.store_url', false);
        config()->set('audit-trail.user.store_method', false);
        config()->set('audit-trail.user.store_request_id', false);
        config()->set('audit-trail.user.store_user_agent', false);

        $context = $this->context->handle(['ip' => '198.51.100.9', 'url' => 'http://localhost/articles']);

        self::assertNull($context->ip);
        self::assertNull($context->url);
        self::assertNull($context->method);
        self::assertNull($context->requestId);
        self::assertNull($context->userAgent);

        $array = $context->toContextArray();
        self::assertArrayNotHasKey('ip', $array);
        self::assertArrayNotHasKey('url', $array);
    }

    public function test_request_id_reads_configured_headers_and_attributes_only(): void
    {
        // No configured header present, attribute set by host middleware.
        $request = $this->bindHttpRequest('/articles');
        $request->attributes->set('request.id', 'attr-trace-9');

        self::assertSame('attr-trace-9', $this->context->handle()->requestId);

        // Nothing provided at all → null; the package never generates one.
        $bare = $this->bindHttpRequest('/articles');
        $bare->attributes->remove('request.id');
        config()->set('audit-trail.user.request_id_headers', ['X-Custom-Trace']);

        self::assertNull($this->context->handle()->requestId);
    }

    public function test_api_guard_event_keeps_api_guard_attribution(): void
    {
        config()->set('auth.guards.api', ['driver' => 'token', 'provider' => 'users']);
        config()->set('audit-trail.user.guards', ['api']);

        $user = $this->makeUser();
        $this->actingAs($user, 'api');
        $this->bindHttpRequest('/articles/1', method: 'PUT');

        $context = $this->context->handle();

        self::assertSame('http', $context->source);
        self::assertSame('api', $context->guard);
        self::assertSame($user->getKey(), $context->actor?->id);
        self::assertSame('PUT', $context->method);
    }

    public function test_console_event_captures_command_without_http_fabrication(): void
    {
        $_SERVER['argv'] = ['artisan', 'audit-trail:prune', '--hours=48'];

        $context = $this->context->handle();

        self::assertSame('console', $context->source);
        self::assertSame('audit-trail:prune', $context->command);
        // Core: no HTTP data exists outside a request.
        self::assertNull($context->ip);
        self::assertNull($context->userAgent);
        self::assertNull($context->url);
        self::assertNull($context->method);
        self::assertNull($context->requestId);

        $array = $context->toContextArray();
        self::assertSame('audit-trail:prune', $array['metadata']['console_command']);
    }

    public function test_console_command_capture_toggle_and_unknown_argv(): void
    {
        // No argv evidence → honest `system` attribution, no invented command.
        unset($_SERVER['argv']);

        $context = $this->context->handle();

        self::assertSame('system', $context->source);
        self::assertNull($context->command);

        // Options before any command token → source console, name unknown.
        $_SERVER['argv'] = ['artisan', '--verbose'];

        $context = $this->context->handle();

        self::assertSame('console', $context->source);
        self::assertNull($context->command);

        // Toggle off: a determinable command is still dropped.
        $_SERVER['argv'] = ['artisan', 'audit-trail:anonymize'];
        config()->set('audit-trail.user.store_console_command', false);

        self::assertNull($this->context->handle()->command);
    }

    public function test_queue_event_captures_available_job_context(): void
    {
        $job = new stdClass();
        $job->name = FakeAuditJob::class;
        $this->app->instance('queue.job', $job);

        $context = $this->context->handle();

        self::assertSame('queue', $context->source);
        self::assertSame(FakeAuditJob::class, $context->job);
        self::assertNull($context->url);

        $array = $context->toContextArray();
        self::assertSame(FakeAuditJob::class, $array['metadata']['queue_job']);

        // Toggle off: detection stops, source attribution remains honest.
        config()->set('audit-trail.user.store_queue_job', false);

        self::assertNull($this->context->handle()->job);
        self::assertSame('queue', $this->context->handle()->source);
    }

    public function test_live_request_wins_over_queue_binding_for_source(): void
    {
        $job = new stdClass();
        $job->name = 'Some\\Queued\\Job';
        $this->app->instance('queue.job', $job);
        $this->bindHttpRequest('/articles');

        self::assertSame('http', $this->context->handle()->source);
    }

    public function test_system_event_labels_the_process_and_can_report_system_user(): void
    {
        unset($_SERVER['argv']);

        config()->set('audit-trail.user.store_system_user', true);

        $context = $this->context->handle(['source' => 'system']);

        self::assertSame('system', $context->source);
        self::assertSame('System', $context->metadata['actor_label'] ?? null);
        // Only when the platform exposes one — never a placeholder guess.
        self::assertTrue($context->systemUser === null || is_string($context->systemUser));
    }

    // ------------------------------------------------------------------
    // Secret query values never persist in URLs
    // ------------------------------------------------------------------

    public function test_access_token_query_values_are_redacted_in_urls(): void
    {
        $this->bindHttpRequest('/sso/callback?access_token=super-secret-token&code=oauth-code&page=2');

        $url = $this->context->handle()->url;

        self::assertNotNull($url);
        self::assertStringNotContainsString('super-secret-token', $url);
        self::assertStringNotContainsString('oauth-code', $url);
        self::assertStringContainsString('access_token=***', $url);
        self::assertStringContainsString('page=2', $url);
    }

    public function test_redaction_floor_is_non_removable_and_config_extends_it(): void
    {
        $this->bindHttpRequest('/x?token=abc&session_hash=def&page=2');

        // `token` is covered by the floor; `session_hash` by nothing yet.
        $url = $this->context->handle()->url;
        self::assertStringContainsString('token=***', (string) $url);
        self::assertStringContainsString('session_hash=def', (string) $url);

        // Config extends the floor: additional keys redacted on the same URL.
        config()->set('audit-trail.user.url_redact_query_keys', ['session_hash']);

        $url = $this->context->handle()->url;
        self::assertStringContainsString('session_hash=***', (string) $url);

        // No query string at all → URL stored verbatim.
        $this->bindHttpRequest('/clean-url');
        self::assertSame('http://localhost/clean-url', $this->context->handle()->url);
    }

    public function test_url_capture_respects_store_url_toggle(): void
    {
        $this->bindHttpRequest('/articles');

        self::assertNotNull($this->context->handle()->url);

        config()->set('audit-trail.user.store_url', false);

        self::assertNull($this->context->handle()->url);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function bindHttpRequest(
        string $uri,
        string $method = 'GET',
        string $ip = '127.0.0.1',
        ?string $agent = null,
        array $headers = [],
    ): Request {
        $server = [
            'REMOTE_ADDR' => $ip,
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'SERVER_NAME' => 'localhost',
        ];

        if ($agent !== null) {
            $server['HTTP_USER_AGENT'] = $agent;
        }

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create('http://localhost' . $uri, $method, server: $server);

        // A live request is a SAPI-level HTTP exchange: mirror what fpm/apache
        // put in the globals (RequestSource::hasLiveRequest checks this).
        $_SERVER['REQUEST_METHOD'] = $method;

        $this->app->instance('request', $request);

        return $request;
    }

    private function makeAdmin(array $attributes = []): Admin
    {
        static $sequence = 0;

        ++$sequence;

        return Admin::query()->create(array_merge([
            'name' => "Harness Admin {$sequence}",
            'email' => "admin{$sequence}@example.test",
            'password' => 'secret-placeholder',
        ], $attributes));
    }
}

/**
 * Custom-resolver fixture: reports an impersonated actor that
 * is NOT logged into any guard, proving config precedence end to end.
 */
final class FakeImpersonatingResolver implements UserResolver
{
    public function resolve(): ?AuditUser
    {
        return new AuditUser(id: 99, type: Admin::class, guard: 'admin');
    }
}

/**
 * Named marker for the fake queue-worker binding (the binding payload itself
 * is a stdClass carrying `name`, exactly like Laravel's JobStorage object —
 * no framework job contract is needed for the class-name read).
 */
final class FakeAuditJob
{
}
