<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Jobs;

use Hashox\AuditTrail\Actions\PersistAuditEvent;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * Queued audit write (the queue decision — the
 * `RecordAuditJob` of the public-API decision, shipped under the owner-confirmed
 * class name).
 *
 * The job carries ONE immutable input: the sanitized column => value
 * payload array the manager built **at capture time** — actor, request
 * context, event timestamp and the `entry_uuid` idempotency key were all
 * resolved in the originating process, and this class never re-resolves,
 * re-stamps or re-sanitizes anything (the queue decision: the worker MUST NOT
 * overwrite event time; the payload contains no Request/model objects and,
 * by construction upstream, no secrets).
 *
 * Worker behavior, per the queue decision:
 * - the write goes straight through the bound {@see AuditStorage} driver —
 * `DatabaseStorage`'s insert-or-ignore keyed on `entry_uuid` makes every
 * redelivery an idempotent success without a second row, so a
 * successful attempt never reports at all;
 * - failures are classified HERE, not inside the sync persister's
 * swallow-and-report `run()` (which would report every retry attempt and
 * never release): **transient** failures (connection loss,
 * deadlock/lock-wait) are released with the configured backoff, consuming
 * the `tries` budget, and NEVER reported mid-retry (one terminal report
 * only);
 * - **permanent** failures and exhausted budgets call `fail()`, after which
 * the worker invokes {@see self::failed}, the ONE terminal report
 * (`attempt = queued_terminal`) — emitted through
 * {@see PersistAuditEvent::report()} so both write paths report identically
 * and never drift; the business mutation already committed and is never
 * touched from here;
 * - an older payload stamped `strict` is downgraded to `report`
 * (anti-footgun — a later worker failure cannot fail the answered
 * request).
 *
 * Retry/timeout knobs are read at capture time from the frozen
 * {@see AuditConfig} snapshot, so a config change between dispatch and
 * delivery cannot alter an in-flight job's contract.
 *
 * @internal Public surface is the dispatch behavior of `AuditManager::log()`
 * under `queue.enabled`, not this class (the public-API decision:
 * jobs carry array snapshots, never models; `@internal`).
 */
final class StoreAuditLog implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * Retry-budget knobs; `$afterCommit` is set in the constructor because
     * Illuminate\Bus\Queueable already declares an untyped `$afterCommit`
     * property (a typed re-declaration is a fatal composition conflict).
     */
    public ?int $tries;

    public ?int $timeout;

    /**
     * Per-attempt backoff seconds (list form of the queue decision); declared
     * with the union type because Illuminate reads `$job->backoff` when
     * building the payload.
     */
    public int|array|null $backoff = null;

    /**
     * Kept for explicit visibility-timeout intent; when null the connection
     * default applies (the queue decision).
     */
    public ?int $retryAfter;

    /**
     * @param array<string, mixed> $data sanitized column => value snapshot (immutable)
     * @param string $entryUuid capture-generated idempotency key (the queue decision)
     * @param string $mode failure.mode in effect at capture; retained for provenance only — queued delivery can never fail the already-answered request, so the terminal report is always emitted in `report` mode (anti-footgun)
     */
    public function __construct(
        public readonly array $data,
        public readonly string $entryUuid,
        public readonly string $mode = 'report',
        ?int $tries = null,
        ?array $backoff = null,
        ?int $retryAfter = null,
        ?int $timeout = null,
    ) {
        // The queue decision's row 3: dispatch defers to after the active database
        // transaction commits, so a rolled-back business transaction never
        // enqueues an audit row for a change that never existed.
        $this->afterCommit = true;
        $this->tries = $tries;
        $this->backoff = $backoff;
        $this->retryAfter = $retryAfter;
        $this->timeout = $timeout;
    }

    /**
     * Persist the captured entry. Idempotent under any number of deliveries:
     * the unique index on `entry_uuid` is the arbiter.
     *
     * Deliberately NOT routed through {@see PersistAuditEvent::run()}: in
     * `report` mode run() swallows and reports every failure, which on a
     * retried job would mean one report per attempt (forbids per-retry
     * spam) and no release at all. The job owns attempt classification;
     * reporting stays a single seam via report/isDuplicate.
     */
    public function handle(AuditStorage $storage, PersistAuditEvent $persister): void
    {
        try {
            $storage->write(Audit::newFromEvent($this->data));
        } catch (Throwable $failure) {
            if ($persister->isDuplicate($failure)) {
                // Already recorded by a prior delivery — success.
                return;
            }

            if ($this->isTransient($failure)) {
                // Retry attempts never report; only the terminal
                // outcome does. Release consumes the tries budget.
                $this->release($this->backoffSeconds());

                return;
            }

            // Worker contract: fail() marks the job failed and the worker
            // then invokes failed() — the one terminal report.
            $this->fail($failure);
        }
    }

    /**
     * Terminal failure: exactly one report per lost entry, through
     * the same reporting seam as sync failures. Safe by construction —
     * AuditWriteException's message/context carry ids and labels only, never
     * payload values.
     */
    public function failed(?Throwable $exception): void
    {
        $previous = $exception ?? new RuntimeException('Audit queue job failed for an unknown reason.');

        app(PersistAuditEvent::class)->report(new AuditWriteException(
            sprintf(
                'Queued audit write failed permanently for event [%s] on [%s].',
                (string) ($this->data['event'] ?? 'unknown'),
                (string) ($this->data['auditable_type'] ?? 'unknown'),
            ),
            $previous,
            attempt: AuditWriteException::ATTEMPT_QUEUED_TERMINAL,
            mode: 'report',
            payload: $this->data,
            entryUuid: $this->entryUuid,
        ));
    }

    /**
     * transient classification: connection loss, deadlock/lock-wait.
     * Everything else (missing table, constraint rejections that survived
     * insert-or-ignore, structural payload problems) is permanent — retrying
     * it could only duplicate work, never succeed. HY000 is deliberately
     * read as transient: it also covers generic "database unavailable"
     * writes, and a misclassified permanent failure costs only the bounded
     * tries budget before its single terminal report — never a silent loss.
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
