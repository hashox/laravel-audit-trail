<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Exceptions;

use Throwable;

/**
 * Raised when an audit write fails and `audit-trail.failure.mode` is
 * `strict` — the fail-closed opt-in of the queue decision ("no mutation without its
 * audit record"). Because the synchronous write joins the consumer's open
 * transaction, throwing this exception rolls the business mutation back
 * together with the audit entry; outside a transaction the request aborts
 * but the already-committed business write cannot be un-done (documented
 * limitation).
 *
 * The same object is the reportable failure event of the queue decision: in the
 * default `report` mode it is created, reported (event dispatch +
 * `logging.channel`) and swallowed at the manager boundary instead of
 * thrown. That keeps "exactly one report per failed write" observable
 * through the standard Laravel event and logging plumbing without shipping a
 * second public class in this feature (owner decision).
 *
 * Secret-free by construction: neither the message nor
 * {@see self::getContext()} ever contains field values — only the event
 * name, subject class, mode/attempt labels and ids. The previous exception
 * is retained for programmers, but packages must log/report through this
 * context, not through the raw trace (a `QueryException` binds include the
 * values it attempted to write).
 *
 * Public API per (`src/Exceptions/*`); adding constructors or
 * fields is additive, removal is major-only (the public-API decision).
 */
final class AuditWriteException extends \RuntimeException
{
    public const ATTEMPT_SYNC = 'sync';

    public const ATTEMPT_QUEUED_TERMINAL = 'queued_terminal';

    /**
     * @param array<string, mixed> $payload sanitized column => value
     * @param  string  $mode  failure.mode in effect when the write was attempted
     */
    public function __construct(
        string $message,
        Throwable $previous,
        public readonly string $attempt = self::ATTEMPT_SYNC,
        public readonly string $mode = 'report',
        public readonly array $payload = [],
        public readonly ?string $entryUuid = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Safe-to-log summary of the failed write ("payload-derived ids
     * only, never raw secrets"). Consumed by `reportable()` handlers and by
     * the package's `logging.channel` record.
     *
     * @return array<string, string|null>
     */
    public function getContext(): array
    {
        $previous = $this->getPrevious();

        return [
            'attempt' => $this->attempt,
            'mode' => $this->mode,
            'event' => isset($this->payload['event']) ? (string) $this->payload['event'] : null,
            'auditable_type' => isset($this->payload['auditable_type']) ? (string) $this->payload['auditable_type'] : null,
            'auditable_id' => isset($this->payload['auditable_id']) ? (string) $this->payload['auditable_id'] : null,
            'entry_uuid' => $this->entryUuid,
            'reason' => $previous === null ? null : $previous::class,
        ];
    }
}
