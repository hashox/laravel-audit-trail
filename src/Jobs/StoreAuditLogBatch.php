<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Jobs;

use Hashox\AuditTrail\Actions\BuildAuditLogBatch;
use Hashox\AuditTrail\Actions\PersistAuditEvent;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Queued BATCH audit write ("batch logging",
 * "queue improvements"; the queue decision worker contract applied to
 * every item).
 *
 * The job carries an immutable LIST of the same sanitized column =>
 * value snapshots {@see StoreAuditLog} carries singly: each item's actor,
 * request context, event timestamp (`created_at`) and `entry_uuid`
 * idempotency key were frozen in the originating process at capture
 * and this class never re-resolves, re-stamps or re-sanitizes any
 * item (the queue decision).
 *
 * Worker behavior:
 * - **structural gate first.** The whole batch is validated through
 * {@see BuildAuditLogBatch} BEFORE any write: an oversized (above
 * `queue.batch.size`, hard-capped at {@see AuditConfig::MAX_BATCH_SIZE})
 * or malformed batch fails whole — nothing lands partially, and every
 * item gets its own terminal report.
 * - **atomic fast path.** A valid batch goes through the storage seam's
 * `writeMany` (the batch seam reserved): one transaction,
 * insert-or-ignore per `entry_uuid` item, so a redelivered batch is an
 * idempotent success without second rows (the queue decision).
 * - **isolated item fallback.** If the atomic attempt fails, items
 * are retried individually so ONE bad item cannot hold the whole batch
 * hostage: duplicates are successes, per-item transient/permanent
 * failures are classified exactly like {@see StoreAuditLog::handle()}
 * and an all-transient outcome releases the job with the
 * configured backoff — never reporting mid-retry. Items already
 * resolved (stored or duplicate) are tracked, so a later terminal
 * failure reports ONLY the genuinely lost items — exactly one report per
 * lost entry, never per retry attempt.
 * - `failed` emits the terminal reports through
 * {@see PersistAuditEvent::report()}, the same seam the sync and single
 * queued paths use, so reporting never drifts; reports carry ids and
 * labels only, never payload values.
 *
 * Retry/timeout knobs are read at capture time from the frozen
 * {@see AuditConfig} snapshot, like every other queued-write contract.
 *
 * @internal Public surface is the `queue.batch.*` config behavior of
 * `AuditManager::log`, not this class (the public-API decision:
 * jobs carry array snapshots, never models; `@internal`).
 */
