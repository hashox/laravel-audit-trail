<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\BuildAuditLogBatch;
use Hashox\AuditTrail\Actions\PersistAuditEvent;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Jobs\StoreAuditLogBatch;
use Hashox\AuditTrail\Managers\AuditManagerImpl;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use PDOException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * Tests opt-in batch queue logging: the documented "batch
 * logging" and "queue improvements" behavior, with the queue decision
 * applied per item.
 *
 * Batch mode is opt-in (`queue.batch.enabled` defaults to false) and
 * synchronous logging remains the default; with queueing on but batching
 * off the single-job path is unchanged. — `queue.batch.size`,
 * `queue.queue` and the connection are configurable and bounded (hard cap
 * {@see AuditConfig::MAX_BATCH_SIZE}); a flush never dispatches a batch
 * above the configured size. — each item keeps its own frozen event
 * timestamp, actor, request context and entry_uuid identity. — item
 * failures are isolated and retried per the queue decision: transient
 * releases without reporting, terminal failures report exactly once per
 * LOST item, never payload values. — oversized or malformed batches
 * fail whole before any write; nothing lands partially.
 *
 * Dispatch assertions run on {@see Queue::fake()}; worker attempts use
 * Laravel's native `withFakeQueueInteractions` harness (the test
 * conventions throughout).
 */
class AuditBatchQueueTest extends TestCase
{
    private static ?object $baseMigration = null;

    /**
     * @var array<string, mixed>
     */
    private array $serverSnapshot = [];

