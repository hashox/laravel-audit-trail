<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\ProvidesAuditPayload;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditValueSanitizer;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionMethod;

/**
 * Custom audit events and manual audit actions. Fixture event classes ship in this file (precedent: the
 * 5-file scope limit).
 */
class CustomAuditEventTest extends \Hashox\AuditTrail\Tests\TestCase
{
    private static ?object $baseMigration = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Registration map is exercised through the explicit helper below;
        // the shipped default stays empty so no listener is boot-wired in
        // unrelated tests (ConfigPublishingTest invariant).
        $app['config']->set('audit-trail.custom_events', []);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The base audit table is the consumer-owned publishable stub, so it
        // is executed here exactly as `php artisan migrate` would after
        // publishing (convention, anonymous class cached).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    // ------------------------------------------------------------------
    // a — direct manager call (manual audit action)
    // ------------------------------------------------------------------

    public function test_manual_audit_action_writes_one_row_with_all_adr_columns(): void
    {
        $article = $this->makeArticle();

        $audit = $this->manager()->logCustom('billing.invoice-exported', [
            'old' => ['status' => 'open'],
            'new' => ['status' => 'exported'],
            'metadata' => ['batch' => ['id' => 7, 'driver' => 'csv']],
        ], $article);

        self::assertNotNull($audit, 'A sync custom write returns the hydrated row.');

        $fresh = Audit::query()->where('event', 'billing.invoice-exported')->get();
        self::assertCount(1, $fresh);

        $row = $fresh->first();
        self::assertSame(Article::class, $row->auditable_type);
        self::assertSame((string) $article->getKey(), $row->auditable_id);
        self::assertSame(['status' => 'open'], $row->old_values);
        self::assertSame(['status' => 'exported'], $row->new_values);
        self::assertSame(['status'], $row->changed_fields, 'ADR-defined record carries the changed names.');
        // The declared metadata survives; the shared context pipeline may add
        // its own keys (e.g. actor_label for a non-user actor) so the
        // assertion is key-scoped rather than whole-array.
        self::assertSame(['id' => 7, 'driver' => 'csv'], $row->metadata['batch']);
    }

    public function test_nested_secret_values_are_removed_before_persistence(): void
    {
        $article = $this->makeArticle();

        $this->manager()->logCustom('billing.api-key-created', [
            'old' => [],
            'new' => ['label' => 'ci key', 'password' => 'hunter2'],
            'metadata' => [
                'invite' => ['access_token' => 'plain-secret', 'role' => 'admin'],
                'note' => '{"api_token":"nested-secret","keep":"visible"}',
            ],
        ], $article);

        $row = Audit::query()->where('event', 'billing.api-key-created')->firstOrFail();

        self::assertArrayNotHasKey('password', $row->new_values, 'Top-level excluded name removed.');
        self::assertSame('ci key', $row->new_values['label']);

        self::assertSame(AuditValueSanitizer::PLACEHOLDER, $row->metadata['invite']['access_token'], 'Nested excluded name collapses to the fail-visible placeholder.');
        self::assertSame('admin', $row->metadata['invite']['role']);

        $decoded = json_decode((string) $row->metadata['note'], true);
        self::assertIsArray($decoded, 'JSON-string metadata stays structured.');
        self::assertSame(AuditValueSanitizer::PLACEHOLDER, $decoded['api_token'], 'Secrets inside JSON strings are replaced.');
        self::assertSame('visible', $decoded['keep']);
    }

    // ------------------------------------------------------------------
    // b — registered application event (registration path)
    // ------------------------------------------------------------------

    public function test_registered_application_event_with_payload_contract_is_audited(): void
    {
        $this->registerCustomEvents([TeamMemberInvited::class => 'team.member-invited']);
        $article = $this->makeArticle();

        event(new TeamMemberInvited($article, 'plain-token-value'));

        $row = Audit::query()->where('event', 'team.member-invited')->first();

        self::assertNotNull($row, 'The registered listener recorded the dispatch.');
        self::assertSame(Article::class, $row->auditable_type);
        self::assertSame((string) $article->getKey(), $row->auditable_id);
        self::assertSame(['role' => 'viewer'], $row->new_values);
        self::assertSame('email', $row->metadata['channel'], 'Declared metadata is stored through the shared sanitizer.');
    }

