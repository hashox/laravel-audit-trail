<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AlertDispatcher;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Listeners\AuditAlertListener;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Notifications\AuditAlertNotification;
use Hashox\AuditTrail\Notifications\WebhookAlertDispatcher;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Mime\Email;

/**
 * Tests queued webhooks and configurable alerts
 * (webhook notifications, email/Slack/Discord alerts, v1.2).
 *
 * `alerts.enabled` ships false, so no listener is registered at all and
 * only a configured event/model/field/tenant rule can deliver; delivery
 * rides the queue and a dead endpoint can neither block nor roll back the
 * audited business action; the payload is built through the same `Audit`
 * presentation methods the views use, so excluded and hidden names are absent
 * and `masked_fields` arrive masked; the retry budget is frozen at
 * capture and the single terminal report never carries a credential;
 * webhook success, webhook failure and the mail channel are each covered.
 *
 * Dispatch shape is asserted on {@see Queue::fake()}; end-to-end delivery runs
 * on the harness's default `sync` queue connection against {@see Http::fake()}
 * and a Symfony `array` mail transport, so no test touches the network.
 * Endpoint URLs, auth headers and mail addresses are PLACEHOLDER values only.
 */
final class AuditAlertsTest extends TestCase
{
    private const WEBHOOK_URL = 'https://example.test/hooks/audit?token=PLACEHOLDER-TOKEN';

    private static ?object $baseMigration = null;

