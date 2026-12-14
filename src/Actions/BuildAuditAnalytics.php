<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Carbon\CarbonImmutable;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Hashox\AuditTrail\Support\TenantContext;
use Hashox\AuditTrail\Support\ValueMasker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The analytics aggregate + anomaly-signal builder (widgets,
 * bulk change detection, anomaly rules, v2.0).
 *
 * One action owns every number the analytics page renders, so the widgets and
 * the signals can never drift apart in their window, tenant scope or bounds.
 * The feature is explicitly NOT a SIEM, NOT real-time streaming and NOT
 * machine learning (out-of-scope list): every figure is a plain bounded
 * GROUP BY / EXISTS aggregate over the stored rows, evaluated on page load,
 * and every signal carries the rule parameters that produced it so the page
 * can EXPLAIN it in words ("configurable and explainable").
 *
 * Guarantees binding on this class:
 * - **Bounded window (known risk "unbounded aggregate queries").**
 * Every query runs inside a resolved `[from, to]` day window: the validated
 * request dates when present, otherwise the last `analytics.default_window_days`
 * days; any span wider than `analytics.max_window_days` (itself capped at
 * {@see self::ABSOLUTE_MAX_WINDOW_DAYS}) is REJECTED with a field error,
 * never silently truncated — the same "rejected, not defaulted" discipline
 * {@see AuditLogQuery} applies to its filters.
 * - **Tenant isolation (the API-and-tenant decision).** Every widget and every signal
 * query composes {@see TenantContext::scope()} on the shared
 * {@see AuditLogQuery} seam — including the correlated lookback subqueries,
 * which replicate the same predicate under their own alias so another
 * tenant's row can never suppress or provoke a signal.
 * - **Bounded result sets.** Widgets are DB-side aggregates with a
 * `top_n` LIMIT (clamped 1..50); signals return a count, a per-group
 * breakdown capped at `top_n` and at most `sample_limit` sample rows —
 * the page never loads the matched row set itself.
 * - **Masking.** Actor emails leave this class only through
 * {@see ValueMasker}; user names/IPs render exactly as the permission-gated
 * list/detail pages already show them (same `view` ability).
 * - **Driver portability (the support decision).** Only Eloquent/Query Builder grammar
 * plus `COUNT(*)`/`MAX()` aggregates and one fixed, input-free per-driver
 * day expression (`strftime` on SQLite, `DATE()` on MySQL/MariaDB,
 * `TO_CHAR` on PostgreSQL) — see {@see self::dayExpression()}; every value
 * comparison stays a bound parameter.
 *
 * "failed events" (bounded decision, owner-confirmed): the package has
 * no native failed-event vocabulary — audit-write failures are reported to the
 * app log (the queue decision) and never stored as rows — so the widget counts
 * stored event NAMES matching `analytics.failed_event_patterns` with the same
 * exact + whole-name glob, case-insensitive semantics as `exclude_fields`
 * (reusing {@see SensitiveFieldPolicy::matches()}), `[]` counts nothing.
 *
 * @internal Implementation detail (src/Actions/*); the observable
 * surface is the `audit-trail.analytics` page and the
 * `audit-trail.analytics.*` config keys, not this class.
 */
final class BuildAuditAnalytics
{
    /**
     * Absolute ceiling for `analytics.max_window_days`: a host can lower
     * the window bound but never raise it past one year, so an aggregate can
     * never be pointed at the full table history through config alone.
     */
    public const ABSOLUTE_MAX_WINDOW_DAYS = 366;

    /** Ceiling for `analytics.top_n` — one widget row set stays small. */
    public const MAX_TOP_N = 50;

    /** Ceiling for `analytics.sample_limit` — signal samples stay a preview. */
    public const MAX_SAMPLES = 20;

    /** Ceiling for the two lookback knobs and the volume threshold. */
    public const MAX_LOOKBACK_DAYS = 366;

    /** Quiet-hours wire format ("unusual time"). */
    private const TIME_PATTERN = '/^([01]?\d|2[0-3]):[0-5]\d$/';

    /**
     * Feature switch, read live per call (the restore/tenant runtime-read
     * precedent) so a host flip or a stale route cache never leaves the
     * feature half-reachable; the controller re-checks it at request time.
     */
    public static function enabled(): bool
    {
        return (bool) config('audit-trail.analytics.enabled', false);
    }

    /**
     * Resolve the bounded analysis window. Accepts only the validated
     * `Y-m-d` strings {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest}
     * produces; a wider-than-allowed span is a user error, not a truncation.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: string} [date_from, date_to] as Y-m-d
     */
    public function resolveRange(array $validated): array
    {
        $defaultDays = $this->clampInt(
            config('audit-trail.analytics.default_window_days'),
            1,
            self::ABSOLUTE_MAX_WINDOW_DAYS,
            30,
        );
        $maxDays = $this->clampInt(
            config('audit-trail.analytics.max_window_days'),
            1,
            self::ABSOLUTE_MAX_WINDOW_DAYS,
            92,
        );
        $maxDays = min($maxDays, self::ABSOLUTE_MAX_WINDOW_DAYS);
        $defaultDays = min($defaultDays, $maxDays);

        $today = CarbonImmutable::today(config('app.timezone'));

        $from = $this->dateOr($validated['date_from'] ?? null);
        $to = $this->dateOr($validated['date_to'] ?? null);

        // Absent side(s): default to the last `default_window_days` days.
        $to ??= $today;
        $from ??= $to->subDays($defaultDays - 1);

        if ($to->lessThan($from)) {
            throw ValidationException::withMessages([
                'date_to' => 'The to date must be on or after the from date.',
            ]);
        }

        $spanDays = (int) $from->diffInDays($to) + 1;

        if ($spanDays > $maxDays) {
            throw ValidationException::withMessages([
                'date_from' => "The analytics window may not exceed {$maxDays} days.",
            ]);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    /**
     * Build the full analytics report: the five widgets plus the
     * enabled signals, all inside one resolved window.
     *
     * @param  array<string, mixed>  $validated  AuditListRequest::validated()
     * @return array<string, mixed>
     */
    public function build(array $validated): array
    {
        [$from, $to] = $this->resolveRange($validated);

        $topN = $this->clampInt(config('audit-trail.analytics.top_n'), 1, self::MAX_TOP_N, 10);
        $sampleLimit = $this->clampInt(config('audit-trail.analytics.sample_limit'), 1, self::MAX_SAMPLES, 5);

        // Window bounds join the validated filters (search/user_id/model/
        // ip/url/field/source/guard) so the widgets aggregate the same scoped
        // set the list page would show; `events` is dropped because two
        // widgets own an event predicate (failed events, per-day split is
        // event-agnostic) and an ANDed events filter would distort them.
        $base = $this->baseFilters($validated, $from, $to);

        $policy = SensitiveFieldPolicy::for(null);
        $tenants = app(TenantContext::class);

        return [
            'range_from' => $from,
            'range_to' => $to,
            'top_n' => $topN,
            'active_users' => $this->activeUsers($base, $tenants, $topN),
            'changed_models' => $this->changedModels($base, $tenants, $topN),
            'changes_per_day' => $this->changesPerDay($base, $tenants),
            'failed_events' => $this->failedEvents($base, $tenants, $topN, $policy),
            'top_ips' => $this->topIps($base, $tenants, $topN),
            'signals' => $this->signals($base, $tenants, $topN, $sampleLimit),
        ];
    }

    // ------------------------------------------------------------------
    // widgets
    // ------------------------------------------------------------------

    /**
     * Most active users: authenticated identities (a concrete `user_id`;
     * guest/system rows carry null and are excluded by the grouping),
     * ordered by entry count. The cached email is masked here.
     *
     * @param  array<string, mixed>  $base
     * @return list<array{label: string, email: string|null, total: int}>
     */
    private function activeUsers(array $base, TenantContext $tenants, int $topN): array
    {
        $rows = $this->widget($base, $tenants)
            ->selectRaw('user_type, user_id, MAX(user_name) as user_name, MAX(user_email) as user_email, COUNT(*) as total')
            ->whereNotNull('user_id')
            ->groupBy('user_type', 'user_id')
            // reorder(): the seam's default created_at/id sort would both
            // outrank the count ordering and be invalid in a grouped query
            // (ONLY_FULL_GROUP_BY / pgsql) — the widget owns its ordering.
            ->reorder()
            ->orderByDesc('total')
            ->orderBy('user_id')
            ->limit($topN)
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $name = is_string($row['user_name'] ?? null) && $row['user_name'] !== '' ? $row['user_name'] : null;
            $email = is_string($row['user_email'] ?? null) && $row['user_email'] !== '' ? $row['user_email'] : null;

            $out[] = [
                'label' => $name ?? '#' . (string) $row['user_id'],
                'email' => $email !== null ? (string) ValueMasker::mask($email, ValueMasker::EMAIL) : null,
                'total' => (int) $row['total'],
            ];
        }

        return $out;
    }

    /**
     * Most changed models: entry counts grouped by the stored
     * `auditable_type` (FQCN or morph alias, as stored — never resolved to a
     * class here, so a deleted/renamed model still reports).
     *
     * @param  array<string, mixed>  $base
     * @return list<array{label: string, total: int}>
     */
    private function changedModels(array $base, TenantContext $tenants, int $topN): array
    {
        $rows = $this->widget($base, $tenants)
            ->selectRaw('auditable_type, COUNT(*) as total')
            ->groupBy('auditable_type')
            ->reorder()
            ->orderByDesc('total')
            ->orderBy('auditable_type')
            ->limit($topN)
            ->get();

        return $rows->map(
            static fn ($row): array => [
                'label' => (string) ($row['auditable_type'] ?? ''),
                'total' => (int) $row['total'],
            ],
        )->all();
    }

    /**
     * Changes per day: one row per calendar day inside the window, ascending.
     * The day expression is bound-parameter free and driver-portable: SQLite
     * `strftime('%Y-%m-%d', …)`, MySQL/MariaDB `DATE(…)`, PostgreSQL
     * `TO_CHAR(…, 'YYYY-MM-DD')` — resolved from the connection driver, each
     * over the `created_at` column only (no user input reaches the expression).
     *
     * @param  array<string, mixed>  $base
     * @return list<array{day: string, total: int}>
     */
    private function changesPerDay(array $base, TenantContext $tenants): array
    {
        $query = $this->widget($base, $tenants);
        $day = $this->dayExpression($query->getConnection()->getDriverName());

        $rows = $query
            ->selectRaw("{$day} as day, COUNT(*) as total")
            ->groupByRaw($day)
            ->reorder()
            ->orderBy('day')
            ->get();

        return $rows->map(
            static fn ($row): array => [
                'day' => (string) ($row['day'] ?? ''),
                'total' => (int) $row['total'],
            ],
        )->all();
    }

    /**
     * Failed events (a bounded decision): total + per-event-name
     * breakdown of stored rows whose `event` matches
     * `analytics.failed_event_patterns` (exact + whole-name glob,
     * case-insensitive — {@see SensitiveFieldPolicy::matches()} semantics,
     * reproduced in SQL as LOWER-equality / LIKE-with-escaped-wildcards).
     *
     * @param  array<string, mixed>  $base
     * @return array{total: int, by_event: list<array{event: string, total: int}>}
     */
    private function failedEvents(array $base, TenantContext $tenants, int $topN, SensitiveFieldPolicy $policy): array
    {
        $patterns = $this->failedEventPatterns();

        if ($patterns === []) {
            return ['total' => 0, 'by_event' => []];
        }

        // Two independent instances of the same predicate (never a clone: an
        // Eloquent builder clone is shallow and would share its query
        // builder). $self survives Laravel's sub-query closure rebinding.
        $self = $this;
        $factory = static fn (): Builder => $self->failedEventsQuery($base, $tenants, $patterns);

        $total = (int) $factory()->count();

        $rows = $factory()
            ->selectRaw('event, COUNT(*) as total')
            ->groupBy('event')
            ->reorder()
            ->orderByDesc('total')
            ->orderBy('event')
            ->limit($topN)
            ->get()
            ->all();

        $byEvent = [];

        foreach ($rows as $row) {
            $event = (string) ($row['event'] ?? '');

            // The SQL predicate is the coarse pre-filter; the authoritative
            // per-name check is the same policy matcher the exclusion lists
            // use, so a LIKE-colliding name (e.g. `X_failed` vs `*_failed`
            // case folding) can never inflate the breakdown.
            if ($event === '' || ! $this->matchesAny($event, $patterns, $policy)) {
                continue;
            }

            $byEvent[] = ['event' => $event, 'total' => (int) $row['total']];
        }

        return ['total' => $total, 'by_event' => $byEvent];
    }

    /**
     * One fresh window/tenant-scoped query carrying the failed-event name
     * predicate, built identically for the count and the breakdown pass.
     *
     * @param  array<string, mixed>  $base
     * @param  list<string>  $patterns
     */
    private function failedEventsQuery(array $base, TenantContext $tenants, array $patterns): Builder
    {
        $query = $this->widget($base, $tenants);
        $self = $this;
        // Driver-derived constant, never request data: the ESCAPE clause is SQL
        // text (a binding cannot carry syntax), so it has to be settled here.
        $escape = $self->likeEscapeLiteral($query->getConnection()->getDriverName());

        $query->where(function (Builder $q) use ($patterns, $self, $escape): void {
            foreach ($self->failedEventSql($patterns) as [$kind, $value]) {
                $kind === 'exact'
                    ? $q->orWhereRaw('LOWER(event) = LOWER(?)', [$value])
                    : $q->orWhereRaw("event LIKE ? ESCAPE {$escape}", [$value]);
            }
        });

        return $query;
    }

    /**
     * The LIKE escape character spelled the way each driver parses it.
     *
     * The escaped glob value (`%\_failed`) needs an explicit `ESCAPE` clause
     * because SQLite has no default escape character, but MySQL/MariaDB parse
     * string literals with backslash escaping: `'\'` there swallows its own
     * closing quote and the whole statement dies with a 1064 syntax error. Those
     * drivers get the doubled form (which still evaluates to one backslash --
     * also their LIKE default), while SQLite and PostgreSQL (standard
     * conforming strings on since 9.1) take `'\'` literally.
     */
    private function likeEscapeLiteral(string $driver): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "'\\\\'",
            default => "'\\'",
        };
    }

    /**
     * Top IP addresses: entry counts grouped by the stored `ip_address`
     * (nulls excluded — console/queue rows carry none). IPs render exactly as
     * the permission-gated list/detail pages already show them (same
     * `view` ability; the dashboard contract never masked the column).
     *
     * @param  array<string, mixed>  $base
     * @return list<array{ip: string, total: int}>
     */
    private function topIps(array $base, TenantContext $tenants, int $topN): array
    {
        $rows = $this->widget($base, $tenants)
            ->selectRaw('ip_address, COUNT(*) as total')
            ->whereNotNull('ip_address')
            ->groupBy('ip_address')
            ->reorder()
            ->orderByDesc('total')
            ->orderBy('ip_address')
            ->limit($topN)
            ->get();

        return $rows->map(
            static fn ($row): array => [
                'ip' => (string) ($row['ip_address'] ?? ''),
                'total' => (int) $row['total'],
            ],
        )->all();
    }

    // ------------------------------------------------------------------
    // anomaly rules + bulk change detection
    // ------------------------------------------------------------------

    /**
     * Evaluate every ENABLED rule inside the window. Each signal is an
     * explainable counter: the matched-row count, a per-group breakdown
     * (capped at `top_n`), at most `sample_limit` sample rows and the rule
     * parameters that produced it — the view renders the explanation sentence
     * from `rule` + `params` through the lang keys, so no threshold is opaque.
     *
     * @param  array<string, mixed>  $base
     * @return list<array{rule: string, count: int, breakdown: list<array<string, mixed>>, samples: list<array<string, mixed>>, params: array<string, mixed>}>
     */
    private function signals(array $base, TenantContext $tenants, int $topN, int $sampleLimit): array
    {
        $signals = [];

        $unusualIp = $this->unusualIp($base, $tenants, $sampleLimit);
        if ($unusualIp !== null) {
            $signals[] = $unusualIp;
        }

        $unusualTime = $this->unusualTime($base, $tenants, $sampleLimit);
        if ($unusualTime !== null) {
            $signals[] = $unusualTime;
        }

        $unusualVolume = $this->unusualVolume($base, $tenants, $topN);
        if ($unusualVolume !== null) {
            $signals[] = $unusualVolume;
        }

        $unusualBehavior = $this->unusualBehavior($base, $tenants, $sampleLimit);
        if ($unusualBehavior !== null) {
            $signals[] = $unusualBehavior;
        }

        return $signals;
    }

    /**
     * "unusual IP": window entries of authenticated actors from an IP
     * the SAME actor was not seen using during the preceding `lookback_days`.
     * The lookback subquery carries the tenant predicate under its own alias
     * (the API-and-tenant decision), so another tenant's history can never suppress a
     * signal — nor leak into its explanation.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>|null null when the rule is disabled
     */
    private function unusualIp(array $base, TenantContext $tenants, int $sampleLimit): ?array
    {
        if (! $this->ruleEnabled('unusual_ip')) {
            return null;
        }

        $lookback = $this->clampInt(
            config('audit-trail.analytics.anomalies.unusual_ip.lookback_days'),
            1,
            self::MAX_LOOKBACK_DAYS,
            30,
        );
        $lookbackStart = $this->windowStart($base)->subDays($lookback);

        // Laravel REBINDS sub-query closures to the new sub-builder, so $this
        // inside whereNotExists would be the Builder — the action is captured
        // as $self, which rebinding does not touch.
        $self = $this;
        $table = (new Audit())->getTable();
        $windowStart = $this->windowStart($base);

        $factory = function () use ($base, $tenants, $table, $lookbackStart, $windowStart, $self): Builder {
            $query = $self->widget($base, $tenants, 'outer_audit');

            $query->whereNotNull('user_id')
                ->whereNotNull('ip_address')
                ->whereNotExists(function ($sub) use ($table, $lookbackStart, $windowStart, $tenants, $self): void {
                    $sub->from($table . ' as prior_audit')
                        ->whereColumn('prior_audit.user_id', 'outer_audit.user_id')
                        ->whereColumn('prior_audit.user_type', 'outer_audit.user_type')
                        ->whereColumn('prior_audit.ip_address', 'outer_audit.ip_address')
                        ->where('prior_audit.created_at', '<', $windowStart)
                        ->where('prior_audit.created_at', '>=', $lookbackStart);

                    $self->applyTenantScope($sub, $tenants, 'prior_audit');
                });

            return $query;
        };

        return $this->rowSignal('unusual_ip', $factory, $sampleLimit, [
            'lookback_days' => $lookback,
        ], ['user_name', 'ip_address', 'created_at']);
    }

    /**
     * "Unusual time": window entries whose LOCAL hour falls inside the
     * configured quiet-hours range (wrap-around aware). `whereTime` binds the
     * HH:MM values through the grammar's time cast on every supported
     * driver; a malformed `from`/`to` disables the rule (fail-toward-off,
     * never "everything is unusual").
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>|null null when disabled or misconfigured
     */
    private function unusualTime(array $base, TenantContext $tenants, int $sampleLimit): ?array
    {
        if (! $this->ruleEnabled('unusual_time')) {
            return null;
        }

        $from = $this->timeOr(config('audit-trail.analytics.anomalies.unusual_time.from'), '22:00');
        $to = $this->timeOr(config('audit-trail.analytics.anomalies.unusual_time.to'), '06:00');

        if ($from === null || $to === null) {
            return null;
        }

        // Fresh-instance factory like the other rules: each rowSignal pass
        // gets an untouched builder, so the seam's default sort is applied
        // exactly once per pass.
        $self = $this;

        $factory = function () use ($base, $tenants, $from, $to, $self): Builder {
            $query = $self->widget($base, $tenants);

            if ($from === $to) {
                // Degenerate range: an exact minute, not "the whole day" — the
                // least-surprising reading, and it can never flag everything.
                $query->whereTime('created_at', '=', $from);
            } elseif ($from < $to) {
                $query->whereTime('created_at', '>=', $from)->whereTime('created_at', '<=', $to);
            } else {
                // Wrap-around (22:00–06:00): late OR early hours.
                $query->where(function (Builder $q) use ($from, $to): void {
                    $q->whereTime('created_at', '>=', $from)
                        ->orWhere(function (Builder $inner) use ($to): void {
                            $inner->whereTime('created_at', '<=', $to);
                        });
                });
            }

            return $query;
        };

        return $this->rowSignal('unusual_time', $factory, $sampleLimit, [
            'from' => $from,
            'to' => $to,
        ], ['user_name', 'ip_address', 'created_at']);
    }

    /**
     * "unusual number of changes" + bulk change detection
     * (bounded decision: one rule — the window IS the measurement period, so
     * "500 products in 1 minute" reads as a 1-day window with
     * threshold 500): authenticated actors with at least `threshold` entries
     * inside the window, each one a breakdown row with its exact count.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>|null null when the rule is disabled
     */
    private function unusualVolume(array $base, TenantContext $tenants, int $topN): ?array
    {
        if (! $this->ruleEnabled('unusual_volume')) {
            return null;
        }

        $threshold = $this->clampInt(
            config('audit-trail.analytics.anomalies.unusual_volume.threshold'),
            1,
            1_000_000,
            100,
        );

        $rows = $this->widget($base, $tenants)
            ->selectRaw('user_type, user_id, MAX(user_name) as user_name, COUNT(*) as total')
            ->whereNotNull('user_id')
            ->groupBy('user_type', 'user_id')
            ->havingRaw('COUNT(*) >= ?', [$threshold])
            ->reorder()
            ->orderByDesc('total')
            ->orderBy('user_id')
            ->limit($topN)
            ->get();

        $breakdown = [];

        foreach ($rows as $row) {
            $name = is_string($row['user_name'] ?? null) && $row['user_name'] !== '' ? $row['user_name'] : null;

            $breakdown[] = [
                'label' => $name ?? '#' . (string) $row['user_id'],
                'total' => (int) $row['total'],
            ];
        }

        return [
            'rule' => 'unusual_volume',
            'count' => array_sum(array_column($breakdown, 'total')),
            'breakdown' => $breakdown,
            'samples' => [],
            'params' => ['threshold' => $threshold],
        ];
    }

    /**
     * "unusual user behavior": window entries where an actor performed
     * an event on a model they were NOT seen performing it on during the
     * preceding `lookback_days` (first-seen actor + event + model triple).
     * Same aliased tenant-scoped subquery discipline as {@see self::unusualIp()}.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>|null null when the rule is disabled
     */
    private function unusualBehavior(array $base, TenantContext $tenants, int $sampleLimit): ?array
    {
        if (! $this->ruleEnabled('unusual_behavior')) {
            return null;
        }

        $lookback = $this->clampInt(
            config('audit-trail.analytics.anomalies.unusual_behavior.lookback_days'),
            1,
            self::MAX_LOOKBACK_DAYS,
            30,
        );
        $lookbackStart = $this->windowStart($base)->subDays($lookback);

        // Same rebinding-safe $self/factory discipline as unusualIp().
        $self = $this;
        $table = (new Audit())->getTable();
        $windowStart = $this->windowStart($base);

        $factory = function () use ($base, $tenants, $table, $lookbackStart, $windowStart, $self): Builder {
            $query = $self->widget($base, $tenants, 'outer_audit');

            $query->whereNotNull('user_id')
                ->whereNotExists(function ($sub) use ($table, $lookbackStart, $windowStart, $tenants, $self): void {
                    $sub->from($table . ' as prior_audit')
                        ->whereColumn('prior_audit.user_id', 'outer_audit.user_id')
                        ->whereColumn('prior_audit.user_type', 'outer_audit.user_type')
                        ->whereColumn('prior_audit.event', 'outer_audit.event')
                        ->whereColumn('prior_audit.auditable_type', 'outer_audit.auditable_type')
                        ->where('prior_audit.created_at', '<', $windowStart)
                        ->where('prior_audit.created_at', '>=', $lookbackStart);

                    $self->applyTenantScope($sub, $tenants, 'prior_audit');
                });

            return $query;
        };

        return $this->rowSignal('unusual_behavior', $factory, $sampleLimit, [
            'lookback_days' => $lookback,
        ], ['user_name', 'event', 'auditable_type', 'created_at']);
    }

    // ------------------------------------------------------------------
    // Shared signal/query plumbing
    // ------------------------------------------------------------------

    /**
     * Count + bounded samples for a row-matching rule. The count is a DB-side
     * aggregate; the samples are the first `sample_limit` matched rows reduced
     * to non-sensitive display columns (never old/new values — the signal
     * explains itself, the detail page owns the payload). The query arrives as
     * a factory because the count pass and the sample pass each need a FRESH
     * builder instance (the seam composes its filters once per pass).
     *
     * @param  callable(): Builder  $factory
     * @param  list<string>  $sampleColumns
     * @return array{rule: string, count: int, breakdown: list<array<string, mixed>>, samples: list<array<string, mixed>>, params: array<string, mixed>}
     */
    private function rowSignal(
        string $rule,
        callable $factory,
        int $sampleLimit,
        array $params,
        array $sampleColumns,
    ): array {
        $count = (int) $factory()->count();

        $samples = [];

        if ($count > 0) {
            $rows = $factory()->orderBy('created_at')->limit($sampleLimit)->get();

            foreach ($rows as $row) {
                $sample = [];

                foreach ($sampleColumns as $column) {
                    $value = $row->{$column} ?? null;

                    if ($column === 'created_at' && $value !== null) {
                        $value = (string) $value;
                    }

                    $sample[$column] = is_scalar($value) ? $value : null;
                }

                $samples[] = $sample;
            }
        }

        return [
            'rule' => $rule,
            'count' => $count,
            'breakdown' => [],
            'samples' => $samples,
            'params' => $params,
        ];
    }

    /**
     * One tenant-scoped, window-bounded widget query as the underlying
     * Eloquent builder. Filters are applied through the shared
     * {@see AuditLogQuery} seam (its own validation discipline), then the
     * tenant predicate composes exactly as on every other read surface
     * (the API-and-tenant decision), and {@see AuditLogQuery::toBase} hands out the
     * builder with everything applied; `$alias` supports the correlated
     * subqueries, which must reference the outer table by name.
     *
     * @param  array<string, mixed>  $base
     */
    private function widget(array $base, TenantContext $tenants, ?string $alias = null): Builder
    {
        $query = (new AuditLogQuery())->filters($base);
        $tenants->scope($query);

        $builder = $query->toBase();

        if ($alias !== null) {
            $builder->from((new Audit())->getTable() . ' as ' . $alias);
        }

        return $builder;
    }

    /**
     * The window start as a bound Carbon value (the resolved `date_from` at
     * 00:00:00 app timezone — identical to what the seam's date filter parsed).
     *
     * @param  array<string, mixed>  $base
     */
    private function windowStart(array $base): CarbonImmutable
    {
        return CarbonImmutable::parse($base['date_from'] . ' 00:00:00', config('app.timezone'));
    }

    /**
     * Replicate {@see AuditLogQuery::forTenant()} for an ALIased subquery
     * builder (the seam method cannot alias its columns). Same one rule:
     * `alias.column = current [OR alias.column IS NULL]` per
     * `tenant.include_null`; a no-op while tenancy is off. A null scope with
     * tenancy on is already denied upstream (AuditListRequest::authorize /
     * TenantContext::scope fail-closed), so this floor just skips rather than
     * widening.
     */
    private function applyTenantScope($query, TenantContext $tenants, string $alias): void
    {
        if (! $tenants->enabled()) {
            return;
        }

        $tenant = $tenants->resolveCurrent();

        if ($tenant === null) {
            return;
        }

        $column = $tenants->column();
        $includeNull = $tenants->includeNull();

        $query->where(function ($inner) use ($alias, $column, $tenant, $includeNull): void {
            $inner->where($alias . '.' . $column, $tenant);

            if ($includeNull) {
                $inner->orWhereNull($alias . '.' . $column);
            }
        });
    }

    /**
     * Validated filters (the seam's own vocabulary) minus `events`, plus
     * the resolved window bounds as seam date filters — so every widget query
     * reuses {@see AuditLogQuery}'s strict date parsing and tenant composition
     * instead of re-typing them.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function baseFilters(array $validated, string $from, string $to): array
    {
        $base = array_intersect_key($validated, array_flip(AuditLogQuery::FILTER_KEYS));
        unset($base['events'], $base['date_from'], $base['date_to']);

        return $base + ['date_from' => $from, 'date_to' => $to];
    }

    /**
     * Portable per-day grouping expression over `created_at` (the support decision —
     * no user input, one fixed expression per driver; the four supported
     * drivers are enumerated, unknown ones fall back to the SQL-standard
     * `DATE()` which MySQL/MariaDB also accept).
     */
    private function dayExpression(string $driver): string
    {
        return match ($driver) {
            'sqlite' => "strftime('%Y-%m-%d', created_at)",
            'pgsql' => "TO_CHAR(created_at, 'YYYY-MM-DD')",
            default => 'DATE(created_at)',
        };
    }

    /**
     * `analytics.failed_event_patterns`, normalized to non-empty strings.
     *
     * @return list<string>
     */
    private function failedEventPatterns(): array
    {
        $raw = config('audit-trail.analytics.failed_event_patterns', []);
        $patterns = [];

        foreach (is_array($raw) ? $raw : [] as $pattern) {
            if (is_scalar($pattern) && trim((string) $pattern) !== '') {
                $patterns[] = trim((string) $pattern);
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Translate the policy glob vocabulary to bound SQL predicates: a
     * wildcard-free pattern becomes a case-insensitive equality (LOWER on both
     * sides — SQLite `=` is case-sensitive for non-ASCII-folded text, the
     * caveat), a glob becomes LIKE with `%`/`_`/`\` escaped first and
     * `*`/`?` mapped to `%`/`_` (whole-name anchored by the glob compile in
     * the policy, and by LIKE's full-value match here).
     *
     * @param  list<string>  $patterns
     * @return list<array{0: string, 1: string}> [kind, value] with kind ∈ {exact, like}
     */
    private function failedEventSql(array $patterns): array
    {
        $conditions = [];

        foreach ($patterns as $pattern) {
            if (! str_contains($pattern, '*') && ! str_contains($pattern, '?')) {
                $conditions[] = ['exact', $pattern];

                continue;
            }

            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $pattern);
            $conditions[] = ['like', str_replace(['*', '?'], ['%', '_'], $escaped)];
        }

        return $conditions;
    }

    private function matchesAny(string $name, array $patterns, SensitiveFieldPolicy $policy): bool
    {
        foreach ($patterns as $pattern) {
            if ($policy->matches($name, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function ruleEnabled(string $rule): bool
    {
        return (bool) config('audit-trail.analytics.anomalies.' . $rule . '.enabled', false);
    }

    /**
     * Strict HH:MM validation; anything malformed yields null so the caller
     * fails toward "rule off" instead of guessing a range.
     */
    private function timeOr(mixed $value, string $fallback): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '') {
            $text = $fallback;
        }

        return preg_match(self::TIME_PATTERN, $text) === 1 ? $text : null;
    }

    private function dateOr(mixed $value): ?CarbonImmutable
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $text));

        // Strict calendar check (a bounded decision): an impossible day is
        // treated as absent rather than rolled over.
        return checkdate($month, $day, $year)
            ? CarbonImmutable::create($year, $month, $day, 0, 0, 0, config('app.timezone'))
            : null;
    }

    private function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
