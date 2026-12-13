<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Services;

use DateTimeInterface;
use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Optional integrity hash chain + archive-table seam built on the frozen
 * `checksum` column, with all behavior fixed by the integrity decision.
 *
 * TAMPER EVIDENCE, NOT LEGAL CERTIFICATION (the integrity decision): the chained
 * HMAC digests stored in the frozen `checksum` column raise the cost of
 * undetectable row modification for anyone without the key; they are not
 * signatures and not admissible proof on their own.
 *
 * One class owns every integrity/archive rule so the write-path hook
 * (Storage\DatabaseStorage), the two console commands and host code can never
 * drift apart:
 * - canonicalization (the integrity decision): the digest input is serialized
 * under the frozen version in {@see self::CANON_VERSION}, so it stays driver-stable
 * and identical from write-time attributes and from rows read back on any
 * supported driver; the recorded chain link travels in the additive
 * `prev_hash` column, never inside the canonical column map;
 * - HMAC-SHA256 with the key rules — fixed algorithm, no config surface;
 * - chain order = ascending `id`, one global chain, chain-head locking
 * read for the concurrent write path;
 * - verification classification: verified / unhashed (legacy, explicit —
 * never a failure) / checksum_mismatch (modified row) / chain_link_mismatch
 * (broken link — content intact, recorded predecessor not the row the walk
 * actually sees);
 * - rechain(): the single sanctioned repair after legacy backfill, privacy
 * operations, pruning or deliberate key rotation — an administrative act
 * that also launders real tampering, so it is a service method, never a
 * console command (a bounded decision under the integrity work);
 * - archive table access: derived `{table_name}_archive` name and the
 * Audit-shaped query builders the archive command and the seams use.
 *
 * The key is secret material: it is never logged, echoed, included in a
 * report or thrown in an exception message (deliberate safeguard; the integrity decision).
 *
 * @internal Replaceable per the public-API decision (src/Services/*); the
 * observable surfaces are the `integrity.*`/`archive.*` config
 * keys, the command names and the stored digest shape (the integrity decision).
 */
final class AuditIntegrityService
{
    /**
     * Per-request memo of the `Schema::hasColumn` probe below (the write
     * path calls it per batch; the schema cannot change mid-process).
     */
    private ?bool $prevHashColumnExists = null;

    /**
     * Canonicalization version token (the integrity decision): part of every digest
     * input, so a future rule change can never silently verify under old
     * semantics — it requires a rechain().
     */
    public const CANON_VERSION = 'at1';

    /**
     * Chain genesis constant: the prev token substituted for a NULL/empty
     * link — no previous row, an unhashed predecessor, or an unchained-mode
     * write (`integrity.chain` false stores `prev_hash` NULL).
     */
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Frozen column order of the canonical map (the integrity decision). `id`
     * (unknown before insert; the chain order IS the id order) and
     * `checksum` (the digest cannot cover itself) are excluded by design.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'user_id',
        'user_type',
        'user_name',
        'user_email',
        'auditable_type',
        'auditable_id',
        'event',
        'old_values',
        'new_values',
        'changed_fields',
        'ip_address',
        'user_agent',
        'url',
        'method',
        'source',
        'request_id',
        'guard',
        'tenant_id',
        'metadata',
        'entry_uuid',
        'created_at',
    ];

    /**
     * JSON-cast columns normalized through decode → recursive ksort →
     * canonical re-encode (the integrity decision).
     *
     * @var list<string>
     */
    private const JSON_COLUMNS = ['old_values', 'new_values', 'changed_fields', 'metadata'];

    /**
     * Rows walked per verification/rechain chunk (bounded memory on large
     * tables, the chunking precedent).
     */
    private const CHUNK_SIZE = 1000;

    /**
     * Cap on reported failure/unhashed ids (the integrity decision): counts stay
     * complete, the id lists stay bounded.
     */
    private const MAX_REPORTED_IDS = 100;

    /**
     * Whether checksum computation/chaining is active (false by
     * default; the write path issues no extra query while off).
     */
    public function enabled(): bool
    {
        return (bool) config('audit-trail.integrity.enabled', false);
    }

    /**
     * Whether digests link to the previous row's checksum. Only
     * meaningful while enabled(); false degrades to standalone per-row
     * checksums — the write path then stores `prev_hash` NULL and always
     * passes the genesis token (the integrity decision). A WRITE-TIME rule only:
     * canonicalize()/verify() never consult it, they use each row's recorded
     * link, so flipping the flag never invalidates already-stored digests.
     */
    public function chaining(): bool
    {
        return (bool) config('audit-trail.integrity.chain', true);
    }

    /**
     * Whether the archive path is active (false by default; the
     * archive command is fail-closed while off, the integrity decision).
     */
    public function archiveEnabled(): bool
    {
        return (bool) config('audit-trail.archive.enabled', false);
    }

    /**
     * Derived archive-table name (the integrity decision): `{table_name}_archive`,
     * resolved from config so a renamed audit table renames its archive.
     */
    public function archiveTable(): string
    {
        return (string) config('audit-trail.table_name', 'audit_logs') . '_archive';
    }

    /**
     * Whether the archive table exists (consumers with
     * `migrations.load = false` own its creation — every archive-touching
     * path guards on this instead of raising a raw SQL error).
     */
    public function archiveExists(): bool
    {
        return Schema::hasTable($this->archiveTable());
    }

    /**
     * Whether the additive `prev_hash` chain-link column exists on the audit
     * table (the integrity decision). Consumers with `migrations.load = false` own its
     * creation; until it exists the write path still stores per-row digests
     * but keeps the link only implicitly (verification falls back to the
     * walked predecessor — NULL-`P` rule), instead of failing every
     * audit insert on an unknown column.
     */
    public function prevHashColumnExists(): bool
    {
        return $this->prevHashColumnExists ??= Schema::hasColumn(
            (string) config('audit-trail.table_name', 'audit_logs'),
            'prev_hash',
        );
    }

    /**
     * Chained digest for one row (the integrity decision): HMAC-SHA256 over the
     * canonical string versioned by {@see self::CANON_VERSION}, 64 lowercase hex chars — the only value
     * this package ever stores in the `checksum` column.
     *
     * Accepts write-time attribute arrays and database-read rows alike; the
     * normalization makes both produce the identical digest.
     *
     * @param  array<string, mixed>  $attributes  column => value (raw/stored shape)
     * @param  string|null  $prevChecksum  the row's recorded prev token (write time: the
     * locked chain head; verification/rechain: the row's
     * own stored `prev_hash`, or the walked predecessor's
     * checksum). NULL/empty → genesis.
     */
    public function computeChecksum(array $attributes, ?string $prevChecksum): string
    {
        return hash_hmac('sha256', $this->canonicalize($attributes, $prevChecksum), $this->key());
    }

    /**
     * The canonical digest input, public for host-side diagnostics and tests
     * (the integrity decision — the exact frozen rules). Never contains the key. The
     * prev token is used AS PASSED: applying the `integrity.chain` flag is
     * the caller's write-time job, so verification stays stable no matter
     * how the flag is set when it runs.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function canonicalize(array $attributes, ?string $prevChecksum): string
    {
        $prevToken = is_string($prevChecksum) && $prevChecksum !== ''
            ? $prevChecksum
            : self::GENESIS;

        $map = [];

        foreach (self::COLUMNS as $column) {
            $map[$column] = $this->normalize($column, $attributes[$column] ?? null);
        }

        return self::CANON_VERSION . '|prev:' . $prevToken . '|' . json_encode(
            $map,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Chain-head locking read for the write path (the integrity decision): the stored
     * checksum of the highest-id row, `FOR UPDATE` so concurrent audit
     * inserts serialize on the chain head inside the caller's transaction
     * (engines without row locks — SQLite — serialize writers at engine
     * level; `lockForUpdate()` compiles to a no-op there). Returns NULL when
     * the table is empty (→ genesis) or the head row is unhashed.
     *
     * Only ever called while enabled() — a disabled install issues no extra
     * query and takes no lock.
     */
    public function lockChainHead(ConnectionInterface $connection, string $table): ?string
    {
        $checksum = $connection->table($table)
            ->orderByDesc('id')
            ->limit(1)
            ->lockForUpdate()
            ->value('checksum');

        return is_string($checksum) && $checksum !== '' ? $checksum : null;
    }

    /**
     * Read-only chain verification (the integrity decision). Walks the table in
     * ascending `id` in bounded chunks and classifies every row. Per row,
     * with `L` = the previously walked row's stored checksum (NULL when none
     * or unhashed) and `P` = the row's own stored `prev_hash`:
     *
     * - `verified` — stored checksum equals `H(content, P)` and the link
     * holds (`P` NULL, `L` NULL, or `P` == `L`);
     * - `unhashed` — legacy NULL/empty checksum: reported explicitly with
     * ids, NEVER a failure; the walk continues with `L` = NULL;
     * - `checksum_mismatch` — MODIFIED ROW: `H(content, P)` differs from the
     * stored digest — the content, the digest or the recorded link was
     * altered after write (the recompute uses the row's OWN recorded token,
     * so a content edit cannot hide behind a link edit);
     * - `chain_link_mismatch` — BROKEN LINK: the content check passes but
     * `P` ≠ `L` (both non-NULL) — the row itself is intact, yet its
     * recorded predecessor is not the row the walk actually sees: a
     * preceding row was deleted, one was inserted out-of-band, or the
     * predecessor's checksum was edited.
     *
     * A NULL `P` skips the link check (genesis head, unhashed or
     * unchained-mode predecessor) — it can never cause a false failure.
     * When the `prev_hash` column does not exist at all (consumer has not
     * applied the runtime migration), the walked predecessor substitutes as
     * the implicit link — the pre-`prev_hash` walk semantics.
     *
     * The report carries counts and bounded id lists only — never row
     * contents, never a digest, never the key.
     *
     * @return array{
     * table: string, scanned: int, verified: int, unhashed: int,
     * unhashed_ids: list<int>, checksum_mismatches: int,
     * chain_link_mismatches: int,
     * failures: list<array{id: int, previous_id: int|null, reason: string}>,
     * truncated: bool
     * }
     */
    public function verify(?int $fromId = null, ?int $toId = null, bool $archive = false): array
    {
        $table = $archive ? $this->archiveTable() : (string) config('audit-trail.table_name', 'audit_logs');

        $report = [
            'table' => $table,
            'scanned' => 0,
            'verified' => 0,
            'unhashed' => 0,
            'unhashed_ids' => [],
            'checksum_mismatches' => 0,
            'chain_link_mismatches' => 0,
            'failures' => [],
            'truncated' => false,
        ];

        $prevChecksum = null;
        $previousId = null;

        $this->walk($table, $fromId, $toId, function (array $row) use (&$report, &$prevChecksum, &$previousId): void {
            $report['scanned']++;

            $id = (int) ($row['id'] ?? 0);
            $stored = $row['checksum'] ?? null;
            $stored = is_string($stored) && $stored !== '' ? $stored : null;

            if ($stored === null) {
                // Legacy unhashed row: explicit, never a failure; the
                // walk continues with L = NULL for the successor.
                $report['unhashed']++;

                if (count($report['unhashed_ids']) < self::MAX_REPORTED_IDS) {
                    $report['unhashed_ids'][] = $id;
                } else {
                    $report['truncated'] = true;
                }

                $prevChecksum = null;
                $previousId = $id;

                return;
            }

            // P = the row's own recorded chain link (the integrity decision); when
            // the additive column is absent the walked predecessor is the
            // implicit link (prevHashColumnExists() fallback). Database
            // reads yield string|null only.
            $link = array_key_exists('prev_hash', $row)
                ? ($row['prev_hash'] ?? null)
                : $prevChecksum;
            $link = is_string($link) && $link !== '' ? $link : null;

            if (! hash_equals($this->computeChecksum($row, $link), $stored)) {
                // Content check first: the recompute uses the row's own
                // token, so any edit to content, digest or link lands here.
                $this->recordFailure($report, $id, $previousId, 'checksum_mismatch');
            } elseif ($link !== null && $prevChecksum !== null && ! hash_equals($link, $prevChecksum)) {
                // Link check: content intact, but the recorded predecessor
                // is not the row the walk actually sees. NULL P or NULL
                // L skips — never a false failure.
                $this->recordFailure($report, $id, $previousId, 'chain_link_mismatch');
            } else {
                $report['verified']++;
            }

            $prevChecksum = $stored;
            $previousId = $id;
        });

        return $report;
    }

    /**
     * Count one failure and append it to the bounded id list (counts
     * stay complete, the list stays capped).
     *
     * @param  array{checksum_mismatches: int, chain_link_mismatches: int, failures: list<array{id: int, previous_id: int|null, reason: string}>, truncated: bool}  $report
     */
    private function recordFailure(array &$report, int $id, ?int $previousId, string $reason): void
    {
        $report[$reason === 'chain_link_mismatch' ? 'chain_link_mismatches' : 'checksum_mismatches']++;

        if (count($report['failures']) < self::MAX_REPORTED_IDS) {
            $report['failures'][] = ['id' => $id, 'previous_id' => $previousId, 'reason' => $reason];
        } else {
            $report['truncated'] = true;
        }
    }

    /**
     * The single sanctioned repair (the integrity decision): recomputes and overwrites
     * `checksum` **and `prev_hash`** for EVERY row of the table in ascending
     * `id` under one new chain, filling legacy unhashed rows and re-linking
     * successors of pruned/anonymized ones. Returns the number of rows
     * actually rewritten (rows already correct are left untouched).
     *
     * ADMINISTRATIVE ACT: re-chaining also launders real tampering — verify
     * FIRST and record the rechain externally (the integrity decision). Deliberately a
     * service method, not a console command.
     */
    public function rechain(bool $archive = false): int
    {
        $table = $archive ? $this->archiveTable() : (string) config('audit-trail.table_name', 'audit_logs');

        $rewritten = 0;
        $prevChecksum = null;

        $this->walk($table, null, null, function (array $row) use (&$rewritten, &$prevChecksum, $table): void {
            $stored = $row['checksum'] ?? null;
            $checksum = $this->computeChecksum($row, $prevChecksum);

            // Same implicit-link fallback as verify(): when the additive
            // column is absent, the walked predecessor IS the recorded link.
            $storedLink = array_key_exists('prev_hash', $row)
                ? ($row['prev_hash'] ?? null)
                : $prevChecksum;
            $storedLink = is_string($storedLink) && $storedLink !== '' ? $storedLink : null;

            $linkWrong = ($prevChecksum ?? null) !== $storedLink;
            $digestWrong = ! is_string($stored) || ! hash_equals($checksum, $stored);

            if ($digestWrong || $linkWrong) {
                $update = ['checksum' => $checksum];

                // The column is additive/consumer-owned (the integrity decision) — never
                // rewrite it when it does not exist.
                if (array_key_exists('prev_hash', $row)) {
                    $update['prev_hash'] = $prevChecksum;
                }

                DB::table($table)->where('id', (int) $row['id'])->update($update);

                $rewritten++;
            }

            $prevChecksum = $checksum;
        });

        return $rewritten;
    }

    /**
     * Query builder over the ARCHIVE table shaped by the same Audit model
     * (the integrity decision): archived rows hydrate with the frozen casts
     * and the presentation methods, so the storage-contract read
     * surface reaches archived records unchanged.
     */
    public function archiveQuery(): Builder
    {
        $model = new Audit();
        $model->setTable($this->archiveTable());

        return $model->newQuery();
    }

    /**
     * Query builder over the SOURCE audit table (the archive command's read
     * side — Audit::query() equivalent kept here so both tables resolve
     * through one seam).
     */
    public function sourceQuery(): Builder
    {
        return Audit::query();
    }

    /**
     * Walk rows in ascending `id` in bounded chunks, handed to the callback
     * as plain arrays. Optional inclusive id bounds support chunked auditing
     * of huge tables (`audit-trail:verify --from/--to`).
     *
     * @param  callable(array<string, mixed>): void  $each
     */
    private function walk(string $table, ?int $fromId, ?int $toId, callable $each): void
    {
        DB::table($table)
            ->orderBy('id')
            ->when($fromId !== null, static fn ($query) => $query->where('id', '>=', $fromId))
            ->when($toId !== null, static fn ($query) => $query->where('id', '<=', $toId))
            ->chunkById(self::CHUNK_SIZE, static function ($rows) use ($each): void {
                foreach ($rows as $row) {
                    $each((array) $row);
                }
            }, 'id');
    }

    /**
     * Per-column value normalization (the integrity decision): erases every
     * write-time-vs-read-back and driver-vs-driver representation gap so one
     * canonical string reproduces on any supported runtime.
     */
    private function normalize(string $column, mixed $value): mixed
    {
        if (in_array($column, self::JSON_COLUMNS, true)) {
            return $this->normalizeJson($value);
        }

        if ($column === 'created_at') {
            return $this->normalizeTimestamp($value);
        }

        // Scalars to string: SQLite returns native ints where MySQL PDO
        // returns numeric strings — the digest must not depend on the driver.
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * JSON column normalization: decode → recursive ksort → the canonical
     * encoder re-serializes the array as part of the whole map. Unparsable
     * or non-array content degrades to NULL (stored JSON columns are always
     * valid JSON or NULL — anything else is already evidence of tampering
     * and verifying against NULL will mismatch, which is correct).
     */
    private function normalizeJson(mixed $value): ?array
    {
        if (is_string($value)) {
            try {
                $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return null;
            }

            $value = $decoded;
        }

        if (! is_array($value)) {
            return null;
        }

        $this->ksortRecursive($value);

        return $value;
    }

    /**
     * Timestamp normalization: the stored WALL time as `Y-m-d H:i:s`, never
     * timezone-converted (the integrity decision — conversion would make verification
     * depend on the verifying runtime's timezone). Unparsable → NULL.
     */
    private function normalizeTimestamp(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->format('Y-m-d H:i:s');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Deterministic key order at every nesting depth (lists keep their
     * ascending integer keys, so capture order survives).
     *
     * @param  array<array-key, mixed>  $array
     */
    private function ksortRecursive(array &$array): void
    {
        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }

        unset($value);

        ksort($array, SORT_REGULAR);
    }

    /**
     * Effective HMAC key (the integrity decision): the dedicated `integrity.key` when
     * configured (host environment — never a committed literal), else a key
     * derived from `app.key`. Secret material: never logged, echoed or
     * included in any report or exception this service produces.
     */
    private function key(): string
    {
        $configured = config('audit-trail.integrity.key');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return hash('sha256', 'hashox/laravel-audit-trail|integrity|v2|' . (string) config('app.key'));
    }
}
