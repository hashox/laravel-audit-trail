<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Storage;

use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Services\AuditIntegrityService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only v1.0 storage driver (binds
 * {@see AuditStorage} to this class).
 *
 * Rows are inserted via the query builder with the model's already-cast
 * attributes (`getAttributes()`), so JSON columns round-trip through
 * Laravel's grammar on every supported driver and no Eloquent events or
 * mass-assignment paths are involved. Reads never go through this class —
 * querying belongs to the later dashboard.
 *
 * Idempotency (the queue decision): a payload carrying `entry_uuid` (the
 * queued path's capture-generated idempotency key) is written with
 * insert-or-ignore semantics keyed on the unique index — a redelivered job
 * whose row already exists is ignored and the job succeeds without a second
 * record. Sync payloads (`entry_uuid` absent/NULL) keep the plain
 * insertGetId path, so the v1.0 synchronous behavior is byte-for-byte
 * unchanged (NULLs never collide).
 *
 * Anonymization placeholders are fixed, secret-free literals (a deliberate
 * safeguard: nothing sensitive is ever written here — sanitization happens
 * upstream in the manager).
 *
 * Integrity hook (the integrity decision): while `integrity.enabled`,
 * writeMany() computes the chained HMAC digest for every row INSIDE its
 * existing transaction, under a chain-head locking read so concurrent audit
 * inserts serialize on the head — a duplicate-ignored delivery inserts
 * nothing and does NOT advance the chain. The resolved head is persisted
 * with each row as its `prev_hash` link (when the additive column exists —
 * consumer-owned per the integrity decision); `integrity.chain` false stores
 * standalone digests with a NULL link. While the switch is off (default)
 * no extra query is issued, no lock is taken and the write path stays
 * byte-for-byte. seams additionally cover the
 * archive table when it exists (the integrity decision): erasure that missed archived
 * copies would be a compliance trap.
 *
 * @internal Concrete driver, replaceable per the public-API decision; consumers depend
 * on {@see AuditStorage}. Batch/queue optimizations may
 * replace the internals without touching the contract.
 */
final class DatabaseStorage implements AuditStorage
{
    /**
     * Column value written over cached identity fields by anonymizeByUser().
     */
    public const ANONYMIZED_PLACEHOLDER = '[anonymized]';

    public function write(Audit $audit): void
    {
        $this->writeMany([$audit]);
    }

    public function writeMany(iterable $audits): void
    {
        // One transaction per batch keeps the seam batch-friendly
        // while insertGetId stays uniform across all four supported
        // drivers (multi-row insertGetId is not portable).
        DB::connection()->transaction(function (ConnectionInterface $connection) use ($audits): void {
            // (the integrity decision): the chain head is resolved once per batch
            // under a locking read; a disabled install skips both entirely.
            $integrity = app(AuditIntegrityService::class);
            $enabled = $integrity->enabled();
            $chained = $enabled && $integrity->chaining();
            $hasPrevHashColumn = $enabled && $integrity->prevHashColumnExists();
            $prevChecksum = $chained
                ? $integrity->lockChainHead($connection, $this->newQuery()->getModel()->getTable())
                : null;

            foreach ($audits as $audit) {
                $attributes = $audit->getAttributes();

                // Created_at is required; hydrate when the caller
                // (queue payload, test fixture) left it out.
                $attributes['created_at'] ??= $audit->freshTimestamp()->toDateTimeString();

                if ($enabled) {
                    // The integrity decision: the digest covers exactly the stored
                    // representation about to be inserted; setting it on the
                    // model keeps the sync return contract observable.
                    $attributes['checksum'] = $integrity->computeChecksum($attributes, $prevChecksum);
                    $audit->setAttribute('checksum', $attributes['checksum']);

                    if ($hasPrevHashColumn) {
                        // The integrity decision: persist the recorded chain link (NULL
                        // in unchained mode / at genesis). Without the
                        // additive column the link stays implicit
                        // fallback) rather than failing every insert.
                        $attributes['prev_hash'] = $prevChecksum;
                        $audit->setAttribute('prev_hash', $prevChecksum);
                    }
                }

                $entryUuid = $attributes['entry_uuid'] ?? null;

                if ($entryUuid === null || $entryUuid === '') {
                    $audit->setAttribute('id', $connection
                        ->table($audit->getTable())
                        ->insertGetId($attributes));

                    if ($chained) {
                        $prevChecksum = $attributes['checksum'];
                    }

                    continue;
                }

                // The queue decision: the unique index is the dedupe arbiter — no
                // read-before-write race, no second table. insertOrIgnore is
                // portable across all four supported drivers.
                $query = $connection->table($audit->getTable())->where('entry_uuid', (string) $entryUuid);

                if ($query->insertOrIgnore($attributes) > 0) {
                    $audit->setAttribute('id', $query->value('id'));

                    // The integrity decision: only an actually-inserted row advances the
                    // chain — a duplicate delivery keeps the existing head.
                    if ($chained) {
                        $prevChecksum = $attributes['checksum'];
                    }
                } else {
                    // Duplicate delivery: adopt the existing row's id so the
                    // caller can still observe the persisted entry.
                    $existing = $query->value('id');

                    if ($existing !== null) {
                        $audit->setAttribute('id', (int) $existing);
                    }
                }
            }
        });
    }

    public function deleteByUser(int|string $userId, ?string $userType = null): int
    {
        $deleted = $this->newQuery()
            ->where('user_id', $userId)
            ->when($userType !== null, fn ($query) => $query->where('user_type', $userType))
            ->delete();

        // The integrity decision: erasure covers archived copies too —
        // guarded by table existence so installs without the runtime
        // migration keep the exact pre-v2.0 behavior.
        $integrity = app(AuditIntegrityService::class);

        if ($integrity->archiveExists()) {
            $deleted += $integrity->archiveQuery()
                ->where('user_id', $userId)
                ->when($userType !== null, fn ($query) => $query->where('user_type', $userType))
                ->delete();
        }

        return $deleted;
    }

    public function anonymizeByUser(int|string $userId, ?string $userType = null): int
    {
        // "keep logs but remove user identity": null the actor
        // reference, mask the cached display fields; event data survives.
        $anonymized = [
            'user_id' => null,
            'user_type' => null,
            'user_name' => self::ANONYMIZED_PLACEHOLDER,
            'user_email' => self::ANONYMIZED_PLACEHOLDER,
        ];

        $updated = $this->newQuery()
            ->where('user_id', $userId)
            ->when($userType !== null, fn ($query) => $query->where('user_type', $userType))
            ->update($anonymized);

        // The integrity decision: archived copies are anonymized with the same
        // payload; like source rows, their stored digests legitimately stop
        // verifying afterwards until an administrative rechain.
        $integrity = app(AuditIntegrityService::class);

        if ($integrity->archiveExists()) {
            $updated += $integrity->archiveQuery()
                ->where('user_id', $userId)
                ->when($userType !== null, fn ($query) => $query->where('user_type', $userType))
                ->update($anonymized);
        }

        return $updated;
    }

    /**
     * Query bound to the configured audit table (the public-API decision: the table name
     * is always resolved from `audit-trail.table_name`, never hardcoded).
     */
    protected function newQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Audit::query();
    }
}
