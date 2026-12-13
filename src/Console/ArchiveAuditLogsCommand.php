<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Console;

use Hashox\AuditTrail\Services\AuditIntegrityService;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Archive logging to the separate table (the integrity decision).
 *
 * @internal Command name `audit-trail:archive` is Public
 * (additive minor); the implementation and options may change freely.
 *
 * COPIES retention-eligible audit rows into the derived
 * `{table_name}_archive` table and NEVER deletes source rows: the
 * command has no source-deletion option at all — removal stays the already
 * shipped, already confirmed `audit-trail:prune`'s job (documented workflow:
 * archive first, then prune). Eligibility is exactly the retention window
 * `created_at` strictly older than now − days (`--days` override, else
 * `retention.days`), `retention.keep_forever_models` excluded, NULL
 * `created_at` rows never eligible — what prune would delete, archive can
 * preserve first.
 *
 * Idempotent under retry (the integrity decision): the source row's `id` is the
 * archive primary key, copies go through insertOrIgnore, and `archived_at`
 * of an already-archived row is never refreshed — running twice over the
 * same eligible set archives every row exactly once. Hashes are retained:
 * the frozen column set plus `entry_uuid`, `checksum` and `prev_hash`
 * is copied verbatim (host-added extra columns are outside the archive
 * contract), so `audit-trail:verify --archive` proves the copies intact.
 *
 * Fail-closed while `archive.enabled` is false (unlike prune, whose
 * manual path stays open for data minimization; archiving is a preservation
 * feature with no equivalent urgency). Non-destructive, therefore no
 * confirmation prompt (the integrity decision, frozen contrast to prune). Only
 * aggregate counts and the cutoff are ever printed — never row contents
 * (a deliberate safeguard).
 */
class ArchiveAuditLogsCommand extends Command
{
    /**
     * Laravel-populated console view components (must be declared by every
     * custom command subclass using the factory — strict-typing pitfall).
     *
     * @var Factory
     */
    protected $components;

    /**
     * Rows copied per chunked batch (the same bound the prune command uses).
     */
    private const CHUNK_SIZE = 1000;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit-trail:archive
                    {--days= : Archive logs older than this many days (overrides retention.days)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Copy retention-eligible audit logs into the archive table (idempotent; source rows are kept — )';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(AuditIntegrityService $integrity): int
    {
        // Fail-closed while the archive path is disabled.
        if (! $integrity->archiveEnabled()) {
            $this->components->error('archive.enabled is false: the archive path is disabled (the integrity decision). Nothing was copied.');

            return self::FAILURE;
        }

        if (! $integrity->archiveExists()) {
            $this->components->error(sprintf(
                'Archive table [%s] does not exist. Run php artisan migrate (audit-trail.migrations.load) or create it yourself when migrations.load is false.',
                $integrity->archiveTable(),
            ));

            return self::FAILURE;
        }

        $days = $this->resolveDays();

        if ($days === null) {
            $this->components->error('Retention days must be a positive integer (retention.days or --days).');

            return self::FAILURE;
        }

        // Same cutoff semantics as prune: rows strictly before the
        // cutoff are eligible; a row exactly at it stays inside the window.
        $cutoff = Carbon::now()->subDays($days);
        $protected = $this->keepForeverModels();
        $archivedAt = Carbon::now()->toDateTimeString();

        $scanned = 0;
        $archived = 0;

        $integrity->sourceQuery()
            ->where('created_at', '<', $cutoff->format('Y-m-d H:i:s'))
            ->when($protected !== [], static fn ($query) => $query->whereNotIn('auditable_type', $protected))
            ->chunkById(self::CHUNK_SIZE, function ($rows) use (&$scanned, &$archived, $integrity, $archivedAt): void {
                $payload = [];

                foreach ($rows as $row) {
                    $scanned++;
                    $payload[] = $this->archivePayload($row->getAttributes(), $archivedAt);
                }

                if ($payload !== []) {
                    // The integrity decision: the PK (source id) is the dedupe arbiter —
                    // a re-run inserts nothing new and never duplicates.
                    $archived += DB::table($integrity->archiveTable())->insertOrIgnore($payload);
                }
            });

        $this->components->info(sprintf(
            'Archived %d of %d eligible audit log row(s) older than %s (%d-day window) into [%s]; %d already archived.',
            $archived,
            $scanned,
            $cutoff->toDateTimeString(),
            $days,
            $integrity->archiveTable(),
            $scanned - $archived,
        ));

        // stated on every run: archiving is preservation, never removal.
        $this->components->info('Source rows were NOT deleted; use audit-trail:prune (confirmed) to remove them.');

        if ($protected !== []) {
            $this->components->twoColumnDetail(
                'Keep-forever models (never archived)',
                (string) count($protected),
            );
        }

        return self::SUCCESS;
    }

    /**
     * One archive insert row: the frozen column set plus `id`,
     * `checksum`, `prev_hash` and `entry_uuid` copied VERBATIM from the
     * stored raw attributes (hashes retained), plus `archived_at`. A
     * whitelist by construction — host-added extra source columns are
     * outside the archive contract (the integrity decision) and never reach the insert.
     *
     * @param  array<string, mixed>  $attributes  raw stored attributes of the source row
     * @return array<string, mixed>
     */
    private function archivePayload(array $attributes, string $archivedAt): array
    {
        $payload = ['id' => (int) $attributes['id'], 'archived_at' => $archivedAt];

        foreach ([...AuditIntegrityService::COLUMNS, 'checksum', 'prev_hash'] as $column) {
            $payload[$column] = $attributes[$column] ?? null;
        }

        return $payload;
    }

    /**
     * Effective eligibility window: `--days` wins over `retention.days`
     * ("respects retention eligibility"); anything not a positive
     * integer is rejected instead of silently archiving everything or
     * nothing (the prune resolveDays() rule, verbatim).
     */
    private function resolveDays(): ?int
    {
        $raw = $this->option('days');

        if ($raw === null || $raw === '') {
            $raw = config('audit-trail.retention.days', 90);
        }

        if (! is_numeric($raw) || (int) $raw < 1 || (string) (int) $raw !== trim((string) $raw)) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * `retention.keep_forever_models`, normalized to non-empty class strings
     * — the exact stored `auditable_type` match prune uses (seam), so
     * archive eligibility and prune eligibility can never diverge.
     *
     * @return list<string>
     */
    private function keepForeverModels(): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', (array) config('audit-trail.retention.keep_forever_models', [])),
            static fn (string $model): bool => trim($model) !== '',
        )));
    }
}
