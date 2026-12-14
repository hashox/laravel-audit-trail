<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Tests Eloquent lifecycle events become sanitized,
 * persisted audit rows through the synchronous database path.
 *
 * The queue decision's table is exercised at the storage seam (a bound
 * failing {@see AuditStorage}) rather than by killing a real database, so
 * report/strict behavior, the exactly-one-report rule and the transaction
 * boundary matrix are all observable on the harness driver.
 *
 * Fixture models and tables live inside this file (convention) to keep
 * the feature within its file budget; the audit table comes from the
 * publishable stub, executed directly the way `migrate` would
 * convention).
 */
final class AuditCaptureTest extends TestCase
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

    private AuditManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['argv', 'argc', 'REQUEST_METHOD'] as $key) {
            $this->serverSnapshot[$key] ??= $_SERVER[$key] ?? null;
        }

        // Baseline: no in-flight HTTP request, no argv (harness rule —
        // nothing HTTP-shaped may be fabricated outside a real exchange).
        unset($_SERVER['argv'], $_SERVER['REQUEST_METHOD']);
        $this->app->offsetUnset('queue.job');

        $this->manager = $this->app->make(AuditManager::class);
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

        // The base audit table is the consumer-owned publishable stub, so it
        // is executed here exactly as `php artisan migrate` would after
        // publishing (anonymous class cached — re-require would re-declare).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (Schema::hasTable('capture_posts')) {
            return;
        }

        Schema::create('capture_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('score')->nullable();
            $table->timestamp('published_at')->nullable();
            // floor names, to prove they never reach the value columns.
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
            $table->timestamps();
        });
    }

    // ------------------------------------------------------------------
    // Created events: new values, empty old set
    // ------------------------------------------------------------------

    public function test_created_event_stores_new_values_and_an_empty_old_set(): void
    {
        $post = CapturePost::query()->create(['title' => 'First', 'body' => 'Hello', 'score' => 3]);

        $audit = $this->onlyAuditFor($post);

        self::assertSame('created', $audit->event);
        self::assertSame(CapturePost::class, $audit->auditable_type);
        self::assertSame((string) $post->getKey(), $audit->auditable_id);
        self::assertSame([], $audit->old_values, 'A creation has no old-value side.');
        self::assertSame('First', $audit->new_values['title']);
        self::assertSame('Hello', $audit->new_values['body']);
        self::assertSame('3', (string) $audit->new_values['score']);
        self::assertNull($audit->changed_fields, 'The changed list is an update concept.');
        self::assertNotNull($audit->created_at, 'Every entry carries a timestamp.');
    }

    public function test_package_disabled_captures_nothing(): void
    {
        config()->set('audit-trail.enabled', false);

        $post = CapturePost::query()->create(['title' => 'Quiet']);

        self::assertSame(0, Audit::query()->where('auditable_id', (string) $post->getKey())->count());
    }

    // ------------------------------------------------------------------
    // Updated events: changed fields only
    // ------------------------------------------------------------------

    public function test_updated_event_stores_only_changed_old_and_new_values_with_the_changed_list(): void
    {
        $post = CapturePost::query()->create(['title' => 'Draft', 'body' => 'Original', 'score' => 1]);

        Audit::query()->delete();

        $post->forceFill(['title' => 'Published', 'score' => 9])->save();

        $audit = $this->onlyAuditFor($post);

        self::assertSame('updated', $audit->event);
        self::assertSame('Draft', $audit->old_values['title']);
        self::assertSame('Published', $audit->new_values['title']);
        self::assertSame('1', (string) $audit->old_values['score']);
        self::assertSame('9', (string) $audit->new_values['score']);
        self::assertContains('title', $audit->changed_fields);
        self::assertContains('score', $audit->changed_fields);
        self::assertArrayNotHasKey('body', $audit->old_values, 'Unchanged fields stay out of the diff.');
        self::assertArrayNotHasKey('body', $audit->new_values);
        self::assertNotContains('body', $audit->changed_fields);
    }

    /**
     * Bounded decision: Eloquent fires `updated` after
     * `updateTimestamps()`, so `updated_at` is genuinely part of the change
     * set. Capture follows the framework rather than second-guessing it — the
     * spec says nothing about hiding timestamp columns and dropping them here
     * would store a diff that does not match what was written. A consumer who
     * wants them out of the audit diff configures `exclude_fields` (shown by
     * the second half of this test), which is the seam, not a capture
     * rule invented in here.
     */
    public function test_timestamp_columns_follow_eloquent_dirty_tracking_unless_excluded(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');

        $post = CapturePost::query()->create(['title' => 'Timed']);

        Audit::query()->delete();

        Carbon::setTestNow('2026-11-25 10:05:00');

        $post->forceFill(['title' => 'Retimed'])->save();

        $audit = $this->onlyAuditFor($post);

        self::assertContains('updated_at', $audit->changed_fields);
        self::assertNotSame($audit->old_values['updated_at'], $audit->new_values['updated_at']);
        self::assertNotContains('created_at', $audit->changed_fields, 'Only touched columns appear.');

        config()->set('audit-trail.exclude_fields', ['updated_at']);

        Audit::query()->delete();

        Carbon::setTestNow('2026-11-25 10:10:00');

        $post->forceFill(['title' => 'Retimed again'])->save();

        $excluded = $this->onlyAuditFor($post);

        self::assertEqualsCanonicalizing(['title'], $excluded->changed_fields);
        self::assertArrayNotHasKey('updated_at', $excluded->new_values);
    }

    public function test_stored_values_match_eloquent_raw_state_after_an_update(): void
    {
        $post = CapturePost::query()->create(['title' => 'A', 'body' => 'B']);

        Audit::query()->delete();

        $post->forceFill(['body' => 'C'])->save();

        $audit = $this->onlyAuditFor($post);

        // The QA here: compare stored values with Eloquent's own state.
        self::assertSame($post->getRawOriginal('body'), $audit->new_values['body']);
        self::assertSame('B', $audit->old_values['body']);
        self::assertSame($post->fresh()->body, $audit->new_values['body']);
    }

    public function test_unchanged_save_produces_no_update_entry(): void
    {
        $post = CapturePost::query()->create(['title' => 'Same']);

        Audit::query()->delete();

        $post->refresh()->save();

        self::assertSame(0, Audit::query()->where('auditable_type', CapturePost::class)->count());
    }

    public function test_full_snapshot_mode_stores_whole_sets_but_still_names_only_changed_fields(): void
    {
        config()->set('audit-trail.store_full_snapshot', true);

        $post = CapturePost::query()->create(['title' => 'Snap', 'body' => 'Untouched', 'score' => 2]);

        Audit::query()->delete();

        $post->forceFill(['title' => 'Snapped'])->save();

        $audit = $this->onlyAuditFor($post);

        self::assertSame('Snapped', $audit->new_values['title']);
        self::assertArrayHasKey('body', $audit->new_values, 'Full snapshot stores every field.');
        self::assertSame('Untouched', $audit->new_values['body']);
        self::assertArrayHasKey('created_at', $audit->old_values);
        self::assertContains('title', $audit->changed_fields);
        self::assertNotContains('body', $audit->changed_fields, 'Full snapshots widen the values, not the changed list.');
    }

    // ------------------------------------------------------------------
    // Deleted events: pre-deletion old values, no new set
    // ------------------------------------------------------------------

    public function test_deleted_event_stores_pre_deletion_old_values_and_no_new_set(): void
    {
        $post = CapturePost::query()->create(['title' => 'Doomed', 'body' => 'Text', 'score' => 5]);

        Audit::query()->delete();

        $post->delete();

        $audit = $this->onlyAuditFor($post);

        self::assertSame('deleted', $audit->event);
        self::assertSame('Doomed', $audit->old_values['title']);
        self::assertSame('Text', $audit->old_values['body']);
        self::assertSame('5', (string) $audit->old_values['score']);
        self::assertSame([], $audit->new_values, 'A deletion has no new-value side.');
        self::assertNull($audit->changed_fields);
    }

    // ------------------------------------------------------------------
    // Safe serialization of arrays, objects, casts, dates, nulls
    // ------------------------------------------------------------------

    public function test_json_array_boolean_date_and_null_values_serialize_safely(): void
    {
        $publishedAt = Carbon::parse('2026-11-25 09:30:00', 'UTC');

        $post = CapturePost::query()->create([
            'title' => 'Typed',
            'body' => null,
            'meta' => ['tags' => ['a', 'b'], 'nested' => ['count' => 2]],
            'is_active' => false,
            'published_at' => $publishedAt,
        ]);

        $audit = $this->onlyAuditFor($post);

        // JSON cast read raw from the column arrives as a document, not text.
        self::assertSame(['tags' => ['a', 'b'], 'nested' => ['count' => 2]], $audit->new_values['meta']);
        self::assertIsArray($audit->new_values['meta']);
        self::assertNull($audit->new_values['body'], 'Nulls stay distinguishable from empty strings.');
        self::assertFalse($audit->new_values['is_active'], 'Booleans round-trip as JSON booleans.');
        self::assertSame('2026-11-25 09:30:00', $audit->new_values['published_at']);

        // The row itself must remain readable JSON (cast round-trip).
        $fresh = Audit::query()->findOrFail($audit->id);

        self::assertSame($audit->new_values, $fresh->new_values);
    }

    public function test_objects_and_nested_structures_from_a_manual_call_are_reduced_to_scalars(): void
    {
        $post = CapturePost::query()->create(['title' => 'Obj']);

        Audit::query()->delete();

        $this->manager->log(
            'updated',
            $post,
            ['meta' => ['level' => 1, 'when' => Carbon::parse('2026-01-01 00:00:00', 'UTC')]],
            ['meta' => (object) ['level' => 2, 'flag' => true]],
        );

        $audit = $this->onlyAuditFor($post);

        // Member order is not part of the JSON contract (MySQL re-sorts object
        // keys on storage), so compare the members, not their order.
        self::assertSameJsonMembers(['level' => 1, 'when' => '2026-01-01 00:00:00'], $audit->old_values['meta']);
        self::assertSameJsonMembers(['level' => 2, 'flag' => true], $audit->new_values['meta']);
        self::assertEqualsCanonicalizing(['meta'], $audit->changed_fields);
    }

    public function test_a_value_that_cannot_be_represented_degrades_to_the_placeholder_instead_of_failing(): void
    {
        $post = CapturePost::query()->create(['title' => 'Resource']);

        Audit::query()->delete();

        $handle = fopen('php://memory', 'rb');

        try {
            $audit = $this->manager->log('updated', $post, [], ['title' => 'ok', 'blob' => $handle]);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        self::assertNotNull($audit, 'A non-representable value may not drop the entry.');
        self::assertSame('[filtered:***]', $audit->new_values['blob']);
    }

    // ------------------------------------------------------------------
    // Actor + request context, excluded secrets removed
    // ------------------------------------------------------------------

    public function test_entry_carries_the_resolved_actor_and_request_context_without_secrets(): void
    {
        $actor = $this->actingAsUser(['name' => 'Ada Auditor', 'email' => 'ada@example.test']);

        $this->bindHttpRequest('/posts/1', 'POST', '203.0.113.7', 'QoderTestAgent/1.0');

        $post = CapturePost::query()->create([
            'title' => 'Secure',
            'password' => 'plain-secret-never-store',
            'remember_token' => 'token-never-store',
        ]);

        $audit = $this->onlyAuditFor($post);

        self::assertSame($actor->getKey(), $audit->user_id);
        self::assertSame($actor::class, $audit->user_type);
        self::assertSame('Ada Auditor', $audit->user_name);
        self::assertSame('ada@example.test', $audit->user_email);
        self::assertSame('web', $audit->guard);
        self::assertSame('203.0.113.7', $audit->ip_address);
        self::assertSame('QoderTestAgent/1.0', $audit->user_agent);
        self::assertSame('http://localhost/posts/1', $audit->url);
        self::assertSame('POST', $audit->method);
        self::assertSame('http', $audit->source);

        // floor: neither value nor name reaches the stored diff.
        self::assertArrayNotHasKey('password', $audit->new_values);
        self::assertArrayNotHasKey('remember_token', $audit->new_values);
        self::assertStringNotContainsString('plain-secret-never-store', (string) json_encode($audit->rawJson()));
        self::assertStringNotContainsString('token-never-store', (string) json_encode($audit->rawJson()));
    }

    public function test_nested_secret_values_are_replaced_by_the_placeholder_inside_json_documents(): void
    {
        $post = CapturePost::query()->create([
            'title' => 'Nested',
            'meta' => ['public' => 'yes', 'password' => 'deep-secret'],
        ]);

        $audit = $this->onlyAuditFor($post);

        self::assertSame('yes', $audit->new_values['meta']['public']);
        self::assertSame('[filtered:***]', $audit->new_values['meta']['password']);
    }

    public function test_guest_and_console_events_record_no_identity_but_keep_a_source_label(): void
    {
        $this->asGuest();

        $post = CapturePost::query()->create(['title' => 'Guest authored']);

        $audit = $this->onlyAuditFor($post);

        self::assertNull($audit->user_id);
        self::assertNull($audit->user_type);
        self::assertNotNull($audit->source);
        self::assertContains($audit->source, ['console', 'system']);
    }

    public function test_disabled_context_toggles_are_honoured_by_the_capture_path(): void
    {
        $this->actingAsUser();
        $this->bindHttpRequest('/posts/2', 'PUT', '203.0.113.9');

        config()->set('audit-trail.user.enabled', false);
        config()->set('audit-trail.user.store_ip', false);
        config()->set('audit-trail.user.store_url', false);

        $post = CapturePost::query()->create(['title' => 'Trimmed context']);

        $audit = $this->onlyAuditFor($post);

        // toggles are capture-authoritative: a caller- or request-provided
        // value never smuggles a disabled key back in.
        self::assertNull($audit->user_id);
        self::assertNull($audit->ip_address);
        self::assertNull($audit->url);
        self::assertSame('PUT', $audit->method, 'Keys that stay enabled are still stored.');
    }

    // ------------------------------------------------------------------
    // The queue decision's failure and transaction semantics
    // ------------------------------------------------------------------

    public function test_report_mode_keeps_the_business_mutation_and_reports_exactly_once(): void
    {
        $reports = [];

        Event::listen(AuditWriteException::class, function (AuditWriteException $e) use (&$reports): void {
            $reports[] = $e;
        });

        $this->bindFailingStorage(new QueryException(
            'audit-trail-sqlite',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        $post = CapturePost::query()->create(['title' => 'Survives']);

        self::assertNotNull($post->fresh(), 'Fail-open keeps the business write committed.');
        self::assertSame(0, Audit::query()->where('auditable_type', CapturePost::class)->count());
        self::assertCount(1, $reports, 'Every failed write produces exactly one report.');
        self::assertSame('report', $reports[0]->mode);
        self::assertSame('created', $reports[0]->getContext()['event']);
    }

    public function test_a_broken_listener_cannot_fail_the_capture_and_reporting_never_throws(): void
    {
        Event::listen(AuditWriteException::class, function (): void {
            throw new RuntimeException('listener is broken');
        });

        $this->bindFailingStorage(new QueryException(
            'audit-trail-sqlite',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        $post = CapturePost::query()->create(['title' => 'Still fine']);

        self::assertNotNull($post->fresh());
    }

    public function test_duplicate_key_rejection_is_treated_as_an_idempotent_success(): void
    {
        $reports = 0;

        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        $this->bindFailingStorage(new QueryException(
            'audit-trail-sqlite',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', 23000),
        ));

        $post = CapturePost::query()->create(['title' => 'Already logged']);

        self::assertSame(0, $reports, 'A duplicate is not a failure and is not reported.');
        self::assertNotNull($post->fresh());
    }

    public function test_strict_mode_aborts_and_rolls_back_the_business_mutation(): void
    {
        config()->set('audit-trail.failure.mode', 'strict');

        $post = CapturePost::query()->create(['title' => 'Committed first']);

        Audit::query()->delete();

        $this->bindFailingStorage(new QueryException(
            'audit-trail-sqlite',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        $reports = 0;

        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        try {
            DB::transaction(function () use ($post): void {
                $post->forceFill(['title' => 'Must not survive'])->save();

                self::fail('Strict mode must abort the business mutation.');
            });
        } catch (AuditWriteException $e) {
            self::assertSame('strict', $e->mode);
            self::assertSame('updated', $e->getContext()['event']);
        }

        self::assertSame('Committed first', $post->fresh()->title, 'Strict rolls the mutation back with the audit entry.');
        self::assertSame(0, Audit::query()->count());
        self::assertSame(1, $reports, 'The strict path reports the write it refused.');
    }

    public function test_strict_mode_is_ignored_while_queueing(): void
    {
        config()->set('audit-trail.failure.mode', 'strict');
        config()->set('audit-trail.queue.enabled', true);

        // turned queue mode into a real dispatch; the fake queue plus
        // a non-sync connection keep the assertion on the anti-footgun
        // itself — strict neither throws nor reports at capture time. (The
        // strict stamp rides the job and is downgraded on the worker; the
        // sync-driver degradation has its own QueuedAuditLoggingTest case.)
        Queue::fake();
        config()->set('queue.default', 'at012-fake');
        config()->set('queue.connections.at012-fake', ['driver' => 'database', 'table' => 'jobs']);

        $reports = 0;

        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        $this->bindFailingStorage(new QueryException(
            'audit-trail-sqlite',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        $post = CapturePost::query()->create(['title' => 'Queued mode']);

        self::assertNotNull($post->fresh());
        self::assertSame(0, $reports, ' anti-footgun: strict is downgraded to report while queueing.');
    }

    public function test_sync_write_joins_the_consumer_transaction_so_a_rollback_removes_the_entry_atomically(): void
    {
        $post = CapturePost::query()->create(['title' => 'Before']);

        Audit::query()->delete();

        try {
            DB::transaction(function () use ($post): void {
                $post->forceFill(['title' => 'Inside'])->save();

                self::assertSame(1, Audit::query()->count(), 'The write joins the open transaction.');

                throw new RuntimeException('business rollback');
            });
        } catch (RuntimeException) {
            // Expected: the queue decision's row-2 rollback case.
        }

        self::assertSame(0, Audit::query()->count(), 'Rollback removes business change and audit entry together.');
        self::assertSame('Before', $post->fresh()->title);
    }

    public function test_report_mode_rollback_leaves_no_entry_and_reports_nothing_because_a_rollback_is_not_a_failure(): void
    {
        $reports = 0;

        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        try {
            DB::transaction(function (): void {
                CapturePost::query()->create(['title' => 'Doomed by rollback']);

                throw new RuntimeException('business rollback');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, Audit::query()->count());
        self::assertSame(0, $reports);
    }

    public function test_a_minimal_install_logs_the_failed_write_instead_of_losing_it_silently(): void
    {
        $path = $this->fileLogChannel('at012-default');

        $this->bindFailingStorage(new QueryException(
            'at012-default',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        $post = CapturePost::query()->create(['title' => 'Lost audit, kept row']);

        self::assertNotNull($post->fresh(), 'The business write is not punished for the audit failure.');
        self::assertStringContainsString(
            'Audit write failed for event [created]',
            (string) file_get_contents($path),
            ' safety net: no listener and no named channel still leaves one record.'
        );
        self::assertStringNotContainsString('Lost audit, kept row', (string) file_get_contents($path), 'Reports carry ids only, never field values.');
    }

    public function test_the_configured_logging_channel_receives_the_report(): void
    {
        $path = $this->fileLogChannel('at012-source');

        config()->set('audit-trail.logging.channel', 'at012-source');

        $reports = 0;

        Event::listen(AuditWriteException::class, function () use (&$reports): void {
            ++$reports;
        });

        $this->bindFailingStorage(new QueryException(
            'at012-source',
            'insert into "audit_logs" ...',
            [],
            new PDOException('SQLSTATE[HY000]: General error: database is unavailable', 40001),
        ));

        CapturePost::query()->create(['title' => 'Channelled']);

        self::assertSame(1, $reports);
        self::assertStringContainsString('Audit write failed for event [created]', (string) file_get_contents($path));
    }

    public function test_trait_and_config_registration_together_still_capture_exactly_one_entry_per_event(): void
    {
        config()->set('audit-trail.models', [CapturePost::class => ['events' => ['created']]]);

        $post = CapturePost::query()->create(['title' => 'Dedupe']);

        self::assertSame(1, Audit::query()->where('auditable_id', (string) $post->getKey())->count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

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
     * Replace the bound storage driver with one that always fails, the
     * The queue decision QA knob ("fault-injection bindings on AuditStorage").
     */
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

    /**
     * Point the logger at a throwaway single-use file so the reporting paths
     * of the queue decision are observable without touching the harness log.
     */
    private function fileLogChannel(string $name): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "audit-trail-{$name}-" . bin2hex(random_bytes(6)) . '.log';

        $this->logFiles[] = $path;

        config()->set("logging.channels.{$name}", ['driver' => 'single', 'path' => $path]);
        config()->set('logging.default', $name);

        return $path;
    }

    private function bindHttpRequest(
        string $uri,
        string $method = 'GET',
        string $ip = '127.0.0.1',
        ?string $agent = null,
    ): void {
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
 * Trait-audited fixture with every value shape plus columns.
 */
class CapturePost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'capture_posts';

    /** @var list<string> */
    protected $fillable = [
        'title',
        'body',
        'meta',
        'is_active',
        'score',
        'published_at',
        'password',
        'remember_token',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_active' => 'boolean',
            'score' => 'integer',
            'published_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
