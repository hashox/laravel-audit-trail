<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Requests;

use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The single validation/normalization authority for the audit list query
 * surface — consumed by the dashboard
 * `index` route now and by the export and API layers later ("respect
 * current filters" means literally the same parameter vocabulary).
 *
 * Division of labor ("rejected or normalized consistently"):
 * - **Normalized:** absent `sort` defaults to `newest`, absent `page` and
 * `per_page` default to 1 and `dashboard.items_per_page` (25).
 * - **Rejected with field errors:** unknown sort keys, non-`Y-m-d` or
 * calendar-invalid dates, inverted ranges, non-integer or out-of-bound
 * page values, and any filter value whose shape the query layer could
 * not apply safely. Nothing malformed ever reaches {@see AuditLogQuery}.
 *
 * Access is enforced before any query runs: login required
 * unless the relaxation pair (`requires_login=false` **and**
 * `allow_guest=true`, evaluated by the same conservative helper as the
 * routes middleware), plus the `audit-trail.view` gate through the
 * shared {@see AuditGate} seam (one decision path for
 * request, middleware and policy consumers; a Gate that is not registered
 * cannot lock a default install out, but is honored the moment it is).
 *
 * Extensible: the class is not `final` so the JSON API can
 * subclass it and reuse the *exact* filter vocabulary/validation while
 * overriding only the pagination bounds ({@see self::defaultPerPage()} /
 * {@see self::maxPerPage()}) and the guest-seam authorization. Filter parity
 * between web and API is therefore structural, never a re-typed rule list
 * (the API-and-tenant decision). Every overridable seam keeps its dashboard default here.
 *
 * @internal Concrete FormRequest (src/Http/Requests/* —
 * Internal); the stable surface is the parameter vocabulary of
 * {@see AuditLogQuery::schema()} it validates against.
 */
class AuditListRequest extends FormRequest
{
    /**
     * The session-carried list state vocabulary (owner decision 2026-12-12:
     * "without get method"): everything the dashboard remembers between
     * requests — the filters plus search, sort and page size. `page`
     * is deliberately absent (pagination never survives a filter apply),
     * and keys outside this set can never enter the session.
     */
    public const STATE_KEYS = [...AuditLogQuery::FILTER_KEYS, 'search', 'sort', 'per_page'];

    /**
     * The query-string keys the client actually sent, captured BEFORE
     * prepareForValidation() merges the normalized defaults into the input:
     * on a GET request {@see \Illuminate\Http\Request::merge()} writes into
     * the query bag, so afterwards `$request->query()` can no longer tell an
     * injected default (`sort=newest`, `per_page=…`) from a real wire
     * override — which would silently shadow the session-carried list state
     * on every clean GET (owner decision 2026-12-12).
     *
     * @var list<string>
     */
    private array $sentQueryKeys = [];

    /**
     * @return list<string>
     */
    public function sentQueryKeys(): array
    {
        return $this->sentQueryKeys;
    }

    /**
     * Gate (see class docblock); the permission half
     * delegates to the shared AuditGate seam so every dashboard surface
     * answers identically.
     */
    public function authorize(): bool
    {
        $config = AuditConfig::fromRuntime();

        if ($config->requiresAuthentication() && ! auth()->check()) {
            return false;
        }

        if (! app(AuditGate::class)->permits('view', auth()->user())) {
            return false;
        }

        // (the API-and-tenant decision): a null-scope caller on an isolated
        // deployment is denied here (403), fail-closed, rather than silently
        // shown null-tenant rows only. Off by default — while tenancy is
        // disabled hasReadableScope() is always true and this is a no-op.
        return app(TenantContext::class)->hasReadableScope();
    }

    /**
     * Absent pagination/sort inputs are normalized to their documented
     * defaults before validation, so rules never fire on missing keys and
     * downstream code never needs "was it provided" branching.
     */
    protected function prepareForValidation(): void
    {
        // Snapshot before any merge pollutes the query bag (see $sentQueryKeys).
        $this->sentQueryKeys = array_keys($this->query->all());

        $defaults = [
            'sort' => 'newest',
            'page' => '1',
            'per_page' => (string) $this->defaultPerPage(),
        ];

        $missing = array_diff_key($defaults, $this->all());

        if ($missing !== []) {
            $this->merge($missing);
        }

        // An HTML form submits every control, so untouched filters arrive as
        // empty strings / empty arrays rather than being absent. `sometimes`
        // rules would still run on those blanks and reject them (e.g. an
        // empty date_from fails date_format), which made it impossible to
        // filter by a single field. Blank therefore means "not provided":
        // drop those keys so partial filters validate and apply.
        $present = array_filter(
            $this->all(),
            static fn (mixed $value): bool => $value !== '' && $value !== null && $value !== [],
        );

        if (count($present) !== count($this->all())) {
            $this->replace($present);
        }
    }

    /**
     * The page size applied when the caller omits `per_page`. Dashboard
     * default is `dashboard.items_per_page` (25, /); the API
     * subclass overrides it to `api.pagination_limit` (the API-and-tenant decision).
     * Always clamped into `[1, maxPerPage()]` so the default can never exceed
     * the ceiling it is validated against.
     */
    protected function defaultPerPage(): int
    {
        return max(1, min(AuditConfig::fromRuntime()->itemsPerPage, $this->maxPerPage()));
    }

    /**
     * The hard `per_page` ceiling. Dashboard default is the frozen query-seam
     * constant {@see AuditLogQuery::MAX_PER_PAGE} (100); the API
     * subclass lowers it to `min(api.pagination_limit, MAX_PER_PAGE)` so the
     * cap can be reduced by config but never raised above the frozen constant
     * (the API-and-tenant decision).
     */
    protected function maxPerPage(): int
    {
        return AuditLogQuery::MAX_PER_PAGE;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // free text; bounded, never interpreted as SQL.
            'search' => ['sometimes', 'string', 'max:255'],

            // date range: strict wire format; calendar validity is
            // proven by the date_format rule itself (no strtotime fallback),
            // ordering by the after-check below.
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],

            // rest of the filter set.
            'user_id' => ['sometimes', 'integer', 'min:1', 'max:18446744073709551615'],
            'model' => ['sometimes', 'regex:/^(([A-Za-z0-9_]+\\\\)*[A-Za-z0-9_]+|[A-Za-z0-9_]+)$/'],
            'events' => ['sometimes', 'array', 'min:1', 'max:10'],
            'events.*' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,49}$/i'],
            'ip' => ['sometimes', 'string', 'max:45'],
            'url' => ['sometimes', 'string', 'max:199'],
            'field' => ['sometimes', 'string', 'regex:/^[A-Za-z_][A-Za-z0-9_.]{0,63}$/'],
            'source' => ['sometimes', 'string', 'in:web,console,queue,api,http,system'],
            'guard' => ['sometimes', 'string', 'max:255'],

            // allowlist — column names can never arrive via input.
            'sort' => ['required', 'string', 'in:'.implode(',', AuditLogQuery::sortOptions())],

            // bounded pagination. The ceiling is the
            // overridable seam so the API subclass lowers it (the API-and-tenant decision).
            'page' => ['required', 'integer', 'min:1'],
            'per_page' => ['required', 'integer', 'min:1', 'max:'.$this->maxPerPage()],
        ];
    }

    /**
     * Cross-field range check: an inverted range is rejected here and
     * in {@see AuditLogQuery} with the same message, so every caller surface
     * treats it identically. Registered as a validator after-hook.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $from = $this->input('date_from');
            $to = $this->input('date_to');

            if (is_string($from) && is_string($to) && strtotime($to) < strtotime($from)) {
                $validator->errors()->add('date_to', 'The to date must be on or after the from date.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date_from.date_format' => 'The from date must be a valid date in format Y-m-d.',
            'date_to.date_format' => 'The to date must be a valid date in format Y-m-d.',
            'sort.in' => 'The sort option must be one of: newest, oldest, user, model, event.',
            'per_page.max' => 'The page size may not exceed '.$this->maxPerPage().' records.',
        ];
    }

    /**
     * The validated filter set, ready for {@see AuditLogQuery::filters}.
     * Keys outside the filter vocabulary (search/sort/page/per_page) are
     * dropped so a passthrough can never smuggle parameters.
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return array_intersect_key($validated, array_flip(AuditLogQuery::FILTER_KEYS));
    }

    /**
     * Build the fully-applied query from an explicit state array — the
     * session-carried list state (owner decision 2026-12-12) or any other
     * already-validated vocabulary map. {@see self::auditQuery()} delegates
     * here, so tenant scoping and the per_page seam stay single-sourced.
     *
     * @param  array<string, mixed>  $state
     */
    public function auditQueryForState(array $state): AuditLogQuery
    {
        $query = new AuditLogQuery();
        $query->search(is_scalar($state['search'] ?? null) ? (string) $state['search'] : null);
        $query->filters(array_intersect_key($state, array_flip(AuditLogQuery::FILTER_KEYS)));
        $query->sort((string) ($state['sort'] ?? 'newest'));

        // (the API-and-tenant decision): compose the tenant isolation predicate on the
        // shared seam, so the list, model-history, user-activity and export
        // surfaces all inherit it structurally and none can forget it (the
        // feature's "a missed query path leaks another tenant's history" risk).
        // A no-op while tenancy is disabled; a null-scope caller while enabled
        // fails closed here too, covering any consumer that reaches the query
        // without the authorize() gate above.
        app(TenantContext::class)->scope($query);

        return $query->perPage(max(1, min(
            (int) ($state['per_page'] ?? $this->defaultPerPage()),
            $this->maxPerPage(),
        )));
    }

    /**
     * Build the fully-applied query from this validated request — the one
     * line every controller/export surface shares (reuse).
     *
     * Named `auditQuery()`, never `query()`, to avoid shadowing
     * {@see \Illuminate\Http\Request::query()} (the query-input bag accessor
     * the whole framework relies on).
     */
    public function auditQuery(): AuditLogQuery
    {
        return $this->auditQueryForState($this->validated());
    }
}
