<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\ApprovalAuditCoordinator;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\ApprovalWorkflowAdapter;
use Hashox\AuditTrail\Contracts\ProvidesApprovalTransition;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Listeners\ApprovalAuditListener;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Tests the optional approval-workflow adapter
 * ("approval workflow connection", v2.0).
 *
 * The seam is opt-in and depends only on the documented contract: with
 * the shipped defaults nothing records and the adapter binding resolves
 * to an inert no-op; enabling it notifies a host adapter that implements
 * {@see ApprovalWorkflowAdapter} and nothing else.
 * Requested/pending/approved/applied transitions each write one
 * tenant-safe audit entry whose metadata carries the correlation chain.
 * An audited change cannot be marked `applied` before `approved`
 * (a fresh chain or a request-only chain refuses `applied`).
 * Duplicate or replayed callbacks are idempotent (a re-sent state or a
 * redelivered callback id returns the existing entry, no second row).
 * Authorization and failure follow the existing audit contracts: a
 * throwing adapter never fails the recorded transition, a null-scope
 * caller is refused while tenancy is on, and an unpersisted subject is
 * rejected before any read/write.
 *
 * The state machine, ordering, idempotency and tenant scoping all live in the
 * internal {@see ApprovalAuditCoordinator}; these tests drive it directly for
 * the rule evidence and through the listener/provider for the wiring evidence.
 * Fixture adapters, resolver and event classes ship in this file, following the
 * bounded file-scope precedent.
 */
final class ApprovalWorkflowTest extends TestCase
{
    private static ?object $baseMigration = null;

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

        // No test order may decide the config or the fixtures' static state:
        // start from the shipped defaults (approval OFF, tenancy OFF) and reset
        // every controllable static.
        RecordingApprovalAdapter::$calls = [];
        ApprovalFixedTenantResolver::$current = null;

