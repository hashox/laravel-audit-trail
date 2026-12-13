<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Console;

use Hashox\AuditTrail\Services\AuditIntegrityService;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;

/**
 * Integrity-chain verification (the integrity decision).
 *
 * @internal Command name `audit-trail:verify` is Public
 * (additive minor); the options and output shape may change freely.
 *
 * READ-ONLY operator surface for: recomputes the chained HMAC digest of
 * every row (ascending `id`, bounded chunks) and classifies it — verified,
 * unhashed (legacy NULL checksum: reported EXPLICITLY, never a failure),
 * checksum_mismatch (modified row) or chain_link_mismatch (broken link:
 * content intact, recorded predecessor wrong). Exit code is the alerting
 * signal: SUCCESS when nothing mismatches (unhashed rows only warn), FAILURE
 * on any mismatch — schedulers and CI can wire straight onto it.
 *
 * Runs even while `integrity.enabled` is false (diagnosing legacy or
 * key-rotated installs is the point) with one warning. Reports counts and
 * bounded id lists only — never row contents, never a digest, never the key
 * (the integrity decision: a leaked expected digest would enable offline forging).
 *
 * Repairs are deliberately NOT this command's job: after privacy operations,
 * pruning, legacy backfill or key rotation, an administrator re-runs the
 * chain through AuditIntegrityService::rechain() — an administrative act the
 * package never triggers on its own.
 */
class VerifyAuditIntegrityCommand extends Command
{
    /**
     * Laravel-populated console view components (must be declared by every
     * custom command subclass using the factory — strict-typing pitfall).
     *
     * @var Factory
     */
    protected $components;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit-trail:verify
                    {--from= : Only verify rows with an id greater than or equal to this value}
                    {--to= : Only verify rows with an id less than or equal to this value}
                    {--archive : Verify the archive table instead of the source table}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify audit log checksums and the hash chain (tamper evidence, not legal certification — the integrity decision)';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(AuditIntegrityService $integrity): int
    {
        $archive = (bool) $this->option('archive');

        $from = $this->resolveBound('from');
        $to = $this->resolveBound('to');

        if ($from === false || $to === false) {
            $this->components->error('--from and --to must be positive integers.');

            return self::FAILURE;
        }

        if ($archive && ! $integrity->archiveExists()) {
            $this->components->error(sprintf('Archive table [%s] does not exist; run php artisan migrate first.', $integrity->archiveTable()));

            return self::FAILURE;
        }

        if (! $integrity->enabled()) {
            $this->components->warn('integrity.enabled is false: verifying stored digests anyway (read-only diagnostic).');
        }

        /** @var array{table: string, scanned: int, verified: int, unhashed: int, unhashed_ids: list<int>, checksum_mismatches: int, chain_link_mismatches: int, failures: list<array{id: int, previous_id: int|null, reason: string}>, truncated: bool} $report */
        $report = $integrity->verify($from, $to, $archive);

        $this->components->twoColumnDetail('Table', $report['table']);
        $this->components->twoColumnDetail('Scanned', (string) $report['scanned']);
        $this->components->twoColumnDetail('Verified', (string) $report['verified']);

        if ($report['unhashed'] > 0) {
            // Legacy unhashed rows are handled EXPLICITLY — named, with
            // their (bounded) ids, and never counted as failures.
            $this->components->warn(sprintf(
                '%d legacy row(s) carry no checksum (ids: %s%s) — not failures; run AuditIntegrityService::rechain() to fold them into the chain.',
                $report['unhashed'],
                implode(', ', $report['unhashed_ids']),
                $report['truncated'] ? ', …' : '',
            ));
        }

        if ($report['checksum_mismatches'] > 0) {
            $this->components->error(sprintf(
                '%d MODIFIED row(s): stored checksum does not match the recomputed digest (ids: %s).',
                $report['checksum_mismatches'],
                $this->failureIds($report, 'checksum_mismatch'),
            ));
        }

        if ($report['chain_link_mismatches'] > 0) {
            $this->components->error(sprintf(
                '%d BROKEN CHAIN LINK(s): row content intact but the recorded predecessor is wrong — a row was deleted, inserted or its checksum edited (ids: %s).',
                $report['chain_link_mismatches'],
                $this->failureIds($report, 'chain_link_mismatch'),
            ));
        }

        $failed = $report['checksum_mismatches'] + $report['chain_link_mismatches'];

        if ($failed > 0) {
            $this->components->warn('After a legitimate privacy/prune operation this is expected — re-run the chain via AuditIntegrityService::rechain (administrative act, the integrity decision).');

            return self::FAILURE;
        }

        $this->components->info('Integrity verification passed: no modified rows and no broken chain links.');

        return self::SUCCESS;
    }

    /**
     * Bounded id list of one failure class for the console line (the report
     * already caps the list; this only renders it).
     *
     * @param  array{failures: list<array{id: int, previous_id: int|null, reason: string}>, truncated: bool}  $report
     */
    private function failureIds(array $report, string $reason): string
    {
        $ids = array_map(
            static fn (array $failure): string => $failure['previous_id'] !== null
                ? $failure['id'] . ' (after ' . $failure['previous_id'] . ')'
                : (string) $failure['id'],
            array_values(array_filter(
                $report['failures'],
                static fn (array $failure): bool => $failure['reason'] === $reason,
            )),
        );

        return implode(', ', $ids) . ($report['truncated'] ? ', …' : '');
    }

    /**
     * Optional inclusive id bound: null when the option is absent, false
     * when present but not a positive integer (rejected instead of silently
     * verifying everything — the prune resolveDays() validation rule).
     *
     * @return int|false|null
     */
    private function resolveBound(string $option): int|false|null
    {
        $raw = $this->option($option);

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw) || (int) $raw < 1 || (string) (int) $raw !== trim((string) $raw)) {
            return false;
        }

        return (int) $raw;
    }
}