    /**
     * @var list<string>
     */
    private array $logFiles = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // A real transport that stores messages in memory, so the mail channel
        // is exercised end to end (MailChannel + markdown rendering) without a
        // mailer. The sender address is a placeholder — Symfony refuses an
        // empty From.
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.mailers.array', ['transport' => 'array']);
        $app['config']->set('mail.from', ['address' => 'audit@example.test', 'name' => 'Audit Trail']);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // Consumer-owned publishable stub, executed the way `migrate` would
        // (convention); it already carries tenant_id + entry_uuid.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (Schema::hasTable('alert_posts')) {
            return;
        }

        Schema::create('alert_posts', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            // excluded by the shipped floor — must never reach an alert.
            $table->string('password')->nullable();
            // `masked_fields` target — stored raw, presented masked.
            $table->string('secret_code')->nullable();
            $table->string('tenant_id')->nullable();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        AlertTenantResolver::$current = null;
    }

    protected function tearDown(): void
    {
        foreach ($this->logFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->logFiles = [];
        AlertTenantResolver::$current = null;

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Disabled by default, delivered only by configuration
    // ------------------------------------------------------------------

    public function test_shipped_defaults_register_no_listener_and_deliver_nothing(): void
    {
        self::assertFalse((bool) config('audit-trail.alerts.enabled'), 'Alerting ships off.');
        self::assertSame([], config('audit-trail.alerts.rules'), 'No rule is preconfigured.');
        self::assertSame([], config('audit-trail.alerts.channels'), 'No endpoint is preconfigured.');

        Http::fake();
        Queue::fake();

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        self::assertArrayNotHasKey(
            AuditAlertListener::EVENT,
            app('events')->getRawListeners(),
            'With the shipped defaults no listener exists, so no rule is ever evaluated.',
        );
        self::assertSame(2, Audit::query()->count(), 'Capture is untouched by alerting being off.');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_enabling_alerts_registers_exactly_one_listener_for_the_recorded_event(): void
    {
        $this->enableAlerts();

        $listeners = app('events')->getRawListeners()[AuditAlertListener::EVENT] ?? [];

        self::assertCount(1, $listeners, 'One string listener, the CustomAuditListener registration shape.');
        self::assertSame(AuditAlertListener::class . '@handle', $listeners[0]);
        self::assertInstanceOf(WebhookAlertDispatcher::class, app(AlertDispatcher::class), 'The contract resolves to the shipped transport.');
    }

    public function test_a_rule_that_matches_nothing_delivers_nothing(): void
    {
        Queue::fake();

        // Four non-matching rules: wrong event, wrong model, wrong field and a
        // tenant-restricted rule against a null-tenant record.
        $this->enableAlerts([
            'alerts.rules' => [
                ['event' => 'deleted', 'channels' => ['ops']],
                ['model' => \Hashox\AuditTrail\Tests\Fixtures\Models\Article::class, 'channels' => ['ops']],
                ['event' => 'updated', 'fields' => ['body'], 'channels' => ['ops']],
                ['event' => 'updated', 'tenant' => 'acme', 'channels' => ['ops']],
            ],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        self::assertSame(2, Audit::query()->count(), 'Nothing matched, capture is unaffected.');
        Queue::assertNothingPushed();
    }

    public function test_a_rule_naming_an_unconfigured_channel_delivers_nothing(): void
    {
        Queue::fake();

        // Fail-closed: a missing endpoint name must never widen to "all
        // channels", and an HTTP driver without a usable url is skipped.
        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops', 'ghost']]],
            'alerts.channels' => ['ghost' => ['driver' => 'webhook', 'url' => 'file:///etc/passwd']],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------------
    // Delivery is queued; webhook success and failure
    // ------------------------------------------------------------------

    public function test_a_matching_rule_delivers_the_masked_webhook_payload(): void
    {
        Http::fake(['https://example.test/*' => Http::response(['ok' => true], 200)]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'model' => AlertPost::class, 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        $audit = Audit::query()->where('event', 'updated')->latest('id')->first();
        self::assertInstanceOf(Audit::class, $audit);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($post, $audit): bool {
            self::assertSame(self::WEBHOOK_URL, $request->url());
            self::assertSame(['PLACEHOLDER-HEADER'], $request->header('X-Audit-Token'));
            self::assertStringContainsString('application/json', (string) $request->header('Content-Type')[0]);

            $body = $request->data();

            self::assertSame(AuditAlertNotification::PAYLOAD_TYPE, $body['type'], 'A stable discriminator.');
            self::assertSame('updated', $body['event']);
            self::assertSame(AlertPost::class, $body['auditable_type']);
            self::assertSame((string) $post->getKey(), $body['auditable_id']);
            self::assertContains('title', $body['changed_fields']);
            // Byte-for-byte what an authorized viewer of the diff sees.
            self::assertSame($audit->diffView(), $body['diff']);
            self::assertSame($audit->changedFieldsView(), $body['changed_fields']);

            return true;
        });
    }

    public function test_delivery_is_queued_one_job_per_channel_with_the_capture_time_budget(): void
    {
        Http::fake();
        Queue::fake();

        $this->enableAlerts([
            'alerts.queue' => 'audit-alerts',
            'alerts.connection' => null,
            'alerts.tries' => 5,
            'alerts.backoff' => [3, 9],
            'alerts.timeout' => 42,
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops', 'mail']]],
            'alerts.channels' => [
                'ops' => $this->webhookChannel(),
                'mail' => ['driver' => 'mail', 'to' => ['ops@example.test']],
            ],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        // NotificationSender splits one job per channel, so a dead webhook
        // retries on its own budget and cannot delay the mail delivery.
        Queue::assertPushedOn('audit-alerts', SendQueuedNotifications::class);
        Queue::assertPushed(SendQueuedNotifications::class, 2);
        Http::assertNothingSent();

        foreach ($this->pushedAlertJobs(2) as $job) {
            self::assertSame(5, $job->tries, 'The budget is frozen at capture.');
            self::assertSame([3, 9], $job->backoff());
            self::assertSame(42, $job->timeout);
            self::assertTrue($job->afterCommit, 'the queue decision row 3: never alert on a rolled-back mutation.');
            self::assertInstanceOf(AuditAlertNotification::class, $job->notification);
        }

        $channels = array_map(
            static fn (SendQueuedNotifications $job): string => implode(',', $job->channels),
            $this->pushedAlertJobs(2),
        );
        sort($channels);

        self::assertSame(
            [AlertDispatcher::class, 'mail'],
            $channels,
            'The mail channel rides the framework; the HTTP family rides AlertDispatcher.',
        );
    }

    public function test_alerts_also_fire_on_the_queued_write_path(): void
    {
        Http::fake();
        Queue::fake();

        // degrades to a synchronous write when the audit queue
        // connection uses the sync driver (the queue decision's rule 3), so this test
        // names a real driver. Queue::fake() intercepts it either way.
        config()->set('queue.connections.at037-queue', [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        config()->set('queue.default', 'at037-queue');

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'created', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);
        $this->packageConfig([
            'queue.enabled' => true,
            'queue.connection' => 'at037-queue',
            'queue.queue' => 'audit-heavy',
        ]);

        $post = $this->makePost(['title' => 'Queued capture']);

        // The entry is not persisted yet, but it was accepted for
        // writing, so the alert is dispatched alongside it.
        self::assertSame(0, Audit::query()->count());
        Queue::assertPushedOn('audit-heavy', StoreAuditLog::class);
        Queue::assertPushed(StoreAuditLog::class, 1);
        Queue::assertPushedOn('audit-alerts', SendQueuedNotifications::class);
        Queue::assertPushed(SendQueuedNotifications::class, 1);
        self::assertNotNull($post->fresh(), 'The business mutation is never punished for alerting.');
    }

    public function test_a_failing_webhook_never_blocks_or_rolls_back_the_audited_action(): void
    {
        $log = $this->fileLogChannel('at037-failure');

        Http::fake(['https://example.test/*' => Http::response('unavailable', 503)]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        Http::assertSentCount(1);

        // The entry is committed and the mutation stands. On the harness's
        // sync connection the delivery exception surfaces inline and the
        // listener swallows it — the same swallow a real worker's exhaustion
        // produces, just without the retry ladder in between.
        self::assertSame(2, Audit::query()->count(), 'A lost alert must never cost the audit entry.');
        self::assertSame('After', $post->fresh()->title);

        $contents = (string) file_get_contents($log);
        self::assertStringContainsString('updated', $contents);
        self::assertStringNotContainsString('PLACEHOLDER-TOKEN', $contents, 'No endpoint token in a report.');
        self::assertStringNotContainsString('PLACEHOLDER-HEADER', $contents, 'No header value in a report.');
        self::assertStringNotContainsString('example.test', $contents, 'No endpoint host in a report.');
    }

    public function test_terminal_delivery_failure_reports_once_without_credentials(): void
    {
        $log = $this->fileLogChannel('at037-terminal');
        config(['audit-trail.logging.channel' => 'at037-terminal']);

        $notification = new AuditAlertNotification(
            alert: [
                'event' => 'updated',
                'auditable_type' => AlertPost::class,
                'tenant_id' => 'acme',
                'entry_uuid' => 'uuid-placeholder',
            ],
            channels: ['ops'],
        );

        // The real worker contract: SendQueuedNotifications::failed() delegates
        // to the notification, once, when the budget is exhausted.
        $job = new SendQueuedNotifications(new AnonymousNotifiable(), $notification, [AlertDispatcher::class]);
        $job->failed(new RuntimeException('POST https://hooks.example.test/services/REAL-SECRET returned 500'));

        $contents = (string) file_get_contents($log);

        self::assertStringContainsString('Audit alert delivery failed permanently', $contents);
        self::assertStringContainsString('ops', $contents, 'The report names the channel.');
        self::assertStringContainsString(RuntimeException::class, $contents, 'The report names the failure class.');
        self::assertStringContainsString('acme', $contents, 'The report keeps the tenant identity for triage.');
        self::assertStringNotContainsString('REAL-SECRET', $contents, 'Never a credential.');
        self::assertStringNotContainsString('returned 500', $contents, 'Never a response body.');
    }

    // ------------------------------------------------------------------
    // Masking, exclusion and tenant safety
    // ------------------------------------------------------------------

    public function test_the_payload_omits_excluded_values_and_masks_configured_fields(): void
    {
        // Plain-name list shape (config/audit-trail.php): the strategy is
        // auto-selected from the field-name shape.
        config(['audit-trail.masked_fields' => ['secret_code']]);

        Http::fake(['https://example.test/*' => Http::response('', 200)]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $post = $this->makePost([
            'title' => 'Before',
            'password' => 'sup3r-s3cr3t-PLACEHOLDER',
            'secret_code' => 'PLAIN-CODE-1111',
        ]);
        $post->update([
            'title' => 'After',
            'password' => 'rotated-s3cr3t-PLACEHOLDER',
            'secret_code' => 'PLAIN-CODE-2222',
        ]);

        $body = $this->sentWebhookBody();
        $encoded = (string) json_encode($body, JSON_UNESCAPED_SLASHES);

        self::assertStringNotContainsString('sup3r-s3cr3t-PLACEHOLDER', $encoded, 'Excluded at capture.');
        self::assertStringNotContainsString('rotated-s3cr3t-PLACEHOLDER', $encoded, 'Excluded at capture.');
        self::assertStringNotContainsString('PLAIN-CODE-2222', $encoded, 'A masked field never travels raw.');
        self::assertStringNotContainsString('PLAIN-CODE-1111', $encoded);
        self::assertNotContains('password', $body['changed_fields'], 'The name never survives either.');
        self::assertContains('secret_code', $body['changed_fields'], 'A masked name stays visible, only its value is masked.');

        $audit = Audit::query()->where('event', 'updated')->latest('id')->first();
        self::assertInstanceOf(Audit::class, $audit);
        self::assertSame($audit->diffView(), $body['diff'], 'Identical to the dashboard/API presentation.');
        self::assertNotSame('PLAIN-CODE-2222', $body['diff']['secret_code']['new'] ?? null);
    }

    public function test_a_tenant_restricted_rule_never_delivers_another_tenants_entry(): void
    {
        Queue::fake();

        $this->enableTenancy();
        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'tenant' => 'acme', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        // Another tenant's mutation must not alert on an `acme` rule, and the
        // listener issues zero queries, so it cannot reach across tenancy.
        $this->asTenant('globex');
        $globex = $this->makePost(['title' => 'Globex']);
        $globex->update(['title' => 'Globex 2']);
        Queue::assertNothingPushed();

        $this->asTenant('acme');
        $acme = $this->makePost(['title' => 'Acme']);
        $acme->update(['title' => 'Acme 2']);

        $jobs = $this->pushedAlertJobs(1);
        self::assertSame('acme', $jobs[0]->notification->alert['tenant_id'], 'The record tenant, never the worker context.');
        self::assertSame((string) $acme->getKey(), $jobs[0]->notification->alert['auditable_id']);
        self::assertNotSame(
            (string) $globex->getKey(),
            $jobs[0]->notification->alert['auditable_id'],
            'Another tenant entry never rides along in an alert.',
        );
    }

    public function test_the_queued_job_payload_carries_no_channel_credentials(): void
    {
        Queue::fake();

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        // What a real worker (and, on exhaustion, `failed_jobs`) would store.
        $serialized = serialize($this->pushedAlertJobs(1)[0]);

        self::assertStringNotContainsString('PLACEHOLDER-TOKEN', $serialized, 'Safeguard: endpoints are re-read at delivery.');
        self::assertStringNotContainsString('PLACEHOLDER-HEADER', $serialized, 'Safeguard: headers are re-read at delivery.');
        self::assertStringNotContainsString('example.test', $serialized);

        $restored = unserialize($serialized);
        self::assertInstanceOf(SendQueuedNotifications::class, $restored);
        self::assertSame('updated', $restored->notification->alert['event'], 'The masked payload itself does travel.');
        self::assertSame(['ops'], $restored->notification->channels, 'Only channel NAMES, never endpoints.');
    }

    // ------------------------------------------------------------------
    // The remaining channels
    // ------------------------------------------------------------------

    public function test_the_mail_channel_delivers_a_masked_message(): void
    {
        config(['audit-trail.masked_fields' => ['secret_code']]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['mail']]],
            'alerts.channels' => ['mail' => [
                'driver' => 'mail',
                'to' => ['ops@example.test', 'security@example.test'],
                'subject' => 'PLACEHOLDER audit subject',
            ]],
        ]);

        $post = $this->makePost(['title' => 'Before', 'secret_code' => 'PLAIN-CODE-3333']);
        $post->update(['title' => 'After', 'secret_code' => 'PLAIN-CODE-4444']);

        $messages = $this->sentMails();

        self::assertCount(1, $messages, 'One message per alert, both recipients addressed.');
        self::assertSame('PLACEHOLDER audit subject', $messages[0]->getSubject());
        self::assertSame(
            ['ops@example.test', 'security@example.test'],
            array_map(static fn ($address): string => $address->getAddress(), $messages[0]->getTo()),
        );

        $rendered = (string) $messages[0]->getTextBody() . (string) $messages[0]->getHtmlBody();

        self::assertStringContainsString('title', $rendered);
        self::assertStringNotContainsString('PLAIN-CODE-4444', $rendered, 'The mail body is masked too.');
        self::assertStringNotContainsString('PLAIN-CODE-3333', $rendered);
    }

    public function test_slack_and_discord_drivers_send_their_own_body_shape(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['slack', 'discord']]],
            'alerts.channels' => [
                'slack' => [
                    'driver' => 'slack',
                    'url' => 'https://hooks.slack.test/services/PLACEHOLDER-SLACK',
                    'channel' => '#audit',
                    'username' => 'AuditBot',
                ],
                'discord' => [
                    'driver' => 'discord',
                    'url' => 'https://discord.test/api/webhooks/PLACEHOLDER-DISCORD',
                    'username' => 'AuditBot',
                ],
            ],
        ]);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        // Both are HTTP targets with no first-party Laravel channel, so
        // one transport delivers both — and one call attempts every channel.
        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->url() !== 'https://hooks.slack.test/services/PLACEHOLDER-SLACK') {
                return false;
            }

            self::assertSame('#audit', $request->data()['channel']);
            self::assertSame('AuditBot', $request->data()['username']);
            self::assertStringContainsString('[audit-trail] updated', (string) $request->data()['text']);

            return true;
        });

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->url() !== 'https://discord.test/api/webhooks/PLACEHOLDER-DISCORD') {
                return false;
            }

            self::assertSame('AuditBot', $request->data()['username']);
            self::assertStringContainsString('[audit-trail] updated', (string) $request->data()['content']);

            return true;
        });
    }

    // ------------------------------------------------------------------
    // The public-API decision — the delivery seam is replaceable
    // ------------------------------------------------------------------

    public function test_a_bound_alert_dispatcher_replaces_the_shipped_transport(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $this->enableAlerts([
            'alerts.rules' => [['event' => 'updated', 'channels' => ['ops']]],
            'alerts.channels' => ['ops' => $this->webhookChannel()],
        ]);

        $recorder = new RecordingAlertDispatcher();
        $this->app->instance(AlertDispatcher::class, $recorder);

        $post = $this->makePost(['title' => 'Before']);
        $post->update(['title' => 'After']);

        // The host binding owns delivery, not the shipped dispatcher.
        Http::assertNothingSent();
        self::assertCount(1, $recorder->sent);
        self::assertSame('updated', $recorder->sent[0]->alert['event']);
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Set package config keys directly (no recursive merge, so a re-set list
     * replaces rather than unions) and drop the cached snapshot.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('audit-trail.' . $key, $value);
        }

        $this->app->forgetInstance(AuditConfig::class);
    }

    /**
     * Turn alerting on and run the provider's boot-time registration exactly
     * as the `booted()` hook would (CustomAuditEventTest convention), so the
     * production gate and the production listener wiring are what is exercised.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableAlerts(array $overrides = []): void
    {
        $this->packageConfig(array_merge([
            'alerts.enabled' => true,
            'alerts.rules' => [],
            'alerts.channels' => [],
        ], $overrides));

        $provider = $this->app->getProvider(AuditTrailServiceProvider::class);
        self::assertNotNull($provider, 'The package provider must be booted for this test.');

        $method = new ReflectionMethod(AuditTrailServiceProvider::class, 'registerAlertListeners');
        $method->setAccessible(true);
        $method->invoke($provider);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function enableTenancy(array $overrides = []): void
    {
        $this->packageConfig(array_merge([
            'tenant.enabled' => true,
            'tenant.resolver' => AlertTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        AlertTenantResolver::$current = $tenant;
    }

    /**
     * A webhook endpoint shaped exactly like the documented placeholder: a
     * token in the query string and an auth header, both non-secret values.
     *
     * @return array<string, mixed>
     */
    private function webhookChannel(array $overrides = []): array
    {
        return array_merge([
            'driver' => 'webhook',
            'url' => self::WEBHOOK_URL,
            'headers' => ['X-Audit-Token' => 'PLACEHOLDER-HEADER'],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePost(array $attributes = []): AlertPost
    {
        static $sequence = 0;

        ++$sequence;

        return AlertPost::query()->create(array_merge([
            'title' => "Alert Post {$sequence}",
            'body' => "Body of alert post {$sequence}.",
        ], $attributes));
    }

    /**
     * The captured alert jobs, in push order.
     *
     * @return list<SendQueuedNotifications>
     */
    private function pushedAlertJobs(int $expected): array
    {
        $captured = [];

        Queue::assertPushed(SendQueuedNotifications::class, static function (SendQueuedNotifications $job) use (&$captured): bool {
            $captured[] = $job;

            return true;
        });

        self::assertCount($expected, $captured);

        return $captured;
    }

    /**
     * The single delivered webhook body (the harness runs on the sync queue
     * connection, so delivery happens inline against Http::fake()).
     *
     * @return array<string, mixed>
     */
    private function sentWebhookBody(): array
    {
        $body = null;

        Http::assertSent(static function (\Illuminate\Http\Client\Request $request) use (&$body): bool {
            $body = $request->data();

            return true;
        });

        self::assertIsArray($body);

        return $body;
    }

    /**
     * @return list<Email>
     */
    private function sentMails(): array
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        self::assertInstanceOf(ArrayTransport::class, $transport, 'The harness must run on the in-memory transport.');

        return array_map(
            static fn ($message): Email => $message->getOriginalMessage(),
            $transport->messages()->all(),
        );
    }

    private function fileLogChannel(string $name): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "audit-trail-{$name}-" . bin2hex(random_bytes(6)) . '.log';

        $this->logFiles[] = $path;

        config()->set("logging.channels.{$name}", ['driver' => 'single', 'path' => $path]);
        config()->set('logging.default', $name);

        return $path;
    }
}

/**
 * Trait-audited fixture local to (file-size budget — in-file fixtures
 * per the convention). `password` rides the exclusion
 * floor and `secret_code` the `masked_fields` masking.
 */
class AlertPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'alert_posts';

    /** @var list<string> */
    protected $fillable = ['title', 'body', 'password', 'secret_code', 'tenant_id'];
}

/**
 * Controllable tenant resolver for the tenant-scoped rule test.
 */
final class AlertTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * Host-supplied delivery seam, proving the container binding — not the shipped
 * class — is what the channel creator resolves (the public-API decision).
 */
final class RecordingAlertDispatcher implements AlertDispatcher
{
    /** @var list<AuditAlertNotification> */
    public array $sent = [];

    public function send(object $notifiable, AuditAlertNotification $notification): void
    {
        $this->sent[] = $notification;
    }
}