        $this->packageConfig([
            'models' => [],
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
            'failure.mode' => 'report',
            'queue.enabled' => false,
            'approval.enabled' => false,
            'approval.adapter' => null,
            'approval.event_prefix' => 'approval',
            'approval.events' => [],
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Opt-in, contract-only dependency
    // ------------------------------------------------------------------

    public function test_a_disabled_seam_records_nothing_and_the_adapter_binding_is_inert(): void
    {
        // The binding always resolves (the coordinator depends on it), but the
        // shipped default is an inert no-op — a record-only install syncs
        // nothing externally and never crashes.
        self::assertInstanceOf(ApprovalWorkflowAdapter::class, app(ApprovalWorkflowAdapter::class));

        // approval.enabled defaults to false: record() is fail-closed.
        self::assertNull($this->coordinator()->record('requested', $this->makeArticle(), 'R-disabled'));
        self::assertSame(0, Audit::query()->where('event', 'approval.requested')->count());
        self::assertSame([], RecordingApprovalAdapter::$calls);
    }

    public function test_the_happy_chain_records_every_state_and_notifies_the_adapter(): void
    {
        $this->enableApproval(['approval.adapter' => RecordingApprovalAdapter::class]);
        $subject = $this->makeArticle();

        $requested = $this->coordinator()->record('requested', $subject, 'R-1', 'cb-req');
        $pending = $this->coordinator()->record('pending', $subject, 'R-1');
        $approved = $this->coordinator()->record('approved', $subject, 'R-1', 'cb-appr');
        $applied = $this->coordinator()->record('applied', $subject, 'R-1');

        // One entry per state, named `{prefix}.{state}`.
        foreach (['requested', 'pending', 'approved', 'applied'] as $state) {
            self::assertSame(1, Audit::query()->where('event', "approval.{$state}")->count(), "one approval.{$state} entry");
        }

        self::assertNotNull($applied);
        $metadata = (array) $applied->metadata;
        self::assertSame('R-1', $metadata['approval_reference'], 'The chain reference is stored.');
        self::assertSame('applied', $metadata['approval_state']);
        // The cumulative history reconstructs the whole chain from the newest entry.
        self::assertSame(
            ['requested', 'pending', 'approved', 'applied'],
            array_column((array) $metadata['approval_history'], 'state'),
            'The newest entry carries the full transition history.',
        );

        // The configured adapter is notified once per newly recorded state.
        self::assertSame(
            ['requested', 'pending', 'approved', 'applied'],
            array_column(RecordingApprovalAdapter::$calls, 'state'),
        );
        self::assertSame(['R-1', 'R-1', 'R-1', 'R-1'], array_column(RecordingApprovalAdapter::$calls, 'reference'));

        self::assertNotNull($requested);
        self::assertNotNull($pending);
        self::assertNotNull($approved);
    }

    // ------------------------------------------------------------------
    // Applied is unreachable before approval
    // ------------------------------------------------------------------

    public function test_applied_is_refused_on_a_fresh_chain(): void
    {
        $this->enableApproval();

        $this->expectException(LogicException::class);
        $this->coordinator()->record('applied', $this->makeArticle(), 'R-fresh');
    }

    public function test_applied_is_refused_after_request_without_approval(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();
        $this->coordinator()->record('requested', $subject, 'R-2');

        $this->expectException(LogicException::class);
        try {
            $this->coordinator()->record('applied', $subject, 'R-2');
        } finally {
            // The refused transition wrote nothing.
            self::assertSame(0, Audit::query()->where('event', 'approval.applied')->count());
        }
    }

    public function test_applied_succeeds_only_after_approval(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();
        $this->coordinator()->record('requested', $subject, 'R-3');
        $this->coordinator()->record('approved', $subject, 'R-3');

        $applied = $this->coordinator()->record('applied', $subject, 'R-3');

        self::assertNotNull($applied);
        self::assertSame(1, Audit::query()->where('event', 'approval.applied')->count());
    }

    // ------------------------------------------------------------------
    // Duplicate / replayed callbacks are idempotent
    // ------------------------------------------------------------------

    public function test_replaying_the_same_state_returns_the_existing_entry(): void
    {
        $this->enableApproval(['approval.adapter' => RecordingApprovalAdapter::class]);
        $subject = $this->makeArticle();
        $this->coordinator()->record('requested', $subject, 'R-4');
        $first = $this->coordinator()->record('approved', $subject, 'R-4');

        $replay = $this->coordinator()->record('approved', $subject, 'R-4');

        self::assertNotNull($first);
        self::assertSame($first->getKey(), $replay?->getKey(), 'A replayed state returns the recorded entry.');
        self::assertSame(1, Audit::query()->where('event', 'approval.approved')->count(), 'No duplicate row.');
        // The adapter is notified once, not on the replay.
        self::assertSame(['requested', 'approved'], array_column(RecordingApprovalAdapter::$calls, 'state'));
    }

    public function test_a_redelivered_callback_id_is_idempotent_across_states(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();
        $requested = $this->coordinator()->record('requested', $subject, 'R-5', 'cb-dup');

        // The same delivery id re-sent (even naming a different state) is the
        // same replayed callback: answered with the entry that recorded it.
        $replay = $this->coordinator()->record('approved', $subject, 'R-5', 'cb-dup');

        self::assertSame($requested?->getKey(), $replay?->getKey(), 'A redelivered callback id is idempotent.');
        self::assertSame(0, Audit::query()->where('event', 'approval.approved')->count());
        self::assertSame(1, Audit::query()->count(), 'Exactly one entry exists.');
    }

    public function test_a_replayed_request_mid_chain_is_refused_not_re_recorded(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();
        $this->coordinator()->record('requested', $subject, 'R-6');
        $this->coordinator()->record('approved', $subject, 'R-6');

        // A fresh `requested` (no callback id) against a chain already at
        // `approved` restarts nothing: the state machine refuses it.
        $this->expectException(LogicException::class);
        try {
            $this->coordinator()->record('requested', $subject, 'R-6');
        } finally {
            self::assertSame(1, Audit::query()->where('event', 'approval.requested')->count());
        }
    }

    // ------------------------------------------------------------------
    // Authorization and failure follow existing audit contracts
    // ------------------------------------------------------------------

    public function test_a_throwing_adapter_never_fails_the_recorded_transition(): void
    {
        Log::spy();
        $this->enableApproval(['approval.adapter' => ThrowingApprovalAdapter::class]);

        // The write already stands when the adapter runs, so its throwable is
        // caught and reported once — never propagated, never a write failure.
        $entry = $this->coordinator()->record('requested', $this->makeArticle(), 'R-throw');

        self::assertNotNull($entry);
        self::assertSame(1, Audit::query()->where('event', 'approval.requested')->count());
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_a_null_scope_caller_is_refused_while_tenancy_is_enabled(): void
    {
        $this->enableTenancy();
        $this->asTenant(null);
        $this->enableApproval();

        // The API-and-tenant decision's fail-closed: no resolvable tenant → refused, no write.
        $this->expectException(LogicException::class);
        try {
            $this->coordinator()->record('requested', $this->makeArticle(), 'R-null');
        } finally {
            self::assertSame(0, Audit::query()->count());
        }
    }

    public function test_an_unpersisted_subject_is_rejected_before_any_write(): void
    {
        $this->enableApproval();

        $this->expectException(InvalidArgumentException::class);
        $this->coordinator()->record('requested', new Article(), 'R-unpersisted');
    }

    // ------------------------------------------------------------------
    // Tenant-safe metadata and isolation (the API-and-tenant decision)
    // ------------------------------------------------------------------

    public function test_transitions_store_the_resolved_tenant(): void
    {
        $this->enableTenancy();
        $this->asTenant('acme');
        $this->enableApproval();

        $subject = $this->makeArticle();
        $entry = $this->coordinator()->record('requested', $subject, 'R-tenant');

        self::assertSame('acme', $entry?->tenant_id, 'The entry carries the resolved tenant.');
        self::assertSame('acme', Audit::query()->where('event', 'approval.requested')->value('tenant_id'));
    }

    public function test_a_foreign_tenant_cannot_extend_or_apply_another_tenants_chain(): void
    {
        $this->enableTenancy();
        $this->enableApproval();
        $subject = $this->makeArticle();

        $this->asTenant('acme');
        $this->coordinator()->record('requested', $subject, 'R-shared');
        $this->coordinator()->record('approved', $subject, 'R-shared');

        // Tenant "globex" sees no chain for the same reference (isolation), so
        // it can neither continue acme's chain nor mark it applied (+).
        $this->asTenant('globex');

        $this->expectException(LogicException::class);
        try {
            $this->coordinator()->record('applied', $subject, 'R-shared');
        } finally {
            self::assertSame(0, Audit::query()->where('tenant_id', 'globex')->count(), 'no row is written under the foreign tenant');
            self::assertSame(2, Audit::query()->where('tenant_id', 'acme')->count(), 'acme chain is untouched');
        }
    }

    // ------------------------------------------------------------------
    // QA — rejection path (bounded-decision terminal state)
    // ------------------------------------------------------------------

    public function test_rejection_is_terminal(): void
    {
        $this->enableApproval(['approval.adapter' => RecordingApprovalAdapter::class]);
        $subject = $this->makeArticle();
        $this->coordinator()->record('requested', $subject, 'R-rej');
        $rejected = $this->coordinator()->record('rejected', $subject, 'R-rej');

        self::assertNotNull($rejected);
        self::assertSame(1, Audit::query()->where('event', 'approval.rejected')->count());

        // A rejected chain cannot later be approved or applied.
        $this->expectException(LogicException::class);
        try {
            $this->coordinator()->record('approved', $subject, 'R-rej');
        } finally {
            self::assertSame(0, Audit::query()->where('event', 'approval.approved')->count());
            self::assertSame(['requested', 'rejected'], array_column(RecordingApprovalAdapter::$calls, 'state'));
        }
    }

    // ------------------------------------------------------------------
    // Listener + provider wiring
    // ------------------------------------------------------------------

    public function test_the_listener_records_a_declaring_event_and_skips_others(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();

        $events = $this->app->make(EventsDispatcher::class);
        $events->listen(HostApprovalCallback::class, ApprovalAuditListener::class . '@handle');
        $events->listen(PlainApprovalEvent::class, ApprovalAuditListener::class . '@handle');

        // A declaring event records through the coordinator.
        event(new HostApprovalCallback($subject, 'requested', 'R-listen', 'cb-l'));
        self::assertSame(1, Audit::query()->where('event', 'approval.requested')->count());

        // An event WITHOUT the contract is skipped, never fabricated.
        event(new PlainApprovalEvent());
        self::assertSame(1, Audit::query()->count(), 'a non-declaring event records nothing');
    }

    public function test_the_listener_swallows_an_out_of_order_callback(): void
    {
        $this->enableApproval();
        $subject = $this->makeArticle();

        $events = $this->app->make(EventsDispatcher::class);
        $events->listen(HostApprovalCallback::class, ApprovalAuditListener::class . '@handle');

        // `applied` with no prior state is refused by the state machine, but the
        // listener must not break the host's dispatch loop (the split).
        event(new HostApprovalCallback($subject, 'applied', 'R-oob'));

        self::assertSame(0, Audit::query()->count());
    }

    public function test_the_provider_wires_approval_events_at_boot(): void
    {
        $subject = $this->makeArticle();
        $this->packageConfig([
            'approval.enabled' => true,
            'approval.events' => [HostApprovalCallback::class],
        ]);
        $this->rebootProvider();

        event(new HostApprovalCallback($subject, 'requested', 'R-boot', 'cb-b'));

        self::assertSame(1, Audit::query()->where('event', 'approval.requested')->count());
    }

    public function test_a_missing_approval_event_class_fails_boot(): void
    {
        $this->packageConfig([
            'approval.enabled' => true,
            'approval.events' => ['App\\Events\\DoesNotExist'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->rebootProvider();
    }

    // ------------------------------------------------------------------
    // interplay — queued mode defers the write
    // ------------------------------------------------------------------

    public function test_queued_mode_defers_the_write_and_skips_adapter_notification(): void
    {
        Queue::fake();
        config([
            'queue.default' => 'at042-fake',
            'queue.connections.at042-fake' => ['driver' => 'database', 'table' => 'jobs'],
        ]);
        $this->enableApproval(['approval.adapter' => RecordingApprovalAdapter::class, 'queue.enabled' => true]);

        $result = $this->coordinator()->record('requested', $this->makeArticle(), 'R-queued');

        // The custom seam dispatches a job and returns null in queued mode; the
        // audit metadata still rides the job, but the adapter is NOT notified
        // (nothing adopted yet — bounded decision, see the contract docblock).
        self::assertNull($result);
        self::assertSame(0, Audit::query()->where('event', 'approval.requested')->count());
        Queue::assertPushed(StoreAuditLog::class);
        self::assertSame([], RecordingApprovalAdapter::$calls);

        config(['audit-trail.queue.enabled' => false]);
    }

    // ------------------------------------------------------------------
    // Harness helpers
    // ------------------------------------------------------------------

    private function coordinator(): ApprovalAuditCoordinator
    {
        return app(ApprovalAuditCoordinator::class);
    }

    /**
     * Enable the seam (and optionally set approval.* overrides), dropping any
     * resolved config/adapter singleton so the new values take effect this test.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableApproval(array $overrides = []): void
    {
        $this->packageConfig(array_merge(['approval.enabled' => true], $overrides));
        $this->app->forgetInstance(ApprovalWorkflowAdapter::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function enableTenancy(array $overrides = []): void
    {
        $this->packageConfig(array_merge([
            'tenant.enabled' => true,
            'tenant.resolver' => ApprovalFixedTenantResolver::class,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ], $overrides));

        $this->app->forgetInstance(TenantResolver::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        ApprovalFixedTenantResolver::$current = $tenant;
    }

    /**
     * Re-run provider boot() so the boot-time listener registration picks up a
     * changed `approval.events` (the code-level equivalent of a fresh boot;
     * mirrors the RestoreAuditTest/TenantIsolationTest re-registration pattern).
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
 * A controllable {@see ApprovalWorkflowAdapter} fixture: records every
 * notification in a static the test asserts on and resets in setUp. Holds no
 * secret — it stands in for a host's own approval-plugin sync.
 */
final class RecordingApprovalAdapter implements ApprovalWorkflowAdapter
{
    /** @var list<array{state: string, reference: string, id: mixed}> */
    public static array $calls = [];

    public function onTransition(Audit $audit, string $state, string $reference): void
    {
        self::$calls[] = ['state' => $state, 'reference' => $reference, 'id' => $audit->getKey()];
    }
}

/**
 * An adapter whose external call always fails, to prove the discipline: a
 * throwing adapter never fails (or rolls back) the recorded transition.
 */
final class ThrowingApprovalAdapter implements ApprovalWorkflowAdapter
{
    public function onTransition(Audit $audit, string $state, string $reference): void
    {
        throw new RuntimeException('external approval workflow unreachable');
    }
}

/**
 * A {@see TenantResolver} fixture the test flips per scenario, so the real
 * provider binding (config → container) is exercised end to end. Reset in
 * setUp; never holds a secret.
 */
final class ApprovalFixedTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}

/**
 * A host application event declaring one approval callback through the
 * {@see ProvidesApprovalTransition} contract — the shape a host's own
 * approval plugin dispatches and maps onto the package listener.
 */
final class HostApprovalCallback implements ProvidesApprovalTransition
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly Model $subject,
        private readonly string $state,
        private readonly string $reference,
        private readonly ?string $callbackId = null,
        private readonly array $payload = [],
    ) {}

    public function approvalReference(): string
    {
        return $this->reference;
    }

    public function approvalState(): string
    {
        return $this->state;
    }

    public function approvalSubject(): Model
    {
        return $this->subject;
    }

    public function approvalCallbackId(): ?string
    {
        return $this->callbackId;
    }

    public function approvalPayload(): array
    {
        return $this->payload;
    }
}

/**
 * An event WITHOUT the {@see ProvidesApprovalTransition} contract, proving the
 * listener skips it rather than reflecting into host properties.
 */
final class PlainApprovalEvent
{
    public string $note = 'not an approval transition';
}
