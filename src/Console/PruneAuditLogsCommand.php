<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Console;

use Hashox\AuditTrail\Models\Audit;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Carbon;

/**
 * Retention pruning.
 *
 * @internal Command name `audit-trail:prune` is Public;
 * the implementation may change freely.
 *
 * Deletes audit rows whose `created_at` is strictly older than the cutoff
 * (now − `retention.days`, overridable per-run with `--days`), never touching
 * rows of the `retention.keep_forever_models` subjects. Deletion is
 * irreversible, so an interactive run confirms first unless `--force` is
 * given; the scheduled registration (provider, gated by `retention.enabled`)
 * always passes `--force` because the scheduler is non-interactive.
 *
 * Manual runs are deliberately NOT gated on `retention.enabled` (bounded
 * decision): the switch owns the *automatic schedule* only, so
 * an application that keeps retention off can still prune on demand — e.g. as
 * a data-minimization step. Rows with a NULL `created_at` are never
 * matched by the cutoff comparison and survive.
 *
 * Deletes run in id-ordered chunks so a large backlog cannot produce one
 * unbounded statement. Only aggregate counts and the cutoff are
 * ever printed — never row contents (a deliberate safeguard).
 */
class PruneAuditLogsCommand extends Command
{
    /**
     * Laravel-populated console view components (must be declared by every
     * custom command subclass using the factory — strict-typing pitfall).
     *
     * @var Factory
     */
    protected $components;

    /**
     * Rows deleted per chunked statement (bound).
     */
    private const CHUNK_SIZE = 1000;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit-trail:prune
                    {--days= : Delete logs older than this many days (overrides retention.days)}
                    {--force : Skip the irreversible-deletion confirmation (required for unattended runs)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Permanently delete audit logs older than the retention cutoff ';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $days = $this->resolveDays();

        if ($days === null) {
            $this->components->error('Retention days must be a positive integer (retention.days or --days).');

            return self::FAILURE;
        }

        // "older than X days": rows strictly before the cutoff go;
        // a row exactly at the cutoff is inside the retention window (QA).
        $cutoff = Carbon::now()->subDays($days);

        if (! $this->confirmed(
            "Permanently delete audit logs older than {$cutoff->toDateTimeString()} ({$days} days)? This cannot be undone."
        )) {
            $this->components->warn('Pruning aborted; no rows were deleted.');

            return self::SUCCESS;
        }

        $protected = $this->keepForeverModels();
        $deleted = 0;

        Audit::query()
            ->where('created_at', '<', $cutoff->format('Y-m-d H:i:s'))
            ->when($protected !== [], static fn ($query) => $query->whereNotIn('auditable_type', $protected))
            ->chunkById(self::CHUNK_SIZE, static function ($rows) use (&$deleted): void {
                $deleted += Audit::query()->whereKey($rows->modelKeys())->delete();
            });

        $this->components->info(sprintf(
            'Pruned %d audit log row(s) older than %s (%d-day retention).',
            $deleted,
            $cutoff->toDateTimeString(),
            $days,
        ));

        if ($protected !== []) {
            $this->components->twoColumnDetail(
                'Keep-forever models (never pruned)',
                (string) count($protected),
            );
        }

        if (! (bool) config('audit-trail.retention.enabled', false)) {
            $this->components->warn(
                'retention.enabled is false: this was a manual run; no automatic prune schedule is registered.',
            );
        }

        return self::SUCCESS;
    }

    /**
     * Irreversible-action confirmation: `--force` answers yes (the scheduler's
     * non-interactive path); an interactive run gets a yes/no prompt; a run
     * that can neither (piped, no TTY, no --force) aborts instead of throwing
     * — an unattended prune must never delete unconfirmed.
     */
    private function confirmed(string $question): bool
    {
        if ((bool) $this->option('force')) {
            return true;
        }

        try {
            return (bool) $this->components->confirm($question, false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Effective retention window: `--days` wins over `retention.days` (custom
     * retention days); anything not a positive integer is rejected
     * instead of silently pruning everything (days <= 0) or nothing.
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
     * `retention.keep_forever_models`, normalized to non-empty class strings.
     * Matching is the exact stored `auditable_type` value (FQCN, or the
     * morph alias when the host maps one) — the same string the capture path
     * writes, so no fuzzy resolution is attempted.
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
