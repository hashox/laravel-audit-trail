<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\PersistAuditEvent;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Managers\AuditManagerImpl;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PDOException;
use ReflectionProperty;
use Throwable;

/**
 * Tests opt-in queued audit logging, following the queue decision's
 * documented contract.
 *
 * `queue.enabled` defaults to false and the synchronous capture path
 * is byte-for-byte the behavior; enabling it dispatches
 * {@see StoreAuditLog} to the configured queue/connection; actor,
 * request context and event time are frozen at capture, before dispatch,
 * and the worker may not re-stamp them; duplicate delivery and
 * retry-after-worker-failure store exactly one row (entry_uuid + unique
 * index + insert-or-ignore); the sync-driver degradation, the
 * terminal-only report and the no-values-in-reports rule hold.
 *
 * Dispatch assertions run on {@see Queue::fake()}; the after-commit rule is
 * additionally proven against a real `database` queue so a rolled-back
 * business transaction demonstrably never enqueues (the queue decision's row 3).
 * Job-attempt interactions (release/fail) use Laravel's native
 * `withFakeQueueInteractions()` harness.
 */
final class QueuedAuditLoggingTest extends TestCase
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
        // (convention); since it carries entry_uuid + index.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (Schema::hasTable('queued_posts')) {
            return;
        }

        Schema::create('queued_posts', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    // ------------------------------------------------------------------
    // Sync default preserved
    // ------------------------------------------------------------------

    public function test_queue_is_disabled_by_default_and_the_sync_path_is_unchanged(): void
    {
        Queue::fake();

        self::assertFalse((bool) config('audit-trail.queue.enabled'), 'Queue_logs defaults to false.');

        $post = QueuedPost::query()->create(['title' => 'Sync default']);

        $audit = $this->onlyAuditFor($post);
        self::assertNull($audit->getAttribute('entry_uuid'), 'The sync path writes no idempotency key (behavior).');
        self::assertDatabaseHas('audit_logs', ['auditable_id' => (string) $post->getKey()]);
        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------------
    // Dispatch to the configured queue/connection
    // ------------------------------------------------------------------

    public function test_enabled_queueing_dispatches_to_the_configured_queue_and_connection(): void
    {
        Queue::fake();
        $this->enableQueue();

        $post = QueuedPost::query()->create([
            'title' => 'Queued',
            'password' => 'sup3r-s3cr3t-value',
        ]);

        self::assertSame(0, Audit::query()->count(), 'The entry is queued, not written inline.');
        self::assertNotNull($post->fresh(), 'The business mutation is never punished for queueing.');

        Queue::assertPushedOn('audit-heavy', StoreAuditLog::class);

        $job = $this->pushedJob();

        self::assertSame('at021-queue', $job->connection);
        self::assertTrue($job->afterCommit, 'the queue decision row 3: after-commit dispatch.');
        self::assertSame(3, $job->tries, ' default tries.');
        self::assertSame([10, 60, 300], $job->backoff, ' default backoff ladder.');
        self::assertSame('report', $job->mode);
        self::assertNotSame('', $job->entryUuid);
        self::assertSame($job->entryUuid, $job->data['entry_uuid']);
        self::assertStringNotContainsString(
            'sup3r-s3cr3t-value',
            (string) json_encode($job->data),
            'The snapshot is sanitized upstream; secrets never ride into the queue.'
        );
    }

    // ------------------------------------------------------------------
    // Capture-before-dispatch; worker must not re-stamp
    // ------------------------------------------------------------------

    public function test_actor_request_context_and_event_time_are_frozen_before_dispatch(): void
    {
        Carbon::setTestNow('2026-11-26 09:00:00');

        $user = $this->actingAsUser();
        $this->bindHttpRequest('/orders/9', 'POST', '203.0.113.7', 'agent');

        Queue::fake();
        $this->enableQueue();

        $post = QueuedPost::query()->create(['title' => 'Frozen at capture']);

        // The worker runs hours later on a different clock; nothing it does
        // may move event time or re-resolve the request (the queue decision).
        Carbon::setTestNow('2026-11-26 12:34:56');

        $job = $this->pushedJob();
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        $audit = $this->onlyAuditFor($post);

        self::assertSame('2026-11-26 09:00:00', $audit->created_at?->toDateTimeString(), ' clock rule: event time is capture time.');
        self::assertSame($user->getKey(), $audit->user_id, 'The actor rides the snapshot, never the worker context.');
        self::assertSame('http://localhost/orders/9', $audit->url);
        self::assertSame('203.0.113.7', $audit->ip_address);
        self::assertSame('agent', $audit->user_agent);
        self::assertSame('2026-11-26T09:00:00+00:00', $audit->metadata['_queued_at'] ?? null, ' lag marker stamped at dispatch.');
    }

    public function test_the_queued_record_matches_the_synchronous_capture_column_for_column(): void
    {
        // QA note: dispatch with Queue::fake, run the job, compare the
        // stored record with a synchronous capture of the same change.
        Carbon::setTestNow('2026-11-26 10:00:00');

        $syncPost = QueuedPost::query()->create(['title' => 'Parity', 'body' => 'same']);
        $sync = DB::table('audit_logs')->where('auditable_id', (string) $syncPost->getKey())->first();

        $this->enableQueue();
        Queue::fake();

        $queuedPost = QueuedPost::query()->create(['title' => 'Parity', 'body' => 'same']);
        $this->pushedJob()->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        $queued = DB::table('audit_logs')->where('auditable_id', (string) $queuedPost->getKey())->first();

        self::assertNotNull($sync);
        self::assertNotNull($queued);

        $normalized = static function (object $row): array {
            $attributes = (array) $row;
            unset($attributes['id'], $attributes['auditable_id'], $attributes['entry_uuid'], $attributes['metadata']);

            // The two subjects are different rows, so their own ids differ
            // inside new_values; every other byte must match.
            $new = json_decode((string) $attributes['new_values'], true);
            unset($new['id']);
            $attributes['new_values'] = json_encode($new);

            return $attributes;
        };

        self::assertSame($normalized($sync), $normalized($queued), 'Queued delivery stores the same columns the sync path stores ; only the idempotency key and lag metadata differ.');
        self::assertNotNull($queued->entry_uuid);
        self::assertNull($sync->entry_uuid);
    }

    // ------------------------------------------------------------------
    // Idempotency under duplicate delivery and retry
    // ------------------------------------------------------------------

    public function test_duplicate_delivery_of_the_same_job_stores_exactly_one_row(): void
    {
        Queue::fake();
        $this->enableQueue();

        $post = QueuedPost::query()->create(['title' => 'Delivered twice']);
        $job = $this->pushedJob();

        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        self::assertSame(
            1,
            Audit::query()->where('auditable_id', (string) $post->getKey())->count(),
            'At-least-once delivery must not duplicate history.'
        );
    }

    public function test_a_transient_worker_failure_releases_with_backoff_and_the_retry_stores_one_final_row(): void
    {
        $reports = 0;
        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        Queue::fake();
        $this->enableQueue();

        $post = QueuedPost::query()->create(['title' => 'Transient then retry']);
        $job = $this->pushedJob();
        $job->withFakeQueueInteractions();

        // Attempt 1: the database is momentarily unavailable.
        $this->bindFailingStorage($this->transientFailure());
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        self::assertSame(0, Audit::query()->count());
        $job->assertReleased(10);
        $job->assertNotFailed();
        self::assertSame(0, $reports, 'Retries never report; only the terminal outcome does.');

        // Attempt 2 (the QA note "retry the same job after a simulated
        // worker failure"): the connection is healthy again.
        $this->bindRealStorage();
        $job->job->attempts = 2;
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        self::assertSame(1, Audit::query()->where('auditable_id', (string) $post->getKey())->count(), 'One final row for the retried entry.');
        self::assertSame(0, $reports, 'A recovered retry is not a failure at all.');
    }

    // ------------------------------------------------------------------
    // Worker-source semantics, degradation and safe reporting
    // ------------------------------------------------------------------

    public function test_a_permanent_failure_fails_the_job_and_reports_once_without_payload_values(): void
    {
        $path = $this->fileLogChannel('at021-terminal');
        config()->set('audit-trail.logging.channel', 'at021-terminal');

        $reported = [];
        Event::listen(AuditWriteException::class, function (AuditWriteException $event) use (&$reported): void {
            $reported[] = $event;
        });

        Queue::fake();
        $this->enableQueue();

        QueuedPost::query()->create(['title' => 'Lost entry', 'body' => 's3cr3t-body-value']);
        $job = $this->pushedJob();
        $job->withFakeQueueInteractions();

        $this->bindFailingStorage($this->permanentFailure());
        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        $job->assertFailed();
        self::assertCount(0, $reported, 'The failing attempt itself never reports mid-flight.');

        // The worker contract: fail() marks the job failed, then the worker
        // invokes failed — the ONE terminal report.
        $job->failed($this->permanentFailure());

        self::assertCount(1, $reported);
        self::assertSame(AuditWriteException::ATTEMPT_QUEUED_TERMINAL, $reported[0]->attempt);
        self::assertSame($job->entryUuid, $reported[0]->entryUuid);
        self::assertStringNotContainsString('s3cr3t-body-value', (string) file_get_contents($path), 'Reports carry ids and labels only, never payload values.');
        self::assertStringContainsString('Queued audit write failed permanently', (string) file_get_contents($path));
    }

    public function test_a_sync_driver_connection_writes_through_the_sync_path_instead_of_dispatching(): void
    {
        Queue::fake();

        config()->set('queue.default', 'sync');
        config()->set('queue.connections.sync', ['driver' => 'sync']);
        config()->set('audit-trail.queue.enabled', true);

        $post = QueuedPost::query()->create(['title' => 'Degraded to sync']);

        Queue::assertNothingPushed();
        self::assertSame(1, Audit::query()->where('auditable_id', (string) $post->getKey())->count(), ' rule 3 (degraded): a sync connection executes inline, so the entry is written synchronously instead.');
        self::assertNotNull(Audit::query()->where('auditable_id', (string) $post->getKey())->value('entry_uuid'), 'The degraded write still carries the idempotency key.');
    }

    public function test_an_oversized_payload_is_truncated_and_flagged_before_dispatch(): void
    {
        Queue::fake();
        $this->enableQueue();
        config()->set('audit-trail.queue.max_payload_bytes', 1024);

        $post = QueuedPost::query()->create(['title' => 'Huge', 'body' => str_repeat('X', 20_000)]);

        $job = $this->pushedJob();

        self::assertLessThanOrEqual(1024, strlen((string) json_encode($job->data, JSON_INVALID_UTF8_SUBSTITUTE)), ' rule 2: the snapshot fits the configured byte cap.');
        self::assertTrue($job->data['metadata']['_truncated'] ?? false, 'A degraded entry must be flagged, never silently trimmed.');
        self::assertSame(0, Audit::query()->count());

        $job->handle(app(AuditStorage::class), app(PersistAuditEvent::class));

        $audit = $this->onlyAuditFor($post);
        self::assertTrue($audit->metadata['_truncated'] ?? false);
        self::assertLessThan(20_000, strlen((string) json_encode($audit->new_values)), 'The stored row carries a preview/skeleton, not the full blob.');
    }

    public function test_after_commit_dispatch_never_enqueues_for_a_rolled_back_transaction(): void
    {
        // Real `database` queue driver (jobs table ships with the framework
        // migrations loaded by the harness) — Queue::fake would bypass the
        // after-commit partitioning this proves.
        $this->enableQueue();

        try {
            DB::transaction(function (): void {
                QueuedPost::query()->create(['title' => 'Doomed']);

                throw new \RuntimeException('business rollback');
            });
        } catch (\RuntimeException) {
            // Expected: the queue decision's row 3.
        }

        self::assertSame(0, DB::table('jobs')->where('queue', 'audit-heavy')->count(), 'A rolled-back mutation never enqueues an audit job.');
        self::assertSame(0, Audit::query()->count());

        DB::transaction(function (): void {
            QueuedPost::query()->create(['title' => 'Committed']);
        });

        self::assertSame(1, DB::table('jobs')->where('queue', 'audit-heavy')->count(), 'The job rides the queue only after the commit.');

        $popped = Queue::connection('at021-queue')->pop('audit-heavy');

        self::assertNotNull($popped);
        $popped->fire();

        self::assertSame(1, Audit::query()->count(), 'The real worker path persists exactly the captured entry.');
    }

    // ------------------------------------------------------------------
    // Schema — entry_uuid idempotency column (migration set)
    // ------------------------------------------------------------------

    public function test_the_unique_index_on_entry_uuid_is_enforced_by_the_database(): void
    {
        $insert = static function (?string $uuid, string $id): void {
            DB::table('audit_logs')->insert([
                'auditable_type' => __CLASS__ . '@legacy',
                'auditable_id' => $id,
                'event' => 'created',
                'entry_uuid' => $uuid,
                'created_at' => '2026-11-26 09:00:00',
            ]);
        };

        $insert('11111111-1111-4111-8111-111111111111', 'row-a');

        try {
            $insert('11111111-1111-4111-8111-111111111111', 'row-b');
            self::fail('The unique index must reject a duplicate idempotency key.');
        } catch (QueryException $failure) {
            // The index exists to reject the row; each driver words that
            // rejection differently, so assert this driver's wording instead of
            // SQLite's (MySQL/MariaDB: "Duplicate entry", PostgreSQL: "duplicate
            // key value violates unique constraint").
            self::assertStringContainsString($this->uniqueViolationNeedle(), $failure->getMessage());
        }

        // NULLs never collide: sync rows keep entry_uuid = NULL on every
        // supported driver (the support decision, the queue decision).
        $insert('22222222-2222-4222-8222-222222222222', 'row-c');
        $insert(null, 'row-d');
        $insert(null, 'row-e');

        self::assertSame(4, Audit::query()->whereIn('auditable_id', ['row-a', 'row-c', 'row-d', 'row-e'])->count(), 'One keyed row plus two NULL-keyed sync-shape rows; the duplicate-key insert never landed.');
    }

    /**
     * Driver-specific wording of "a unique index rejected this row"; the
     * harness runs the same suite on SQLite, MySQL/MariaDB and PostgreSQL.
     */
    private function uniqueViolationNeedle(): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => 'Duplicate entry',
            'pgsql' => 'duplicate key value violates unique constraint',
            default => 'UNIQUE constraint failed',
        };
    }

    public function test_the_runtime_migration_upgrades_a_legacy_table_guarded(): void
    {
        // Index names are database-global on SQLite and the base stub already
        // owns audit_entry_uuid_index on audit_logs; production has exactly
        // one audit table per database, so the test drops the base copy
        // before exercising the upgrade path on a legacy-shaped table.
        Schema::dropIfExists('audit_logs');

        Schema::create('legacy_audit_logs', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('auditable_type');
            $table->string('auditable_id');
            $table->string('event');
            $table->timestamps();
        });

        config()->set('audit-trail.table_name', 'legacy_audit_logs');

        $migration = require __DIR__ . '/../../database/migrations-runtime/2026_11_26_000001_add_entry_uuid_to_audit_logs_table.php';

        self::assertFalse(Schema::hasColumn('legacy_audit_logs', 'entry_uuid'));

        $migration->up();
        $migration->up(); // Guarded: re-running is a no-op, not an error.

        self::assertTrue(Schema::hasColumn('legacy_audit_logs', 'entry_uuid'));
        self::assertTrue(Schema::hasIndex('legacy_audit_logs', 'audit_entry_uuid_index'));

        $migration->down();
        $migration->down(); // Guarded in the other direction as well.

        self::assertFalse(Schema::hasColumn('legacy_audit_logs', 'entry_uuid'));

        config()->set('audit-trail.table_name', 'audit_logs');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Enable queued writes on a NON-sync connection (the sync-driver case
     * is its own degradation test). `audit-heavy` is the configured queue
     * name (nested `queue.queue`, the queue decision adjudication of
     * flat `queue_name`).
     */
    private function enableQueue(string $connection = 'at021-queue'): void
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
        config()->set('audit-trail.queue.queue', 'audit-heavy');
    }

    private function pushedJob(): StoreAuditLog
    {
        $captured = null;

        Queue::assertPushed(StoreAuditLog::class, function (StoreAuditLog $job) use (&$captured): bool {
            $captured = $job;

            return true;
        });

        self::assertInstanceOf(StoreAuditLog::class, $captured);

        return $captured;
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
class QueuedPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'queued_posts';

    /** @var list<string> */
    protected $fillable = ['title', 'body', 'password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