    public function test_registered_event_without_payload_contract_is_not_recorded(): void
    {
        // makes auditable_type + auditable_id required, so only an event
        // that declares a subject (via ProvidesAuditPayload) can be recorded.
        // A registered event without the contract is skipped, never fabricated
        // and its constructor args are never reflected into (a known risk).
        $this->registerCustomEvents([ReportExported::class => 'reports.exported']);

        event(new ReportExported('secret-export-payload'));

        self::assertSame(
            0,
            Audit::query()->where('event', 'reports.exported')->count(),
            'A subject-less event cannot satisfy the required subject columns, so nothing is written.'
        );
        self::assertSame(0, Audit::query()->count(), 'The secret payload never reaches any stored row.');
    }

    public function test_duplicate_dispatch_of_the_same_instance_is_recorded_twice(): void
    {
        // Documented at-least-once delivery (docs/custom-events.md): one
        // dispatch, one record — instance identity is not a dedupe key
        // until the entry_uuid queueing work (the queue decision).
        $this->registerCustomEvents([TeamMemberInvited::class => 'team.member-invited']);

        $event = new TeamMemberInvited($this->makeArticle(), 'first');

        event($event);
        event($event);

        self::assertSame(
            2,
            Audit::query()->where('event', 'team.member-invited')->count(),
            'Re-dispatching the same instance records again (documented behavior).'
        );
    }

    public function test_registered_path_reuses_actor_and_request_context_resolution(): void
    {
        $this->registerCustomEvents([TeamMemberInvited::class => 'team.member-invited']);

        $user = $this->makeUser();
        $this->actingAs($user);

        event(new TeamMemberInvited($this->makeArticle(), 'x'));

        $row = Audit::query()->where('event', 'team.member-invited')->firstOrFail();

        self::assertSame($user->getKey(), $row->user_id, 'Actor resolution is the shared seam.');
        self::assertSame(User::class, $row->user_type);
        self::assertSame('web', $row->guard);
        self::assertNotNull($row->source);
    }

    // ------------------------------------------------------------------
    // Invalid names/payloads rejected before persistence
    // ------------------------------------------------------------------

    public function test_invalid_event_names_are_rejected_before_persistence(): void
    {
        foreach (['', '   ', 'has space', str_repeat('x', 256)] as $name) {
            try {
                $this->manager()->logCustom($name);
                self::fail("Custom event name [{$name}] should have been rejected.");
            } catch (InvalidArgumentException) {
                // expected: thrown before any build/persist attempt
            }

            self::assertSame(
                0,
                Audit::query()->where('event', trim($name))->count(),
                'Rejected names must leave no row behind.'
            );
        }
    }

