<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The synchronous persistence seam of the capture path; this class implements
 * the queue decision's failure table.
 *
 * One job: hand an already-sanitized, hydrated-but-unsaved {@see Audit} to
 * the bound {@see AuditStorage} driver and translate whatever happens into
 * the signed failure semantics.
 *
 * - `failure.mode = 'report'` (default, fail-open): the exception is caught,
 * classified, reported exactly once and swallowed; the caller's
 * business mutation stays committed. No inline retry — backing off against
 * a dead connection is the queued path's mechanism (the queue decision).
 * - `failure.mode = 'strict'` (fail-closed): the caught exception is rethrown
 * as {@see AuditWriteException}; because the write joins the consumer's
 * open transaction, that rolls the mutation back atomically.
 * - Reporting itself MUST NEVER throw: a broken listener or channel can
 * not be allowed to fail a write that succeeded, or mask the original
 * failure of one that did not.
 * - A duplicate-key rejection is not a failure at all (idempotent re-delivery
 * is expected): it is swallowed silently in every mode. Queued payloads carry
 * the `entry_uuid` idempotency key and
 * {@see \Hashox\AuditTrail\Storage\DatabaseStorage} resolves duplicates via
 * insert-or-ignore; sync rows keep NULL there.
 *
 * @internal Implementation detail (src/Actions/*); the public
 * semantics are the queue decision failure modes plus AuditManager::log's
 * return contract.
 */
final class PersistAuditEvent
{
    public function __construct(
        private readonly AuditStorage $storage,
    ) {}

    /**
     * Persist one entry. Returns normally on success or in `report` mode
     * after reporting; throws {@see AuditWriteException} only in `strict`
     * mode (and never when queueing is enabled — strict is ignored there).
     */
    public function run(Audit $audit, AuditConfig $config): void
    {
        try {
            $this->storage->write($audit);

            return;
        } catch (Throwable $failure) {
            if ($this->isDuplicate($failure)) {
                return;
            }

            $exception = new AuditWriteException(
                sprintf(
                    'Audit write failed for event [%s] on [%s].',
                    (string) ($audit->event ?? 'unknown'),
                    (string) ($audit->auditable_type ?? 'unknown'),
                ),
                $failure,
                mode: $config->failureMode,
                payload: $audit->getAttributes(),
            );

            // Every failed write produces exactly one report, in both
            // modes (strict still reports before it fails the mutation).
            $this->report($exception);

            if ($config->failureMode === 'strict' && ! $config->queueEnabled) {
                throw $exception;
            }
        }
    }

    /**
     * Emit the one reportable failure event: the exception object is
     * dispatched as a Laravel event (consumer listeners and `reportable()`
     * handlers subscribe to {@see AuditWriteException}), a configured
     * `logging.channel` always receives the record, and a minimal install
     * with neither listener nor dedicated channel still gets one error log
     * line — the "silent audit loss" safety net. Every variant writes only
     * the exception's own safe summary: never the previous exception's trace
     * or SQL binds, which do carry the values being written.
     *
     * Public within the package: this is the SINGLE reporting
     * seam — Jobs\StoreAuditLog routes its terminal queued failure report
     * through here so both write paths report identically and never drift.
     */
    public function report(AuditWriteException $exception): void
    {
        $hasListener = $this->hasListener();

        // Object events dispatch under their class name, so consumers listen
        // with `Event::listen(AuditWriteException::class, $listener)`.
        $this->silently(function () use ($exception): void {
            app('events')->dispatch($exception);
        });

        $channel = config('audit-trail.logging.channel');
        $channel = is_string($channel) && $channel !== '' ? $channel : null;

        if ($channel !== null) {
            $this->silently(function () use ($channel, $exception): void {
                Log::channel($channel)->error($exception->getMessage(), $exception->getContext());
            });

            return;
        }

        // Safety net: only when nobody listened and no channel was named.
        if (! $hasListener) {
            $this->silently(function () use ($exception): void {
                Log::channel()->error($exception->getMessage(), $exception->getContext());
            });
        }
    }

    /**
     * Whether the event dispatcher actually has a listener for the failure
     * event, which is the condition the console safety-net relies on.
     * Dispatching an object
     * event registers it under `::class`, so that is the name queried here.
     */
    private function hasListener(): bool
    {
        $events = app('events');

        if (! method_exists($events, 'hasListeners')) {
            return true;
        }

        return (bool) $events->hasListeners(AuditWriteException::class);
    }

    /**
     * Run a reporting side effect, discarding any error it raises (:
     * "reporting itself MUST NEVER throw"). A bool-returning callback
     * reports whether its own work reached a consumer.
     */
    private function silently(callable $report): bool
    {
        try {
            return (bool) $report();
        } catch (Throwable) {
            // Swallowed by design; the write outcome is already decided.
            return false;
        }
    }

    /**
     * A unique-constraint rejection on the idempotency key is a
     * successful, already-recorded write — not a failure, not a report.
     *
     * Public within the package: the SINGLE duplicate-classification
     * seam — Jobs\StoreAuditLog consults it per attempt so redelivery stays an
     * idempotent success there too and both paths share one rule set.
     */
    public function isDuplicate(Throwable $failure): bool
    {
        $errorInfo = $failure instanceof QueryException ? $failure->errorInfo : null;
        $sqlState = $errorInfo[0] ?? ($failure instanceof QueryException ? $failure->getCode() : null);
        $driverCode = $errorInfo[1] ?? null;

        if ((int) $sqlState === 23000 || (int) $sqlState === 23505) {
            return true;
        }

        if ((int) $driverCode === 1062) {
            return true;
        }

        $message = strtolower($failure->getMessage());

        return str_contains($message, 'unique constraint failed')
            || str_contains($message, 'duplicate entry')
            || str_contains($message, 'duplicate key value');
    }
}