    /**
     * @var list<string>
     */
    private array $logFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['argv', 'argc', 'REQUEST_METHOD'] as $key) {
            $this->serverSnapshot[$key] ??= $_SERVER[$key] ?? null;
        }

        // harness baseline: no fabricated HTTP shape outside a test
        // that explicitly binds one (bindHttpRequest()).
        unset($_SERVER['argv'], $_SERVER['REQUEST_METHOD']);
        $this->app->offsetUnset('queue.job');

        // Dispatch notices are once-per-process by design; tests that observe
        // reporting behavior must start from a clean slate.
        $notices = new ReflectionProperty(AuditManagerImpl::class, 'dispatchNotices');
        $notices->setValue(null, []);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ($this->logFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->logFiles = [];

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

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // Consumer-owned publishable stub, executed the way `migrate` would
        // (convention); carries entry_uuid + unique index since.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (\Illuminate\Support\Facades\Schema::hasTable('batch_posts')) {
            return;
        }

        \Illuminate\Support\Facades\Schema::create('batch_posts', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    // ------------------------------------------------------------------
    // Batch mode is opt-in; sync and single-queue defaults unchanged
    // ------------------------------------------------------------------

    public function test_batch_mode_is_disabled_by_default_and_sync_logging_remains_the_default(): void
    {
        Queue::fake();

        self::assertFalse((bool) config('audit-trail.queue.enabled'), 'Queueing defaults to off.');
        self::assertFalse((bool) config('audit-trail.queue.batch.enabled'), 'batch mode is opt-in.');

        $post = BatchedPost::query()->create(['title' => 'Sync default']);

        $audit = $this->onlyAuditFor($post);
        self::assertNull($audit->getAttribute('entry_uuid'), 'The sync path writes no idempotency key (behavior).');
        Queue::assertNothingPushed();
    }

    public function test_with_queueing_on_but_batching_off_the_single_job_path_is_unchanged(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.enabled', false);

        BatchedPost::query()->create(['title' => 'Single mode']);

        // QueueFake::assertPushedOn's third parameter is a truth-test
        // callback, not a count — assert queue name and count separately.
        Queue::assertPushedOn('audit-batch', StoreAuditLog::class);
        Queue::assertPushed(StoreAuditLog::class, 1);
        Queue::assertNotPushed(StoreAuditLogBatch::class);
        self::assertSame(0, Audit::query()->count(), 'The entry is queued, not written inline.');
    }

    public function test_batch_enabled_without_queueing_is_ignored_and_writes_synchronously(): void
    {
        Queue::fake();

        config()->set('audit-trail.queue.batch.enabled', true);
        config()->set('audit-trail.queue.enabled', false);

        $post = BatchedPost::query()->create(['title' => 'Batch without queue']);

        Queue::assertNothingPushed();
        self::assertSame(1, Audit::query()->where('auditable_id', (string) $post->getKey())->count(), 'With queueing off the synchronous default is byte-for-byte unchanged.');
        self::assertNull(Audit::query()->where('auditable_id', (string) $post->getKey())->value('entry_uuid'), 'The sync path stays entry_uuid-free.');
    }

    // ------------------------------------------------------------------
    // Configurable, bounded batch dispatch
    // ------------------------------------------------------------------

    public function test_batch_mode_buffers_and_dispatches_one_job_at_the_configured_size(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);
        config()->set('audit-trail.failure.mode', 'strict');

        BatchedPost::query()->create(['title' => 'First']);

        Queue::assertNotPushed(StoreAuditLogBatch::class, 'Below the size trigger nothing dispatches yet.');
        self::assertSame(0, Audit::query()->count());

        BatchedPost::query()->create(['title' => 'Second']);

        Queue::assertPushedOn('audit-batch', StoreAuditLogBatch::class);

        $job = $this->pushedBatchJob();

        self::assertSame('at038-queue', $job->connection, 'The queue connection is configurable.');
        self::assertTrue($job->afterCommit, 'the queue decision row 3: after-commit dispatch, per batch.');
        self::assertSame(3, $job->tries, ' default tries ride the batch job.');
        self::assertSame([10, 60, 300], $job->backoff, ' default backoff ladder rides the batch job.');
        self::assertSame(2, $job->maxSize, 'The capture-time size bound travels with the job.');
        self::assertSame('strict', $job->mode, 'Provenance only: the capture-time failure.mode rides the job, while every terminal report is emitted in report semantics ( anti-footgun, StoreAuditLogBatch::failed).');
        self::assertCount(2, $job->items);
        self::assertSame(0, Audit::query()->count(), 'Batching writes nothing inline.');
    }

    public function test_the_age_trigger_flushes_the_oldest_item_once_max_wait_passes(): void
    {
        Carbon::setTestNow('2026-12-10 08:00:00');

        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 50);
        config()->set('audit-trail.queue.batch.max_wait', 10);

        $aged = BatchedPost::query()->create(['title' => 'Aged item']);

        Queue::assertNotPushed(StoreAuditLogBatch::class);

        // The size trigger never fires, but the oldest buffered item passes
        // max_wait — the next capture (or any lifecycle hook) flushes it.
        Carbon::setTestNow('2026-12-10 08:00:11');
        BatchedPost::query()->create(['title' => 'Fresh item']);

        Queue::assertPushed(StoreAuditLogBatch::class, 1);

        $job = $this->pushedBatchJob();

        self::assertCount(2, $job->items, 'The age trigger flushes on the NEXT capture, which buffers first — the aged item leads, the fresh one rides along (bounded latency, nothing left behind).');
        self::assertSame((string) $aged->getKey(), (string) $job->items[0]['auditable_id']);

        BatchedPost::query()->create(['title' => 'Third item']);
        $this->flushBuffer();

        Queue::assertPushed(StoreAuditLogBatch::class, 2);
    }

    public function test_batch_configuration_values_are_bounded(): void
    {
        // Bounds, proven through the typed snapshot the capture reads.
        $clamped = AuditConfig::fromArray([
            'queue' => ['batch' => ['enabled' => true, 'size' => 9999, 'max_wait' => 999_999]],
        ]);

        self::assertSame(AuditConfig::MAX_BATCH_SIZE, $clamped->queueBatchSize, 'size is clamped to the hard cap (bounded serialized payload).');
        self::assertSame(3600, $clamped->queueBatchMaxWait, 'max_wait is clamped to one hour.');

        $floored = AuditConfig::fromArray([
            'queue' => ['batch' => ['enabled' => true, 'size' => 0, 'max_wait' => -5]],
        ]);

        self::assertSame(1, $floored->queueBatchSize, 'size floors at 1 — never a zero-item or unbounded batch.');
        self::assertSame(0, $floored->queueBatchMaxWait, 'max_wait floors at 0 (flush on every capture).');

        // The builder refuses an oversized group even when called with a
        // raised cap: the hard ceiling wins (capture AND worker read it).
        $items = array_map(
            static fn (int $i): array => self::validItem("row-{$i}"),
            range(1, AuditConfig::MAX_BATCH_SIZE + 1),
        );

        $this->expectException(\InvalidArgumentException::class);
        app(BuildAuditLogBatch::class)->build($items, 999_999);
    }

    public function test_an_oversized_flush_is_chunked_into_bounded_jobs_never_one_oversized_batch(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);

        $posts = [];
        for ($i = 1; $i <= 5; ++$i) {
            $posts[] = BatchedPost::query()->create(['title' => "Post {$i}"]);
        }

        // Size-triggered flushes at items 2 and 4; the remaining item rides
        // the terminating/lifecycle flush.
        $this->flushBuffer();

        $jobs = [];
        Queue::assertPushed(StoreAuditLogBatch::class, function (StoreAuditLogBatch $job) use (&$jobs): bool {
            $jobs[] = $job;

            return true;
        });

        self::assertCount(3, $jobs, 'Five items at size 2 become three bounded batches.');
        self::assertSame([2, 2, 1], array_map(static fn (StoreAuditLogBatch $job): int => count($job->items), $jobs));

        foreach ($jobs as $job) {
            self::assertLessThanOrEqual(2, count($job->items), 'No dispatched batch exceeds the configured size.');
            $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));
        }

        foreach ($posts as $post) {
            self::assertSame(1, Audit::query()->where('auditable_id', (string) $post->getKey())->count());
        }
        self::assertSame(5, Audit::query()->count(), 'Every buffered item lands exactly once.');
    }

    // ------------------------------------------------------------------
    // Per-item frozen context, actor, event time and identity
    // ------------------------------------------------------------------

    public function test_each_item_retains_its_own_event_time_actor_context_and_idempotency_identity(): void
    {
        $user = $this->actingAsUser();

        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 3);
        // This test travels hours between captures; keep the age trigger out
        // of the way so the SIZE trigger alone forms the batch.
        config()->set('audit-trail.queue.batch.max_wait', 3600);

        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->bindHttpRequest('/batch/1', 'POST', '203.0.113.1', 'agent one');
        $first = BatchedPost::query()->create(['title' => 'One', 'password' => 'sup3r-s3cr3t-value']);

        Carbon::setTestNow('2026-12-10 09:05:00');
        $this->bindHttpRequest('/batch/2', 'PUT', '203.0.113.2', 'agent two');
        $second = BatchedPost::query()->create(['title' => 'Two']);

        // The worker runs hours later on a different clock; nothing it does
        // may move any item's event time or re-resolve the request.
        Carbon::setTestNow('2026-12-10 12:34:56');
        $this->bindHttpRequest('/batch/3', 'GET', '203.0.113.3', 'agent three');
        $third = BatchedPost::query()->create(['title' => 'Three']);

        $job = $this->pushedBatchJob();

        self::assertCount(3, $job->items);

        $uuids = array_column($job->items, 'entry_uuid');
        self::assertCount(3, array_unique($uuids), 'Every item carries its OWN idempotency identity.');

        self::assertStringNotContainsString(
            'sup3r-s3cr3t-value',
            (string) json_encode($job->items),
            'Batch items are sanitized upstream; secrets never ride into the queue.'
        );

        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        $rows = [
            (string) $first->getKey() => $this->onlyAuditFor($first),
            (string) $second->getKey() => $this->onlyAuditFor($second),
            (string) $third->getKey() => $this->onlyAuditFor($third),
        ];

        self::assertSame('2026-12-10 09:00:00', $rows[(string) $first->getKey()]->created_at?->toDateTimeString(), ' clock rule: item 1 keeps its capture time.');
        self::assertSame('2026-12-10 09:05:00', $rows[(string) $second->getKey()]->created_at?->toDateTimeString(), ' clock rule: item 2 keeps its capture time.');
        self::assertSame('2026-12-10 12:34:56', $rows[(string) $third->getKey()]->created_at?->toDateTimeString(), ' clock rule: item 3 keeps its capture time.');

        foreach ($rows as $id => $audit) {
            self::assertSame($user->getKey(), $audit->user_id, 'The actor rides each item snapshot.');
            self::assertNotNull($audit->getAttribute('entry_uuid'));
        }

        self::assertSame('http://localhost/batch/1', $rows[(string) $first->getKey()]->url);
        self::assertSame('203.0.113.1', $rows[(string) $first->getKey()]->ip_address);
        self::assertSame('agent one', $rows[(string) $first->getKey()]->user_agent);
        self::assertSame('203.0.113.2', $rows[(string) $second->getKey()]->ip_address);
        self::assertSame('agent two', $rows[(string) $second->getKey()]->user_agent);
        self::assertSame('203.0.113.3', $rows[(string) $third->getKey()]->ip_address);
    }

    // ------------------------------------------------------------------
    // Idempotency, isolated item failure, the queue decision's retry discipline
    // ------------------------------------------------------------------

    public function test_duplicate_delivery_of_a_batch_stores_exactly_one_row_per_logical_event(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);

        $first = BatchedPost::query()->create(['title' => 'Delivered twice A']);
        $second = BatchedPost::query()->create(['title' => 'Delivered twice B']);

        $job = $this->pushedBatchJob();

        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        self::assertSame(1, Audit::query()->where('auditable_id', (string) $first->getKey())->count(), 'At-least-once delivery must not duplicate history.');
        self::assertSame(1, Audit::query()->where('auditable_id', (string) $second->getKey())->count());
        self::assertSame(2, Audit::query()->count(), 'QA note: exactly one row per logical event.');
    }

    public function test_a_transient_batch_failure_releases_with_backoff_and_the_retry_stores_one_row_per_item(): void
    {
        $reports = 0;
        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);

        $first = BatchedPost::query()->create(['title' => 'Transient A']);
        $second = BatchedPost::query()->create(['title' => 'Transient B']);

        $job = $this->pushedBatchJob();
        $job->withFakeQueueInteractions();

        // Attempt 1: the database is momentarily unavailable.
        $this->bindFailingStorage($this->transientFailure());
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        self::assertSame(0, Audit::query()->count());
        $job->assertReleased(10);
        $job->assertNotFailed();
        self::assertSame(0, $reports, 'Retries never report; only the terminal outcome does.');

        // Attempt 2 (QA note "dispatch a batch, retry it"): healthy again.
        $this->bindRealStorage();
        $job->job->attempts = 2;
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        self::assertSame(1, Audit::query()->where('auditable_id', (string) $first->getKey())->count());
        self::assertSame(1, Audit::query()->where('auditable_id', (string) $second->getKey())->count());
        self::assertSame(2, Audit::query()->count(), 'One final row per retried item.');
        self::assertSame(0, $reports, 'A recovered retry is not a failure at all.');
    }

    public function test_a_permanent_batch_failure_fails_the_job_and_reports_once_per_item_without_payload_values(): void
    {
        $path = $this->fileLogChannel('at038-terminal');
        config()->set('audit-trail.logging.channel', 'at038-terminal');

        $reported = [];
        Event::listen(AuditWriteException::class, function (AuditWriteException $event) use (&$reported): void {
            $reported[] = $event;
        });

        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);

        BatchedPost::query()->create(['title' => 'Lost A', 'body' => 's3cr3t-body-value']);
        BatchedPost::query()->create(['title' => 'Lost B']);

        $job = $this->pushedBatchJob();
        $job->withFakeQueueInteractions();

        $this->bindFailingStorage($this->permanentFailure());
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        $job->assertFailed();
        self::assertSame(0, Audit::query()->count(), 'A failed batch stored nothing partially.');
        self::assertCount(0, $reported, 'The failing attempt itself never reports mid-flight.');

        // The worker contract: fail() marks the job failed, then the worker
        // invokes failed — ONE terminal report per lost item.
        $job->failed($this->permanentFailure());

        self::assertCount(2, $reported, 'Exactly one terminal report per lost item.');
        foreach ($reported as $index => $report) {
            self::assertSame(AuditWriteException::ATTEMPT_QUEUED_TERMINAL, $report->attempt);
            self::assertSame($job->items[$index]['entry_uuid'], $report->entryUuid, 'Each report carries its own item identity.');
        }
        self::assertStringNotContainsString('s3cr3t-body-value', (string) file_get_contents($path), 'Reports carry ids and labels only, never payload values.');
        self::assertStringContainsString('Queued audit batch write failed permanently', (string) file_get_contents($path));
    }

    // ------------------------------------------------------------------
    // Oversized/malformed batches never partially corrupt stored data
    // ------------------------------------------------------------------

    public function test_a_malformed_or_oversized_delivered_batch_fails_whole_before_any_write(): void
    {
        $reported = [];
        Event::listen(AuditWriteException::class, function (AuditWriteException $event) use (&$reported): void {
            $reported[] = $event;
        });

        $good = self::validItem('row-good');
        $missingKey = self::validItem('row-nokey');
        unset($missingKey['entry_uuid']);

        $job = new StoreAuditLogBatch(items: [$good, $missingKey]);
        $job->withFakeQueueInteractions();

        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        $job->assertFailed();
        self::assertSame(0, Audit::query()->count(), 'The well-formed item did NOT land — the batch fails whole, before any write.');

        $job->failed(new RuntimeException('malformed batch'));

        self::assertCount(2, $reported, 'Every item of the rejected batch gets its one terminal report.');
        self::assertSame($good['entry_uuid'], $reported[0]->entryUuid);

        // Oversized delivered batch: the worker-side gate is the capture-time
        // bound serialized on the job, so a config raise in flight cannot
        // legitimize it.
        $oversized = new StoreAuditLogBatch(
            items: array_map(static fn (int $i): array => self::validItem("row-{$i}"), range(1, 5)),
            maxSize: 2,
        );
        $oversized->withFakeQueueInteractions();

        $oversized->handle(app(AuditStorage::class), app(PersistAuditEvent::class), app(BuildAuditLogBatch::class));

        $oversized->assertFailed();
        self::assertSame(0, Audit::query()->count(), 'An oversized batch cannot partially corrupt stored audit data.');
    }

    // ------------------------------------------------------------------
    // Buffer lifecycle — termination and worker/console flush hooks
    // ------------------------------------------------------------------

    public function test_the_buffer_flushes_when_the_process_terminates(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 50);

        BatchedPost::query()->create(['title' => 'Buffered at termination']);

        Queue::assertNotPushed(StoreAuditLogBatch::class);

        // The before-terminating backstop: whatever the triggers miss,
        // termination flushes — a buffered entry never dies with the process.
        $this->app->terminate();

        Queue::assertPushed(StoreAuditLogBatch::class, 1);
        self::assertCount(1, $this->pushedBatchJob()->items);
    }

    public function test_lifecycle_flush_hooks_register_only_while_batch_mode_is_enabled_at_boot(): void
    {
        Queue::fake();
        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 50);

        BatchedPost::query()->create(['title' => 'Buffered in a worker']);

        // This class boots with the shipped defaults (batch off), so the
        // provider registered NO lifecycle listeners (a default boot is
        // untouched) — dispatching the events must not flush anything.
        $events = $this->app->make('events');
        self::assertFalse($events->hasListeners(JobProcessed::class), 'No JobProcessed flush listener with batch mode off at boot.');

        $events->dispatch(new JobProcessed('at038-queue', new FakeJob(), []));
        $events->dispatch(new CommandFinished('audit-trail:prune', new ArrayInput([]), new NullOutput(), 0));

        Queue::assertNotPushed(StoreAuditLogBatch::class, 'With no hooks registered the buffer stays put (the termination/size/age triggers still own it).');

        // Boot-time variant, simulated the established way (a second TestCase
        // class in this file would never be collected by PHPUnit): re-run the
        // provider's boot-time registration with batch mode enabled.
        $provider = new AuditTrailServiceProvider($this->app);
        $register = new ReflectionMethod($provider, 'registerBatchFlushHooks');
        $register->invoke($provider);

        self::assertTrue($events->hasListeners(JobProcessed::class), 'The provider registers the worker flush hook when batch mode is enabled at boot.');

        // A real framework Job implementation stands in for the worker's
        // job instance — only the event dispatch matters, the job itself is
        // never executed here.
        $events->dispatch(new JobProcessed('at038-queue', new FakeJob(), []));

        Queue::assertPushed(StoreAuditLogBatch::class, 1, 'The queue-worker JobProcessed hook flushed the buffer.');

        BatchedPost::query()->create(['title' => 'Buffered in console']);

        $events->dispatch(new CommandFinished('audit-trail:prune', new ArrayInput([]), new NullOutput(), 0));

        Queue::assertPushed(StoreAuditLogBatch::class, 2, 'The console CommandFinished hook flushed the buffer.');
    }

    // ------------------------------------------------------------------
    // Degradation — batch dispatch failure falls back to single-item jobs
    // ------------------------------------------------------------------

    public function test_a_failed_batch_dispatch_degrades_to_single_item_jobs_per_entry(): void
    {
        // A queue whose batch push explodes (dead connection shape) while
        // single-item pushes succeed — the fallback must keep every entry.
        $this->app->instance('queue', new class extends QueueFake
        {
            /** @var list<StoreAuditLog> */
            public array $singles = [];

            public function __construct()
            {
                parent::__construct(app());
            }

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof StoreAuditLogBatch || $job === StoreAuditLogBatch::class) {
                    throw new RuntimeException('batch push exploded');
                }

                $result = parent::push($job, $data, $queue);

                if ($job instanceof StoreAuditLog) {
                    $this->singles[] = $job;
                }

                return $result;
            }
        });

        $this->enableBatch();
        config()->set('audit-trail.queue.batch.size', 2);

        $first = BatchedPost::query()->create(['title' => 'Fallback A']);
        $second = BatchedPost::query()->create(['title' => 'Fallback B']);

        /** @var QueueFake&object $fake */
        $fake = $this->app->make('queue');

        self::assertCount(2, $fake->singles, 'Both items degraded to the proven single-item job.');
        self::assertSame($first::class, $fake->singles[0]->data['auditable_type']);
        self::assertNotSame('', $fake->singles[0]->entryUuid);

        foreach ($fake->singles as $job) {
            $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));
        }

        self::assertSame(1, Audit::query()->where('auditable_id', (string) $first->getKey())->count());
        self::assertSame(1, Audit::query()->where('auditable_id', (string) $second->getKey())->count());
        self::assertSame(2, Audit::query()->count(), 'The fallback path loses nothing the single path would have delivered.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Enable queued + batch writes on a NON-sync connection. `audit-batch`
     * is the configured queue name (nested `queue.queue`, the queue decision).
     */
    private function enableBatch(string $connection = 'at038-queue'): void
    {
        config()->set("queue.connections.{$connection}", [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        config()->set('queue.default', $connection);
        config()->set('audit-trail.queue.enabled', true);
        config()->set('audit-trail.queue.connection', $connection);
        config()->set('audit-trail.queue.queue', 'audit-batch');
        config()->set('audit-trail.queue.batch.enabled', true);
    }

    private function pushedBatchJob(): StoreAuditLogBatch
    {
        $captured = null;

        Queue::assertPushed(StoreAuditLogBatch::class, function (StoreAuditLogBatch $job) use (&$captured): bool {
            $captured = $job;

            return true;
        });

        self::assertInstanceOf(StoreAuditLogBatch::class, $captured);

        return $captured;
    }

    private function flushBuffer(): void
    {
        $manager = $this->app->make(AuditManager::class);
        self::assertInstanceOf(AuditManagerImpl::class, $manager);
        $manager->flushBatchBuffer();
    }

    private function onlyAuditFor(Model $model): Audit
    {
        $rows = Audit::query()
            ->where('auditable_type', $model::class)
            ->where('auditable_id', (string) $model->getKey())
            ->get();

        self::assertCount(1, $rows, 'Exactly one audit entry expected for this subject.');

        return $rows->first();
    }

    /**
     * A structurally valid capture-shaped snapshot (the BuildAuditLogBatch
     * gate only inspects shape — values stay placeholder).
     *
     * @return array<string, mixed>
     */
    private static function validItem(string $id): array
    {
        return [
            'auditable_type' => BatchedPost::class,
            'auditable_id' => $id,
            'event' => 'created',
            'old_values' => [],
            'new_values' => ['title' => 'placeholder'],
            'changed_fields' => ['title'],
            'user_id' => null,
            'user_type' => null,
            'entry_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'metadata' => [],
            'created_at' => '2026-12-10 09:00:00',
        ];
    }

    private function bindFailingStorage(Throwable $failure): void
    {
        $this->app->instance(AuditStorage::class, new class($failure) implements AuditStorage
        {
            public function __construct(private readonly Throwable $failure) {}

            public function write(Audit $audit): void
            {
                throw $this->failure;
            }

            public function writeMany(iterable $audits): void
            {
                throw $this->failure;
            }

            public function deleteByUser(int|string $userId, ?string $userType = null): int
            {
                return 0;
            }

            public function anonymizeByUser(int|string $userId, ?string $userType = null): int
            {
                return 0;
            }
        });
    }

    private function bindRealStorage(): void
    {
        $this->app->instance(AuditStorage::class, new DatabaseStorage());
    }

    /**
     * transient shape: a QueryException whose errorInfo names
     * serialization failure (SQLSTATE 40001) — release-and-retry material.
     */
    private function transientFailure(): QueryException
    {
        $previous = new PDOException('SQLSTATE[40001]: Serialization error', 40001);
        $previous->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

        return new QueryException('audit-trail-sqlite', 'insert into "audit_logs" ...', [], $previous);
    }

    /**
     * permanent shape: an unknown-column failure no retry can fix.
     */
    private function permanentFailure(): QueryException
    {
        $previous = new PDOException('SQLSTATE[42S22]: Column not found', 1054);
        $previous->errorInfo = ['42S22', 1054, 'Unknown column entry_uuid'];

        return new QueryException('audit-trail-sqlite', 'insert into "audit_logs" ...', [], $previous);
    }

    private function fileLogChannel(string $name): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "audit-trail-{$name}-" . bin2hex(random_bytes(6)) . '.log';

        $this->logFiles[] = $path;

        config()->set("logging.channels.{$name}", ['driver' => 'single', 'path' => $path]);
        config()->set('logging.default', $name);

        return $path;
    }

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
}

/**
 * Trait-audited fixture local to (file-size budget — in-file
 * fixtures per the convention).
 */
class BatchedPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'batch_posts';

    /** @var list<string> */
    protected $fillable = ['title', 'body', 'password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
