<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Support\AuditConfig;
use InvalidArgumentException;

/**
 * Batch assembly and validation seam ("batch logging",
 * "queue improvements").
 *
 * One job: turn the manager's buffered capture-time snapshots into the exact
 * item list a {@see \Hashox\AuditTrail\Jobs\StoreAuditLogBatch} may carry, and
 * refuse anything that could corrupt stored audit data:
 *
 * - the batch must be a non-empty list of arrays;
 * - the item count is bounded by the configured `queue.batch.size`, itself
 * clamped to {@see AuditConfig::MAX_BATCH_SIZE} — capture and worker read
 * the SAME ceiling, so a config raise between dispatch and delivery can
 * never legitimize an oversized in-flight batch;
 * - every item must be a well-formed snapshot: a non-empty `entry_uuid`
 * (the queue decision idempotency identity, without which a retry
 * could duplicate rows), the required columns (`event`,
 * `auditable_type`, `auditable_id`, `created_at` — the item's OWN frozen
 * event time) and array-shaped value columns, so a malformed batch
 * fails whole on the capture side (InvalidArgumentException, reported per
 * item by the dispatcher) and on the worker side (terminal `fail()`
 * BEFORE any write) instead of partially landing.
 *
 * Items are never re-stamped, re-sanitized or reordered here — they ride the
 * buffer exactly as {@see \Hashox\AuditTrail\Managers\AuditManagerImpl} froze
 * them at capture (the queue decision, the StoreAuditLog no-re-resolution rule
 * applied per item).
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is the `queue.batch.*` config behavior, not this class.
 */
final class BuildAuditLogBatch
{
    /**
     * Validate one dispatch-sized batch and return it as a normalized list.
     *
     * @param  list<array<string, mixed>>  $items  capture-time snapshots, each already carrying entry_uuid + created_at
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException when the batch is empty, oversized or holds a malformed item
     */
    public function build(array $items, int $maxSize): array
    {
        $maxSize = min(AuditConfig::MAX_BATCH_SIZE, max(1, $maxSize));

        if ($items === []) {
            throw new InvalidArgumentException('An audit batch must hold at least one item.');
        }

        if (count($items) > $maxSize) {
            throw new InvalidArgumentException(sprintf(
                'Audit batch holds %d items, above the configured maximum of %d (queue.batch.size, hard cap %d).',
                count($items),
                $maxSize,
                AuditConfig::MAX_BATCH_SIZE,
            ));
        }

        $batch = [];

        foreach (array_values($items) as $index => $item) {
            $batch[] = $this->validateItem($item, $index);
        }

        return $batch;
    }

    /**
     * Split an arbitrarily sized buffer into dispatch-sized batches, each
     * individually valid. Order is preserved (the known risk "batch
     * ordering differs from business-event order" is bounded, not hidden:
     * within a batch items stay in capture order, and stored `created_at`
     * remains the frozen event time so display order is never affected —
     * docs/operations/queue-logging.md).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<list<array<string, mixed>>>
     */
    public function chunk(array $items, int $maxSize): array
    {
        $maxSize = min(AuditConfig::MAX_BATCH_SIZE, max(1, $maxSize));

        $chunks = [];

        foreach (array_chunk($items, $maxSize) as $chunk) {
            $chunks[] = $this->build($chunk, $maxSize);
        }

        return $chunks;
    }

    /**
     * Structural validation of ONE snapshot item. Deliberately shape-only:
     * value sanitization already happened at capture, and this
     * method never inspects or echoes item values — the exception messages
     * carry indexes and column names only (safeguard: no payload values).
     *
     * @param  mixed  $item
     * @return array<string, mixed>
     */
    private function validateItem(mixed $item, int $index): array
    {
        if (! is_array($item)) {
            throw new InvalidArgumentException(sprintf('Audit batch item #%d is not an array snapshot.', $index));
        }

        foreach (['entry_uuid', 'event', 'auditable_type', 'auditable_id', 'created_at'] as $column) {
            if (! isset($item[$column]) || (is_string($item[$column]) && trim($item[$column]) === '')) {
                throw new InvalidArgumentException(sprintf(
                    'Audit batch item #%d is malformed: required column [%s] is missing or empty.',
                    $index,
                    $column,
                ));
            }
        }

        foreach (['old_values', 'new_values', 'changed_fields', 'metadata'] as $column) {
            if (isset($item[$column]) && ! is_array($item[$column])) {
                throw new InvalidArgumentException(sprintf(
                    'Audit batch item #%d is malformed: column [%s] must be an array snapshot, not a pre-encoded value.',
                    $index,
                    $column,
                ));
            }
        }

        return $item;
    }
}
