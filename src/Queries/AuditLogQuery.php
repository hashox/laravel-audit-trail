<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Queries;

use Carbon\Carbon;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The single reusable read-side query seam for the audit dashboard
 * One class owns search,
 * filters, sorting and pagination, so the list page, the later export and
 * API surfaces ("respect current filters") share identical query
 * logic and both themes render their controls from {@see self::schema()}
 * instead of duplicating parameter semantics.
 *
 * Guarantees binding on this class:
 * - **Allowlists everywhere.** Sort keys resolve through {@see self::SORTS}
 * and only the columns named in {@see self::FILTER_KEYS} ever reach
 * a builder. Request payloads can contribute *bound values*, never SQL.
 * - **Driver portability (the support decision).** Only Eloquent/Query Builder
 * constructs are used — `whereJsonContains` for the changed-field
 * predicate (Laravel's per-driver JSON grammar), plain LIKE for substring
 * matching, never driver-specific JSON or raw SQL.
 * - **Bounded pagination.** Default size is
 * `dashboard.items_per_page` (25); the page number is clamped to
 * the result count so out-of-range pages are empty-but-successful, and
 * the total is counted with the filters applied.
 * - **Index alignment.** Date ranges hit `audit_created_at_index`,
 * user filters `audit_user_index`, model filters the
 * `auditable_type`+`auditable_id` prefix of `audit_auditable_index`,
 * event filters `audit_event_index`.
 *
 * Malformed values are *rejected* here (ValidationException, the same
 * exception class the FormRequest surfaces) — normalization belongs to
 * {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest}, which validates
 * before this class ever sees a payload; programmatic callers get the same
 * rejection behavior instead of silently-empty results.
 *
 * @internal Implementation detail (src/Queries/*); the stable
 * surface is the filter/sort/pagination *parameter vocabulary*
 * documented by {@see self::schema()}, which views and later
 * export and API layers consume.
 */
final class AuditLogQuery
{
    /**
     * Deterministic final tiebreaker for every sort: rows that
     * compare equal on the primary key still order identically on every
     * driver and every page request.
     */
    private const TIEBREAKER = 'id';

    /**
     * sort allowlist — public key => ordered [column, direction] pairs.
     * Keys are wire format; columns never leave this class.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const SORTS = [
        'newest' => [['created_at', 'desc'], [self::TIEBREAKER, 'desc']],
        'oldest' => [['created_at', 'asc'], [self::TIEBREAKER, 'asc']],
        'user' => [['user_name', 'asc'], [self::TIEBREAKER, 'desc']],
        'model' => [['auditable_type', 'asc'], [self::TIEBREAKER, 'desc']],
        'event' => [['event', 'asc'], [self::TIEBREAKER, 'desc']],
    ];

    /**
     * search targets — every column a free-text term may match
     * (changed field names via the JSON predicate in {@see self::search()}).
     *
     * @var list<string>
     */
    private const SEARCH_COLUMNS = [
        'user_name',
        'user_email',
        'auditable_type',
        'auditable_id',
        'ip_address',
        'url',
        'event',
    ];

    /**
     * filter vocabulary — the only keys {@see self::filters} accepts;
     * anything else in the payload is ignored, never SQL-visible.
     *
     * @var list<string>
     */
    public const FILTER_KEYS = [
        'date_from',
        'date_to',
        'user_id',
        'model',
        'events',
        'ip',
        'url',
        'field',
        'source',
        'guard',
    ];

    /**
     * Upper bound for a caller-supplied page size. names no config key
     * for it; bounds the result set, so the cap is a frozen
     * class constant — configurable only once grows a key for it.
     */
    public const MAX_PER_PAGE = 100;

    /** Accepted wire format for the date-range values. */
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    /** Conservative field-name shape for the changed-field predicate (JSON). */
    private const FIELD_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.]{0,63}$/';

    /** Class-name shape for the model filter (mirrors auditable_type usage). */
    private const MODEL_PATTERN = '/^(([A-Za-z0-9_]+\\\\)*[A-Za-z0-9_]+|[A-Za-z0-9_]+)$/';

    /** source option set (web/console/queue/api). */
    private const SOURCE_OPTIONS = ['web', 'console', 'queue', 'api'];

    /**
     * label => stored `source` column value (RequestSource
     * detection writes http/console/queue/system). "web" is the dashboard
     * word for an in-flight HTTP request; "api" is also stored as "http"
     * (the source column does not distinguish them — the `method`/`url`
     * columns do), so filtering source=api is identical to web. Bounded
     * decision: accept the documented vocabulary and translate, rather than
     * leaking the internal storage names into the wire format.
     */
    private const SOURCE_ALIASES = [
        'web' => 'http',
        'api' => 'http',
        'console' => 'console',
        'queue' => 'queue',
        'system' => 'system',
        'http' => 'http',
    ];

    private Builder $builder;

    /** @var array<string, mixed> normalized, pending filters */
    private array $pendingFilters = [];

    private string $sortKey = 'newest';

    private ?int $perPage = null;

    public function __construct()
    {
        $this->builder = Audit::query();
    }

    /**
     * The underlying Eloquent builder — read-only escape hatch for the
     * later export and API layers (they add their own bounds, e.g.
     * `export.max_rows`). Filters/sort already applied are visible;
     * pending filters must be applied first via {@see self::apply()}.
     */
    public function toBase(): Builder
    {
        $this->apply();

        return $this->builder;
    }

    /**
     * Total row count for the current predicate (bounded pagination math).
     */
    public function count(): int
    {
        return $this->apply()->toBase()->getCountForPagination();
    }

    // ------------------------------------------------------------------
    // Search
    // ------------------------------------------------------------------

    /**
     * Apply one free-text term across every target: user name, email,
     * model type, record id, IP, URL, event and changed field names. Terms
     * are bound parameters — LIKE metacharacters in user input are escaped
     * and matched literally, never as wildcards.
     */
    public function search(?string $term): static
    {
        $term = $term === null ? '' : trim($term);

        if ($term === '') {
            return $this;
        }

        $like = $this->escapeLike($term);

        $this->builder->where(function (\Illuminate\Database\Eloquent\Builder $query) use ($like, $term): void {
            foreach (self::SEARCH_COLUMNS as $column) {
                $query->orWhere($column, 'like', "%{$like}%");
            }

            // Changed-field search matches a value inside the JSON array;
            // whereJsonContains keeps that portable across all four
            // The supported drivers (exact element match, case-sensitive —
            // same semantics as the `field` filter).
            $query->orWhereJsonContains('changed_fields', $term);
        });

        return $this;
    }

    // ------------------------------------------------------------------
    // Record scope (model history)
    // ------------------------------------------------------------------

    /**
     * Scope the predicate to exactly one auditable record: the stored
     * `auditable_type` + `auditable_id` pair (the `auditable_type`+
     * `auditable_id` prefix of `audit_auditable_index`). This is the
     * model-history page's guard against the risk "history queries scan
     * unrelated records": both columns are ANDed onto the same builder that
     * search/filters/sort already compose on, so one record's history can
     * never widen to another record's rows.
     *
     * Applied directly to the builder (like {@see self::search()}), never as a
     * pending filter, so it composes with {@see self::paginate()} without
     * re-running {@see self::applySort()}. `$auditableType` is a resolved class
     * name the caller validated against the auditable allow-list (never raw
     * request text) and `$auditableId` is a bound value, so neither can inject
     * SQL — the same "bound values, never SQL" rule the filters follow.
     */
    public function forRecord(string $auditableType, string $auditableId): static
    {
        $this->builder->where('auditable_type', $auditableType)->where('auditable_id', $auditableId);

        return $this;
    }

    // ------------------------------------------------------------------
    // Actor scope (user activity)
    // ------------------------------------------------------------------

    /**
     * Scope the predicate to exactly one actor identity: the stored
     * `user_id` + `user_type` pair (the `user_id`+`user_type` columns
     * of `audit_user_index`), optionally narrowed to one
     * authentication guard. This is the user-activity page's guard against the
     * risk "identity ambiguity across guards": the user type is part of
     * the key, so equal numeric IDs belonging to different user models can
     * never merge into one activity page, and the optional guard keeps equal
     * IDs of the *same* model authenticated through different guards (web vs
     * admin) distinct.
     *
     * Applied directly to the builder (like {@see self::forRecord()}), never as
     * a pending filter, so it composes with {@see self::paginate()} without
     * re-running {@see self::applySort()}. `$userType` is a class name the
     * caller resolved through class_exists()/the morph map (never raw request
     * text) and `$userId`/`$guard` are bound values, so none can inject SQL —
     * the same "bound values, never SQL" rule the filters follow. A null
     * `$guard` leaves the guard column unconstrained (identities captured
     * before guard tracking keep matching).
     */
    public function forUser(string $userType, string $userId, ?string $guard = null): static
    {
        $this->builder->where('user_type', $userType)->where('user_id', $userId);

        if ($guard !== null && $guard !== '') {
            $this->builder->where('guard', $guard);
        }

        return $this;
    }

    // ------------------------------------------------------------------
    // Tenant scope (multi-tenancy, the API-and-tenant decision)
    // ------------------------------------------------------------------

    /**
     * Scope the predicate to one tenant: `WHERE ($column = $tenant [OR
     * $column IS NULL])` (`tenant_id`, the API-and-tenant decision "the one rule").
     * The optional `OR … IS NULL` arm re-admits pre-tenancy/null-tenant rows
     * only when the caller passes `$includeNull` (the API-and-tenant decision, default off —
     * a null-tenant row is not silently shown inside a tenant's history).
     *
     * This is the *only* isolation predicate in the package. It is applied
     * directly to the builder inside a nested group (like {@see self::forRecord()}
     * and {@see self::forUser()}), never as a pending filter, so it ANDs with
     * the search/filters/sort/record/actor composition and composes with
     * {@see self::paginate()} without re-running {@see self::applySort()}.
     * Deliberately NOT an Eloquent global scope (the API-and-tenant decision): the
     * tenant-agnostic privacy commands (prune/anonymize) and host code
     * keep their documented cross-cutting behavior, and the scoping stays
     * visible at one seam. Callers reach it through
     * {@see \Hashox\AuditTrail\Support\TenantContext::scope()}, which owns the
     * enabled/current-tenant/include_null decision — this method is the
     * mechanical predicate only.
     *
     * `$tenant` is a bound value and `$column` is identifier-validated by
     * TenantContext before it arrives, so neither can inject SQL — the same
     * "bound values, never SQL" rule the filters follow.
     */
    public function forTenant(string $tenant, bool $includeNull = false, string $column = 'tenant_id'): static
    {
        $this->builder->where(function ($query) use ($tenant, $includeNull, $column): void {
            $query->where($column, $tenant);

            if ($includeNull) {
                $query->orWhereNull($column);
            }
        });

        return $this;
    }

    // ------------------------------------------------------------------
    // Filters
    // ------------------------------------------------------------------

    /**
     * Queue validated filter values (keys per {@self::FILTER_KEYS}).
     * Unknown keys are ignored; malformed values throw ValidationException
     * from {@see self::apply()}, so no caller ever silently queries on a
     * broken predicate.
     *
     * @param  array<string, mixed>  $filters
     */
    public function filters(array $filters): static
    {
        foreach ($filters as $key => $value) {
            if (! in_array($key, self::FILTER_KEYS, true)) {
                continue;
            }

            $this->pendingFilters[$key] = $value;
        }

        return $this;
    }

    /**
     * Single-filter convenience (export/API predicates reuse the same
     * vocabulary as the dashboard).
     */
    public function filter(string $key, mixed $value): static
    {
        return $this->filters([$key => $value]);
    }

    // ------------------------------------------------------------------
    // Sorting
    // ------------------------------------------------------------------

    /**
     * @return list<string> the sort allowlist keys
     */
    public static function sortOptions(): array
    {
        return array_keys(self::SORTS);
    }

    /**
     * The timeline direction vocabulary: only these two
     * {@see self::SORTS} keys order by the `created_at` axis, so they are the
     * only orderings a timeline can render as a time axis. The other keys
     * (`user`/`model`/`event`) are valid list orderings but are NOT
     * chronological, which is why the timeline rejects them instead of
     * silently rendering a mislabeled axis (known risk "timezone ordering
     * appears incorrect" starts with a non-time ordering).
     *
     * @var list<string>
     */
    public const TIMELINE_DIRECTIONS = ['newest', 'oldest'];

    /**
     * Set the sort by public key. An unknown key is rejected — never
     * silently fallen back — so a typo cannot mask a broken dashboard link.
     */
    public function sort(?string $key): static
    {
        $key = ($key === null || $key === '') ? 'newest' : $key;

        if (! isset(self::SORTS[$key])) {
            throw $this->violation('sort', 'The sort option is not a supported ordering.');
        }

        $this->sortKey = $key;

        return $this;
    }

    /**
     * Order the predicate strictly chronologically ("show model
     * history as timeline"): `created_at` plus the deterministic
     * {@see self::TIEBREAKER}, newest-first or oldest-first. This is the
     * timeline's guarantee held at the query seam — a caller cannot reach
     * a timeline ordering that is not a time ordering, and same-second rows
     * still order identically on every driver and every page request.
     *
     * Like {@see self::sort()} it only sets the pending ordering, so it composes
     * with the search/filter/record/actor/tenant predicates already on the
     * builder and with {@see self::paginate} (bounds are unchanged —
     * a large history stays paginated, the timeline never loads it all). An
     * out-of-vocabulary direction is rejected rather than defaulted, matching
     * {@see self::sort()}'s discipline; the *leniency* decision (a non-date
     * list sort degrades to newest-first when the viewer switches to the
     * timeline) belongs to the caller, not to this seam.
     */
    public function chronological(string $direction = 'newest'): static
    {
        if (! in_array($direction, self::TIMELINE_DIRECTIONS, true)) {
            throw $this->violation('sort', 'The timeline direction must be newest or oldest.');
        }

        return $this->sort($direction);
    }

    // ------------------------------------------------------------------
    // Pagination
    // ------------------------------------------------------------------

    /**
     * Page size for `paginate()`; null keeps the configured default
     * (`dashboard.items_per_page`, 25 — /).
     */
    public function perPage(?int $perPage): static
    {
        if ($perPage !== null && ($perPage < 1 || $perPage > self::MAX_PER_PAGE)) {
            throw $this->violation('per_page', "The page size must be between 1 and {$this->maxPerPageText()}.");
        }

        $this->perPage = $perPage;

        return $this;
    }

    /**
     * Paginate the current predicate. Out-of-range pages are safe:
     * the page number is clamped to the last page with content, so page N+1
     * beyond the end renders page N, and an empty result set yields an
     * empty page 1 — both without errors and with the true total.
     */
    public function paginate(?int $page = null): LengthAwarePaginator
    {
        $perPage = $this->perPage ?? AuditConfig::fromRuntime()->itemsPerPage;
        $builder = $this->apply();

        $total = $builder->toBase()->getCountForPagination();
        $page = max(1, (int) ($page ?? 1));

        if ($total > 0) {
            $lastPage = (int) min(PHP_INT_MAX, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);
        }

        /** @var LengthAwarePaginator $paginator */
        $paginator = $builder->paginate($perPage, ['*'], 'page', $page);

        return $paginator;
    }

    // ------------------------------------------------------------------
    // Filter-definition schema (for both themes)
    // ------------------------------------------------------------------

    /**
     * The complete, validated filter/search/sort/pagination vocabulary as
     * plain data: dashboard themes (Tailwind and Bootstrap), the future
     * export form and API endpoints render controls and parse parameters
     * from this single definition — no theme re-encodes query logic.
     *
     * @return array{
     * search: array{param: string, label: string, fields: list<string>},
     * filters: list<array<string, mixed>>,
     * sorts: array{param: string, default: string, options: list<string>},
     * pagination: array{page_param: string, size_param: string, default_size: int, max_size: int}
     * }
     */
    public static function schema(): array
    {
        return [
            'search' => [
                'param' => 'search',
                'label' => 'Search',
                // coverage list, for placeholder/aria text.
                'fields' => ['user name', 'email', 'model type', 'record id', 'ip address', 'url', 'event', 'changed field'],
            ],
            'filters' => [
                ['key' => 'date_from', 'param' => 'date_from', 'label' => 'From date', 'type' => 'date', 'format' => 'Y-m-d'],
                ['key' => 'date_to', 'param' => 'date_to', 'label' => 'To date', 'type' => 'date', 'format' => 'Y-m-d'],
                ['key' => 'user_id', 'param' => 'user_id', 'label' => 'User', 'type' => 'number'],
                ['key' => 'model', 'param' => 'model', 'label' => 'Model', 'type' => 'text'],
                ['key' => 'events', 'param' => 'events', 'label' => 'Event', 'type' => 'multiselect', 'options' => ['created', 'updated', 'deleted']],
                ['key' => 'ip', 'param' => 'ip', 'label' => 'IP address', 'type' => 'text'],
                ['key' => 'url', 'param' => 'url', 'label' => 'URL', 'type' => 'text'],
                ['key' => 'field', 'param' => 'field', 'label' => 'Changed field', 'type' => 'text'],
                ['key' => 'source', 'param' => 'source', 'label' => 'Source', 'type' => 'select', 'options' => self::SOURCE_OPTIONS],
                ['key' => 'guard', 'param' => 'guard', 'label' => 'Guard', 'type' => 'text', 'optional' => true],
            ],
            'sorts' => [
                'param' => 'sort',
                'default' => 'newest',
                'options' => self::sortOptions(),
            ],
            'pagination' => [
                'page_param' => 'page',
                'size_param' => 'per_page',
                'default_size' => AuditConfig::fromRuntime()->itemsPerPage,
                'max_size' => self::MAX_PER_PAGE,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Resolve and apply every pending filter onto the builder. Rejections
     * happen here (not at `filters()` time) so the whole predicate fails
     * atomically and a partially-applied filter set can never be queried.
     */
    private function apply(): Builder
    {
        foreach ($this->pendingFilters as $key => $value) {
            $this->applyFilter((string) $key, $value);
        }

        $this->pendingFilters = [];

        $this->applySort();

        return $this->builder;
    }

    private function applyFilter(string $key, mixed $value): void
    {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        match ($key) {
            'date_from' => $this->builder->where('created_at', '>=', $this->date($key, 'from', $value, false)),
            'date_to' => $this->builder->where('created_at', '<=', $this->date($key, 'to', $value, true)),
            'user_id' => $this->builder->where('user_id', $this->userId($value)),
            'model' => $this->builder->where('auditable_type', $this->pattern($key, $value, self::MODEL_PATTERN, 'model class name')),
            'events' => $this->builder->whereIn('event', $this->events($value)),
            'ip' => $this->builder->where('ip_address', 'like', '%' . $this->escapeLike($this->text($key, $value, 45)) . '%'),
            'url' => $this->builder->where('url', 'like', '%' . $this->escapeLike($this->text($key, $value, 199)) . '%'),
            'field' => $this->builder->whereJsonContains('changed_fields', $this->pattern($key, $value, self::FIELD_PATTERN, 'field name')),
            'source' => $this->builder->where('source', $this->source($value)),
            'guard' => $this->builder->where('guard', $this->text($key, $value, 255)),
            default => null,
        };

        // Cross-field: an inverted range is a user error, not an empty page.
        if ($key === 'date_to') {
            $this->assertRangeOrder();
        }
    }

    private function applySort(): void
    {
        foreach (self::SORTS[$this->sortKey] as [$column, $direction]) {
            $this->builder->orderBy($column, $direction);
        }
    }

    /**
     * date range: `Y-m-d` only (the FormRequest enforces the same),
     * parsed in the app timezone exactly like Laravel's own
     * `whereBetweenDates` scope, so a `created_at` written by the capture
     * path compares consistently. `date_to` covers the whole day.
     */
    private function date(string $key, string $side, mixed $value, bool $endOfDay): Carbon
    {
        $date = is_scalar($value) ? (string) $value : '';

        if (preg_match(self::DATE_PATTERN, $date) !== 1) {
            throw $this->violation($key, 'The date must use the Y-m-d format.');
        }

        // Strict calendar check: an impossible day (2026-02-30, 2026-13-40)
        // is rejected rather than rolled over to the next month the way
        // strtotime()/DateTime::createFromFormat() would silently do.
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        if (! checkdate($month, $day, $year)) {
            throw $this->violation($key, 'The date is not a valid calendar date.');
        }

        $parsed = Carbon::create($year, $month, $day, 0, 0, 0, config('app.timezone'));

        return $endOfDay ? $parsed->endOfDay() : $parsed->startOfDay();
    }

    /**
     * Reject `date_to` before `date_from` once both sides are known.
     */
    private function assertRangeOrder(): void
    {
        $from = $this->pendingFilters['date_from'] ?? null;
        $to = $this->pendingFilters['date_to'] ?? null;

        if (! is_scalar($from) || ! is_scalar($to)) {
            return;
        }

        [$fromDate, $toDate] = [
            $this->date('date_from', 'from', $from, false),
            $this->date('date_to', 'to', $to, true),
        ];

        if ($toDate->lessThan($fromDate)) {
            throw $this->violation('date_to', 'The to date must be on or after the from date.');
        }
    }

    private function userId(mixed $value): int|string
    {
        if (is_int($value)) {
            return $value;
        }

        $text = is_scalar($value) ? (string) $value : '';

        if (preg_match('/^\d{1,20}$/', $text) !== 1) {
            throw $this->violation('user_id', 'The user must be identified by an integer id.');
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function events(mixed $value): array
    {
        $raw = is_array($value) ? $value : (is_scalar($value) ? explode(',', (string) $value) : []);

        $events = [];

        foreach ($raw as $event) {
            if (! is_scalar($event)) {
                throw $this->violation('events', 'Each event must be a plain name.');
            }

            $event = trim((string) $event);

            if ($event === '' || preg_match('/^[a-z][a-z0-9_]{0,49}$/i', $event) !== 1) {
                throw $this->violation('events', 'The event name is not supported.');
            }

            $events[] = $event;
        }

        if ($events === []) {
            throw $this->violation('events', 'The event filter needs at least one event.');
        }

        return array_values(array_unique($events));
    }

    /**
     * Translate the source vocabulary to the stored column value
     * (see {@see self::SOURCE_ALIASES}). An unknown source is rejected.
     */
    private function source(mixed $value): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if (! isset(self::SOURCE_ALIASES[$text])) {
            throw $this->violation('source', 'The source must be one of: web, console, queue, api.');
        }

        return self::SOURCE_ALIASES[$text];
    }

    private function pattern(string $key, mixed $value, string $pattern, string $label): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '' || preg_match($pattern, $text) !== 1) {
            throw $this->violation($key, "The {$label} is not a supported value.");
        }

        return $text;
    }

    /**
     * Free-text predicate value, length-floored to its column so a
     * substring can never exceed what the column could store anyway.
     */
    private function text(string $key, mixed $value, int $maxLength): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '') {
            return '';
        }

        if (strlen($text) > $maxLength) {
            throw $this->violation($key, "The value is longer than the stored {$maxLength}-character column.");
        }

        return $text;
    }

    /**
     * LIKE metacharacters in user input become literal characters. The
     * backslash escape is SQL-standard and emitted by Laravel's grammars for
     * all four supported drivers, so behavior is portable.
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    private function violation(string $key, string $message): ValidationException
    {
        return ValidationException::withMessages([$key => $message]);
    }

    private function maxPerPageText(): string
    {
        return (string) self::MAX_PER_PAGE;
    }
}