final class StoreAuditLogBatch implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * Retry-budget knobs; `$afterCommit` is set in the constructor because
     * Illuminate\Bus\Queueable already declares an untyped `$afterCommit`
     * property (a typed re-declaration is a fatal composition conflict —
     * the StoreAuditLog/ lesson).
     */
    public ?int $tries;

    public ?int $timeout;

    /**
     * Per-attempt backoff seconds (list form of the queue decision); union type
     * because Illuminate reads `$job->backoff` when building the payload.
     */
    public int|array|null $backoff = null;

    /**
     * Kept for explicit visibility-timeout intent; when null the connection
     * default applies (the queue decision).
     */
    public ?int $retryAfter;

    /**
     * Hard batch ceiling serialized at capture time, so the worker gate is
     * the dispatch-time contract even if `queue.batch.size` changes while
     * the job is in flight.
     */
    public readonly int $maxSize;

    /**
     * Item indexes whose fate is already resolved (stored or duplicate) —
     * the bookkeeping that keeps `failed()` to exactly one report per LOST
     * item (the queue decision).
     *
     * @var array<int, true>
     */
    private array $storedIndexes = [];

    /**
     * @param list<array<string, mixed>> $items sanitized snapshots, each carrying entry_uuid + created_at (immutable)
     * @param string $mode failure.mode in effect at capture; provenance only — queued delivery can never fail the already-answered request, so terminal reports are always `report` (anti-footgun)
     */
    public function __construct(
        public readonly array $items,
        public readonly string $mode = 'report',
        ?int $tries = null,
        ?array $backoff = null,
        ?int $retryAfter = null,
        ?int $timeout = null,
        ?int $maxSize = null,
    ) {
        // The queue decision's row 3: a rolled-back business transaction never
        // enqueues audit rows for changes that never existed.
        $this->afterCommit = true;
        $this->tries = $tries;
        $this->backoff = $backoff;
        $this->retryAfter = $retryAfter;
        $this->timeout = $timeout;
        $this->maxSize = min(
            AuditConfig::MAX_BATCH_SIZE,
            max(1, $maxSize ?? (int) AuditConfig::SPEC_DEFAULTS['queue.batch.size']),
        );
    }

    /**
     * Persist the captured batch. Idempotent under any number of deliveries:
     * every item's unique `entry_uuid` is the arbiter, individually.
     */
    public function handle(AuditStorage $storage, PersistAuditEvent $persister, BuildAuditLogBatch $builder): void
    {
        try {
            // Gate: oversized/malformed batches are rejected BEFORE any
            // write, so they can never partially corrupt stored audit data.
            $batch = $builder->build($this->items, $this->maxSize);
        } catch (InvalidArgumentException $malformed) {
            $this->fail($malformed);

            return;
        }

        $audits = [];

        foreach ($batch as $index => $item) {
            $audits[$index] = Audit::newFromEvent($item);
        }

        try {
            // Atomic fast path on the writeMany seam: all-or-nothing,
            // so a failure here provably stored nothing and the isolated
            // fallback below starts from a clean slate.
            $storage->writeMany($audits);

            foreach (array_keys($batch) as $index) {
                $this->storedIndexes[$index] = true;
            }

            return;
        } catch (Throwable $failure) {
            if ($this->isTransient($failure)) {
                // Retry attempts never report; only the terminal
                // outcome does. Release consumes the tries budget.
                $this->release($this->backoffSeconds());

                return;
            }

            // Permanent (or duplicate-shaped) failure of the whole-batch
            // attempt: fall through to per-item isolation.
        }

        $this->writeIndividually($storage, $persister, $batch);
    }

    /**
     * Terminal failure: exactly one report per LOST item, through
     * the same reporting seam the sync and single-queued paths use. Items
     * already stored or deduplicated by an earlier attempt are skipped, so
     * a mixed-outcome batch never over-reports. Safe by construction —
     * AuditWriteException's message/context carry ids and labels only,
     * never payload values.
     */
    public function failed(?Throwable $exception): void
    {
        $previous = $exception ?? new RuntimeException('Audit batch queue job failed for an unknown reason.');

        foreach (array_values($this->items) as $index => $item) {
            if (isset($this->storedIndexes[$index])) {
                // Already stored or deduplicated — never reported twice.
                continue;
            }

            // A non-array item is reported with an empty payload (its shape
            // IS the failure; nothing value-shaped may reach a report).
            $payload = is_array($item) ? $item : [];

            app(PersistAuditEvent::class)->report(new AuditWriteException(
                sprintf(
                    'Queued audit batch write failed permanently for event [%s] on [%s].',
                    (string) ($payload['event'] ?? 'unknown'),
                    (string) ($payload['auditable_type'] ?? 'unknown'),
                ),
                $previous,
                attempt: AuditWriteException::ATTEMPT_QUEUED_TERMINAL,
                mode: 'report',
                payload: $payload,
                entryUuid: is_string($payload['entry_uuid'] ?? null) ? $payload['entry_uuid'] : null,
            ));
        }
    }

    /**
     * Isolated per-item write fallback: one item's failure never
     * takes another item's row down with it. Duplicates are successes
     * an all-transient failure set releases the whole job (already-
     * written items dedupe on redelivery via entry_uuid); any permanent
     * item failure fails the job so the unresolved items get their single
     * terminal report.
     *
     * @param  list<array<string, mixed>>  $batch  validated items (list keys = original indexes)
     */
    private function writeIndividually(AuditStorage $storage, PersistAuditEvent $persister, array $batch): void
    {
        $failures = [];

        foreach ($batch as $index => $item) {
            if (isset($this->storedIndexes[$index])) {
                continue;
            }

            $audit = Audit::newFromEvent($item);

            try {
                $storage->write($audit);
                $this->storedIndexes[$index] = true;
            } catch (Throwable $failure) {
                if ($persister->isDuplicate($failure)) {
                    // Already recorded by a prior delivery — success.
                    $this->storedIndexes[$index] = true;

                    continue;
                }

                $failures[] = $failure;
            }
        }

        if ($failures === []) {
            return;
        }

        $transient = array_filter($failures, fn (Throwable $failure): bool => $this->isTransient($failure));

        if (count($transient) === count($failures)) {
            $this->release($this->backoffSeconds());

            return;
        }

        $this->fail($failures[0]);
    }

    /**
     * transient classification — the exact rule set of
     * {@see StoreAuditLog::isTransient()}, shared so single and batch items
     * retry identically.
     */
    private function isTransient(Throwable $failure): bool
    {
        if (! $failure instanceof QueryException) {
            return false;
        }

        $errorInfo = $failure->errorInfo;
        $sqlState = strtoupper((string) ($errorInfo[0] ?? $failure->getCode()));
        $driverCode = (int) ($errorInfo[1] ?? 0);

        return in_array($sqlState, ['40001', '40P01', '40613', '08S01', 'HY000'], true)
            || in_array($driverCode, [1205, 1213, 2002, 2003, 2006], true);
    }

    /**
     * Per-attempt backoff from the capture-time `queue.backoff` list; the
     * last entry repeats for attempts beyond the list.
     */
    private function backoffSeconds(): int
    {
        $backoff = $this->backoff;

        if ($backoff === null) {
            $defaults = AuditConfig::SPEC_DEFAULTS['queue.backoff'];

            $backoff = is_array($defaults) ? $defaults : [(int) $defaults];
        }

        $attempt = max(1, $this->attempts());

        return (int) ($backoff[min($attempt, count($backoff)) - 1] ?? end($backoff));
    }
}