    public function test_invalid_payload_shapes_are_rejected_before_persistence(): void
    {
        $article = $this->makeArticle();

        try {
            $this->manager()->logCustom('team.member-invited', ['metadata' => 'not-an-array'], $article);
            self::fail('Non-array metadata should be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, Audit::query()->where('event', 'team.member-invited')->count());
        }

        try {
            $this->manager()->logCustom('team.member-invited', ['old' => 'not-an-array'], $article);
            self::fail('Non-array old values should be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, Audit::query()->where('event', 'team.member-invited')->count());
        }

        // The registered path swallows a host programming error (an invalid
        // declared/derived name) instead of breaking the dispatch loop
        // (docs/custom-events.md).
        $this->registerCustomEvents([BadPayloadEvent::class => 'bad   name']);

        event(new BadPayloadEvent());

        self::assertSame(0, Audit::query()->where('event', 'bad   name')->count());
    }

    public function test_missing_subject_is_rejected_at_the_contract_boundary(): void
    {
        // requires auditable_type + auditable_id, so logCustom/the
        // registered listener reject a subject that is not a persisted model
        // before anything is built or persisted.
        foreach ([null, 'App\\Models\\Ghost', new Article(['title' => 'unsaved'])] as $subject) {
            try {
                $this->manager()->logCustom('team.member-invited', [], $subject);
                self::fail('A non-persisted-model subject should be rejected.');
            } catch (InvalidArgumentException|\TypeError) {
                // expected: TypeError for out-of-type args, InvalidArgumentException
                // for a null / class-name / unsaved model subject
            }
        }

        self::assertSame(0, Audit::query()->where('event', 'team.member-invited')->count());
    }

    // ------------------------------------------------------------------
    // Existing failure/queue/disabled contracts are reused
    // ------------------------------------------------------------------

    public function test_strict_mode_storage_failure_propagates_through_the_custom_path(): void
    {
        config(['audit-trail.failure.mode' => 'strict']);

        $table = (string) config('audit-trail.table_name', 'audit_logs');
        Schema::dropIfExists($table);

        try {
            $this->manager()->logCustom('billing.invoice-exported', [], $this->makeArticle());
            self::fail('strict mode must fail closed (the queue decision).');
        } catch (AuditWriteException $failure) {
            self::assertStringContainsString('billing.invoice-exported', $failure->getMessage());
        } finally {
            // Restore the table for teardown/other tests (stub up() is
            // hasTable-guarded) and reset the failure mode.
            self::$baseMigration?->up();

            config(['audit-trail.failure.mode' => 'report']);
        }
    }

    public function test_queue_mode_skips_the_write_exactly_like_lifecycle_events(): void
    {
        // made queue mode a real dispatch path, so "skips the write"
        // is now observed through the fake queue: the entry is enqueued,
        // nothing is persisted inline, and logCustom() still returns null.
        // A non-sync connection keeps the manager's sync-driver degradation
        // (its own case) out of this assertion.
        Queue::fake();

        config([
            'audit-trail.queue.enabled' => true,
            'queue.default' => 'at020-fake',
            'queue.connections.at020-fake' => ['driver' => 'database', 'table' => 'jobs'],
        ]);

        self::assertNull($this->manager()->logCustom('billing.invoice-exported', [], $this->makeArticle()));
        self::assertSame(0, Audit::query()->where('event', 'billing.invoice-exported')->count());
        Queue::assertPushed(StoreAuditLog::class);

        config(['audit-trail.queue.enabled' => false]);
    }

    public function test_disabled_package_records_nothing_and_wires_no_listeners(): void
    {
        config(['audit-trail.enabled' => false]);

        self::assertNull($this->manager()->logCustom('billing.invoice-exported', [], $this->makeArticle()));
        self::assertSame(0, Audit::query()->where('event', 'billing.invoice-exported')->count());

        $this->registerCustomEvents([ReportExported::class => 'reports.exported']);
        event(new ReportExported('x'));

        self::assertSame(0, Audit::query()->where('event', 'reports.exported')->count());

        config(['audit-trail.enabled' => true]);
    }

    // ------------------------------------------------------------------
    // Registration-map validation (fail-fast, the established precedent)
    // ------------------------------------------------------------------

    public function test_registration_map_rejects_missing_classes_and_empty_names(): void
    {
        try {
            $this->registerCustomEvents(['Nope\\Missing\\Event' => 'x.y']);
            self::fail('A missing event class must fail boot-fast.');
        } catch (InvalidArgumentException) {
            // expected
        }

        try {
            $this->registerCustomEvents([ReportExported::class => '   ']);
            self::fail('An empty audit name must fail boot-fast.');
        } catch (InvalidArgumentException) {
            // expected
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * The bound public write seam — the manual path.
     */
    private function manager(): AuditManager
    {
        return $this->app->make(AuditManager::class);
    }

    /**
     * Run the provider's boot-time custom_events registration against the
     * given map (the protected method invoked exactly as the booted() hook
     * would, so the production code path is what is exercised).
     *
     * @param  array<string, string>  $map
     */
    private function registerCustomEvents(array $map): void
    {
        config(['audit-trail.custom_events' => $map]);

        $provider = $this->app->getProvider(AuditTrailServiceProvider::class);
        self::assertNotNull($provider, 'The package provider must be booted for this test.');

        $method = new ReflectionMethod(AuditTrailServiceProvider::class, 'registerCustomEventListeners');
        $method->setAccessible(true);
        $method->invoke($provider);
    }
}

/**
 * Registered event declaring a full payload through the public contract.
 * The token argument deliberately carries a secret-shaped value that the
 * event does NOT declare — it must never appear in the audit row.
 */
class TeamMemberInvited implements ProvidesAuditPayload
{
    public function __construct(
        public Model $invitedTeam,
        public string $inviteToken,
    ) {}

    public function auditEventName(): string
    {
        return 'team.member-invited';
    }

    public function auditPayload(): array
    {
        return [
            'subject' => $this->invitedTeam,
            'old' => [],
            'new' => ['role' => 'viewer'],
            'metadata' => ['channel' => 'email'],
        ];
    }
}

/** Registered event without the contract: recorded name-only. */
class ReportExported
{
    public function __construct(public string $exportPayload = '') {}
}

/** Declares an invalid name — the listener must swallow it, not crash dispatch. */
class BadPayloadEvent implements ProvidesAuditPayload
{
    public function auditEventName(): string
    {
        return 'bad   name';
    }

    public function auditPayload(): array
    {
        return [];
    }
}
