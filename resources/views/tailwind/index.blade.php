{{--
    Tailwind list page — PROTOTYPE PARITY (owner decision 2026-12-12,
    supersedes the pass-3 at-* skin and re-amends presentation):
    this page reproduces ui/ui-tailwind.html element-for-element — sticky
    blur toolbar with dropdown pills, rounded-2xl card, uppercase micro
    header row, avatar actor stacks, dot badges, mono field chips, stacked
    Source & IP, relative+absolute When, accent-outline View details,
    in-card footer strip with results + pager, md:hidden card variant and
    the prototype empty state.

    Server data only: rows come from the seam through
    AuditLogController::index() (already validated, filtered, sorted and
    paginated), the control vocabulary comes from AuditLogQuery::schema()
    (a theme never re-encodes query logic) and every value is
    rendered through AuditPresenter + {{ }} escaping.

    Deviations from the prototype, all deliberate:
    - Alpine.js is NOT shipped: its dropdown pills are <details>/<summary>
      and its x-model filters are real GET-form inputs, so no-JS
      filtering survives and every value round-trips through the schema.
    - The "table" is a semantic <table> (caption, scope, aria-sort) styled
      with the prototype's grid proportions via colgroup — same pixels,
      real table semantics.
    - The detail drawer stays a real link to the detail page (the drawer is
      a later increment; data contract unchanged: every datum reachable).
    - A Rollback control joins View details in the actions cell and in the
      mobile card, for entries the restore action can actually undo — an
      owner addition to the prototype set (2026-12-12), rendered only while
      `restore.enabled`, its route and the AuditGate ability all hold.

    A follow-up owner pass (2026-12-12) settled the desktop columns on the prototype
    set ACTOR / EVENT / MODEL / CHANGED FIELDS / SOURCE & IP / WHEN /
    details; the mobile card carries actor, event, model + record id, when,
    source + IP and changed fields; audit-row ID and request URL ride the
    detail page. No datum is lost.
--}}
@php
    use Hashox\AuditTrail\Actions\RestoreAuditVersion;
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditGate;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';

    /*
     * Package views link through the configured route name prefix.
     * With `register_routes = false` the host owns the URIs and mounts the
     * controller actions on its own routes, so the names may
     * be absent: the list URL then degrades to the current request (a host
     * route rendering this view *is* its list page) and record links to the
     * configured dashboard path, so the page still renders instead of
     * throwing. A host that needs different links publishes the views.
     */
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');
    $url = static function (string $name, array $params = []) use ($prefix, $basePath): string {
        $routeName = $prefix . '.' . $name;

        if (Route::has($routeName)) {
            return route($routeName, $params);
        }

        return match ($name) {
            'index' => app('url')->current(),
            'filters' => app('url')->current(),
            'diff' => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0') . '/diff',
            default => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0'),
        };
    };
    $indexUrl = $url('index');

    /*
     * Filter transport (owner decision 2026-12-12, "without get method").
     *
     * Default: the form POSTs to <prefix>.filters and the controller redirects
     * (PRG) back to the clean index URL, so filter params never enter the
     * address bar. A guest under the read-only floor instead gets
     * the GET form back: every POST is a generic 403 for them
     * (ValidateGuestAccess) and they may hold no written state, so the query
     * string is their only transport.
     *
     * `$filterCarry` carries the parameters such a visitor arrived with that
     * are not filters themselves — above all their own `access_token` — since a
     * form submission replaces the query string wholesale. The controller only
     * ever puts values the client presented in the query there; a
     * header-presented token is never reflected into markup.
     *
     * With register_routes = false the host owns the URIs and both targets
     * degrade to the current URL (a host mounting index should mount
     * storeFilters on the same path).
     */
    $filterMethod = ($filterMethod ?? 'post') === 'get' ? 'get' : 'post';
    $filterCarry = array_filter(is_array($filterCarry ?? null) ? $filterCarry : [], 'is_scalar');
    $filterAction = $filterMethod === 'post' ? $url('filters') : $indexUrl;
    // Where every Clear control points on the GET transport: the bare list URL
    // plus the carry, i.e. with no filter parameter at all.
    $clearUrl = $filterCarry === [] ? $indexUrl : $indexUrl . '?' . http_build_query($filterCarry);

    // `$errors` is only shared by the session-backed web stack, and the web
    // stack shares a ViewErrorBag rather than a MessageBag; the views stay
    // renderable without it (error reporting must not be a fatal).
    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };
    $fieldError = static fn (string $key): ?string => ($errorBag->has($key) ? $errorBag->first($key) : null);

    // Label per schema filter key — the schema carries English
    // descriptions for API/export consumers, views always translate.
    $filterLabels = [
        'date_from' => 'from_date',
        'date_to' => 'to_date',
        'user_id' => 'user',
        'model' => 'model',
        'events' => 'event',
        'ip' => 'ip_address',
        'url' => 'url',
        'field' => 'changed_fields',
        'source' => 'source',
        'guard' => 'guard',
    ];

    $sortLabels = [
        'newest' => 'sort_newest',
        'oldest' => 'sort_oldest',
        'user' => 'sort_user',
        'model' => 'sort_model',
        'event' => 'sort_event',
    ];

    // Which column the active ordering belongs, for aria-sort.
    $sortedColumn = ['newest' => 'date', 'oldest' => 'date', 'user' => 'user', 'model' => 'model', 'event' => 'action'];
    $sortedDirection = $sort === 'newest' ? 'descending' : 'ascending';

    $inputTypes = ['date' => 'date', 'number' => 'number', 'text' => 'text'];

    /*
     * Badge vocabulary — prototype eventStyle map verbatim: hue +
     * leading dot + translated text, so the event type is never
     * distinguishable by color alone.
     *
     * @return array{badge: string, dot: string, label: string}
     */
    $eventBadge = static function (?string $event): array {
        $known = [
            'created' => ['badge' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-400', 'dot' => 'bg-emerald-500'],
            'updated' => ['badge' => 'bg-accent/10 text-accent', 'dot' => 'bg-accent'],
            'deleted' => ['badge' => 'bg-red-50 text-red-600 dark:bg-red-500/10 dark:text-red-400', 'dot' => 'bg-red-500'],
            'restored' => ['badge' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/10 dark:text-sky-400', 'dot' => 'bg-sky-500'],
        ];

        if ($event !== null && isset($known[$event])) {
            return $known[$event] + ['label' => (string) trans('audit-trail::messages.' . $event)];
        }

        return [
            'badge' => 'bg-gray-100 text-gray-600 dark:bg-night-elev dark:text-gray-300',
            'dot' => 'bg-gray-400',
            'label' => (string) ($event ?? trans('audit-trail::messages.unknown')),
        ];
    };

    /*
     * An absent actor is labelled System or Guest according to the
     * request source; a stored user id without a name degrades to Unknown
     * instead of an empty cell.
     */
    $actorLabel = static function (Audit $audit): string {
        if ($audit->user_name !== null && $audit->user_name !== '') {
            return (string) $audit->user_name;
        }

        if ($audit->user_id !== null) {
            return (string) trans('audit-trail::messages.unknown');
        }

        return in_array($audit->source, ['console', 'queue', 'system'], true)
            ? (string) trans('audit-trail::messages.system')
            : (string) trans('audit-trail::messages.guest');
    };

    // Decorative initials avatar (aria-hidden in markup, the name is adjacent).
    $initials = static function (string $name): string {
        $letters = preg_replace('/\PL/u', '', mb_convert_case($name, MB_CASE_TITLE, 'UTF-8')) ?? '';

        return $letters === '' ? '—' : mb_substr($letters, 0, 2);
    };

    // Prototype sourceIcon() map: FontAwesome glyph per request source.
    $sourceIcon = static fn (?string $source): string => match ((string) $source) {
        'web', 'http' => 'fa-solid fa-globe',
        'api' => 'fa-solid fa-plug',
        'console' => 'fa-solid fa-terminal',
        'queue' => 'fa-solid fa-bolt',
        default => 'fa-solid fa-circle',
    };

    $rows = $paginator->items();
    $total = $paginator->total();
    $current = $paginator->currentPage();

    /*
     * Rollback affordance (owner decision 2026-12-12, "please add rollback
     * option button(do not use create or if delete is not soft delete no
     * need)"). Which entries may be rolled back is decided by the write
     * action's own probe, never restated in markup, so a row never offers a
     * rollback RestoreAuditVersion would refuse. It decides BOTH rollback
     * shapes with the write path's own predicates: a `deleted` entry is offered
     * just while its subject uses SoftDeletes, the row is still trashed and the
     * captured trash timestamp still matches; an `updated` entry is offered as an
     * undo (owner decision 2026-12-12, "Undo = revert to previous values") only
     * when restorableFields() finds a field captured on both sides and
     * undoBaselineMismatch() confirms the row still holds this entry's
     * post-change baseline — so only the latest, still-applied update is
     * advertised, never a doomed control and never a valid one hidden.
     * `created` entries are never offered.
     *
     * The control is a link into the detail page's rollback panel
     * (#at-restore), not a second POST form: keeps exactly one
     * confirm-phrase surface. Being a safe-method link it also leaves the
     * Read-only guest floor untouched — a guest never reaches this
     * branch at all, since AuditGate denies them the `restore` ability.
     *
     * Cost: one narrow query per distinct subject type on the page — a deleted
     * read selects the key and the trash column, an updated read the key and the
     * union of restorable columns — and only while restore is enabled, its route
     * is registered and the AuditGate ability passes; otherwise nothing is read.
     */
    $rollback = [];

    if (
        (bool) config('audit-trail.restore.enabled', false)
        && Route::has($prefix . '.restore')
        && app(AuditGate::class)->permits('restore', auth()->user())
    ) {
        $rollback = RestoreAuditVersion::rollbackableIds($rows);
    }

    // Page-size options: the documented steps, capped by schema max_size,
    // plus whatever size is actually in effect.
    $perPageOptions = array_values(array_unique(array_filter(
        [$perPage, 10, 25, 50, 100],
        static fn (int $size): bool => $size >= 1 && $size <= (int) ($schema['pagination']['max_size'] ?? 100),
    )));
    sort($perPageOptions);

    /*
     * Windowed page numbers: first, last and ±2 around the current
     * page, with gaps rendered as a non-interactive ellipsis.
     *
     * @return list<int|string>
     */
    $pageWindow = static function (int $current, int $last, int $window = 2): array {
        if ($last <= 1) {
            return [];
        }

        $visible = [];
        $out = [];

        for ($page = 1; $page <= $last; $page++) {
            if ($page === 1 || $page === $last || abs($page - $current) <= $window) {
                if ($out !== [] && $page - end($visible) > 1) {
                    $out[] = 'gap';
                }

                $visible[] = $page;
                $out[] = $page;
            }
        }

        return $out;
    };

    // Every pager link keeps the active search/filter/sort parameters.
    $paginator->withQueryString();

    /*
     * Prototype-parity toolbar: Event and Source ride the main row as
     * dropdown pills; every other filter — model included (owner pass 3:
     * "no need model input filter") — collapses into the More-filters
     * popover with Apply/Clear and the page-size select.
     */
    $rowFilterKeys = ['events', 'source'];

    // Prototype sequence minus the retired Model pill: the row pills are
    // pulled into this order regardless of the schema's order.
    $rowFilters = [];
    foreach ($rowFilterKeys as $rowKey) {
        foreach ($schema['filters'] as $candidate) {
            if ((string) $candidate['key'] === $rowKey) {
                $rowFilters[] = $candidate;
                break;
            }
        }
    }

    // Shared control surfaces (prototype markup, repeated per pill/field).
    $pillClasses = 'toolbar-btn list-none cursor-pointer select-none [&::-webkit-details-marker]:hidden';
    $panelClasses = 'absolute left-0 mt-2 rounded-xl border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev shadow-xl py-1 z-40';
    $fieldClasses = 'w-full rounded-lg border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev px-3 py-2 text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/30 transition';

    /*
     * Prototype parity: the toolbar reset link only renders while some
     * filter/search parameter is active (the prototype's x-show anyFilter)
     * and the search field grows an x-mark reset — both computed
     * server-side so the no-JS document behaves identically.
     */
    $anyFilter = false;
    foreach ($filters as $filterValue) {
        if (is_array($filterValue) ? $filterValue !== [] : ((string) $filterValue) !== '') {
            $anyFilter = true;
            break;
        }
    }
@endphp

@extends('audit-trail::tailwind.layouts.app')

{{-- Prototype parity: the export control lives in the shared header bar's
     action slot (right of the title, left of the dark-mode toggle). --}}
@section('audit-trail.header-actions')
    <x-audit-trail::export-form theme="tailwind" :total="$total" :state="$filters + ['sort' => $sort]" />
@endsection

{{-- ============ STICKY FILTER TOOLBAR (full-bleed band) ============ --}}
@section('audit-trail.toolbar')
    <div class="sticky top-0 z-30 border-b border-gray-200/80 dark:border-night-line bg-white/85 dark:bg-night/85 backdrop-blur transition-colors">
        <div class="max-w-[1400px] mx-auto px-4 md:px-8 py-3">
            <h2 id="at-filters-heading" class="sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

            {{-- One form (owner decision 2026-12-12: filter
                 state rides the session, not the URL) — no JavaScript required,
                 fully keyboard usable. Selects/search auto-submit as a
                 progressive enhancement; the Apply button remains the no-JS
                 path. The POST transport redirects (PRG) to the clean index
                 URL; the read-only-guest GET transport answers on the list URL
                 itself. --}}
            <form method="{{ $filterMethod }}" action="{{ $filterAction }}" id="at-filter-form" aria-labelledby="at-filters-heading"
                  aria-label="{{ trans('audit-trail::messages.filter_form') }}"
                  class="flex flex-wrap items-center gap-2">
                @if ($filterMethod === 'post')
                    @csrf
                @endif
                @foreach ($filterCarry as $carryName => $carryValue)
                    <input type="hidden" name="{{ $carryName }}" value="{{ $carryValue }}">
                @endforeach
                {{-- Search --}}
                <div class="relative order-first w-full md:order-none md:w-72 md:ml-auto">
                    <label class="sr-only" for="at-input-search">{{ trans('audit-trail::messages.search') }}</label>
                    <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm" aria-hidden="true"></i>
                    <input id="at-input-search" type="text" data-at-live
                           name="{{ $schema['search']['param'] }}" maxlength="255"
                           value="{{ $filters['search'] ?? '' }}"
                           placeholder="{{ trans('audit-trail::messages.search_placeholder') }}"
                           class="w-full rounded-lg border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev pl-9 pr-8 py-2 text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/30 placeholder:text-gray-400 transition">
                    @if ((string) ($filters['search'] ?? '') !== '')
                        {{-- Prototype x-mark reset; a real submit control so it
                             works with JavaScript off as well — it posts the
                             form with at_clear_search, and storeFilters drops
                             only the search term from the session state. --}}
                        <button type="submit" name="at_clear_search" value="1"
                                class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-ink dark:hover:text-white bg-transparent border-0 p-0 cursor-pointer"
                                aria-label="{{ trans('audit-trail::messages.clear_search') }}">
                            <i class="fa-solid fa-xmark text-xs" aria-hidden="true"></i>
                        </button>
                    @endif
                </div>

                @foreach ($rowFilters as $filter)
                    @php
                        $key = (string) $filter['key'];
                        $label = (string) trans('audit-trail::messages.' . ($filterLabels[$key] ?? $key));
                        $fieldId = 'at-input-' . $key;
                        $value = $filters[$key] ?? null;
                        $error = $fieldError($key);
                    @endphp

                    @if ($key === 'events')
                        {{-- Event multi-select as a prototype dropdown pill —
                             still real checkboxes inside, so the no-JS submit
                             and frozen hook contracts hold. --}}
                        <details class="relative">
                            <summary class="{{ $pillClasses }}">
                                <span class="text-gray-400 dark:text-gray-500">{{ $label }}:</span>
                                <span class="font-semibold capitalize">{{ ($value === null || $value === []) ? trans('audit-trail::messages.all') : implode(', ', $value) }}</span>
                                <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                            </summary>
                            <div class="{{ $panelClasses }} w-40">
                                <fieldset class="border-0 p-0 m-0 min-w-0"
                                        @if($error !== null) aria-describedby="{{ $fieldId }}-error" @endif>
                                    <legend class="sr-only">{{ $label }}</legend>
                                    @foreach ($filter['options'] as $option)
                                        <label class="flex items-center justify-between gap-2 px-3 py-2 text-sm capitalize cursor-pointer hover:bg-gray-50 dark:hover:bg-night-hover{{ is_array($value) && in_array($option, $value, true) ? ' text-accent font-semibold' : '' }}"
                                               for="{{ $fieldId }}-{{ $option }}">
                                            <span>{{ (string) trans('audit-trail::messages.' . $option) }}</span>
                                            <input id="{{ $fieldId }}-{{ $option }}" type="checkbox" name="{{ $filter['param'] }}[]" value="{{ $option }}"
                                                   class="accent-accent"
                                                   @checked(is_array($value) && in_array($option, $value, true))>
                                        </label>
                                    @endforeach
                                    @if ($error !== null)
                                        <p class="at-field-error px-3 py-1 text-xs text-red-600 dark:text-red-400" id="{{ $fieldId }}-error">{{ $error }}</p>
                                    @endif
                                </fieldset>
                            </div>
                        </details>
                    @elseif ($key === 'source')
                        {{-- Source pill: Event-style dropdown panel carrying
                             real radios (single select), so the no-JS GET
                             form and the schema param contract hold. --}}
                        <details class="relative">
                            <summary class="{{ $pillClasses }}">
                                <span class="text-gray-400 dark:text-gray-500">{{ $label }}:</span>
                                <span class="font-semibold capitalize">{{ ((string) ($value ?? '')) === '' ? trans('audit-trail::messages.all') : (string) $value }}</span>
                                <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                            </summary>
                            <div class="{{ $panelClasses }} w-36">
                                <fieldset class="border-0 p-0 m-0 min-w-0"
                                        @if($error !== null) aria-describedby="{{ $fieldId }}-error" @endif>
                                    <legend class="sr-only">{{ $label }}</legend>
                                    <label class="flex items-center justify-between gap-2 px-3 py-2 text-sm capitalize cursor-pointer hover:bg-gray-50 dark:hover:bg-night-hover{{ ((string) ($value ?? '')) === '' ? ' text-accent font-semibold' : '' }}"
                                           for="{{ $fieldId }}-all">
                                        <span>{{ (string) trans('audit-trail::messages.all') }}</span>
                                        <input id="{{ $fieldId }}-all" type="radio" name="{{ $filter['param'] }}" value=""
                                               class="accent-accent"
                                               @checked(((string) ($value ?? '')) === '')>
                                    </label>
                                    @foreach ($filter['options'] as $option)
                                        <label class="flex items-center justify-between gap-2 px-3 py-2 text-sm capitalize cursor-pointer hover:bg-gray-50 dark:hover:bg-night-hover{{ (string) $value === (string) $option ? ' text-accent font-semibold' : '' }}"
                                               for="{{ $fieldId }}-{{ $option }}">
                                            <span>{{ $option }}</span>
                                            <input id="{{ $fieldId }}-{{ $option }}" type="radio" name="{{ $filter['param'] }}" value="{{ $option }}"
                                                   class="accent-accent"
                                                   @checked((string) $value === (string) $option)>
                                        </label>
                                    @endforeach
                                    @if ($error !== null)
                                        <p class="at-field-error px-3 py-1 text-xs text-red-600 dark:text-red-400" id="{{ $fieldId }}-error">{{ $error }}</p>
                                    @endif
                                </fieldset>
                            </div>
                        </details>
                    @else
                        {{-- Fallback for any future select-typed row filter. --}}
                        <div class="toolbar-btn">
                            <label class="text-gray-400 dark:text-gray-500" for="{{ $fieldId }}">{{ $label }}:</label>
                            <select class="bg-transparent border-0 outline-none text-sm font-semibold capitalize appearance-none cursor-pointer pr-1"
                                    id="{{ $fieldId }}" name="{{ $filter['param'] }}" data-at-autosubmit>
                                <option value="">{{ trans('audit-trail::messages.all') }}</option>
                                @foreach ($filter['options'] as $option)
                                    <option value="{{ $option }}" @selected((string) $value === (string) $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                            <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                            @if ($error !== null)
                                <span class="at-field-error sr-only" id="{{ $fieldId }}-error">{{ $error }}</span>
                            @endif
                        </div>
                    @endif
                @endforeach

                {{-- Clear filters — prototype parity: renders only while a
                     filter/search parameter is active (x-show anyFilter).
                     On the POST transport this is a submit control
                     (at_action=clear) so the session state resets too — a
                     plain link to the clean URL would no longer clear
                     anything. A read-only guest has no session state, so
                     their Clear is the link. --}}
                @if ($anyFilter)
                    @if ($filterMethod === 'post')
                        <button type="submit" name="at_action" value="clear"
                                class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-semibold text-accent hover:bg-accent/10 transition-colors bg-transparent border-0 cursor-pointer">
                            <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i> {{ trans('audit-trail::messages.clear') }}
                        </button>
                    @else
                        <a href="{{ $clearUrl }}"
                           class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-semibold text-accent hover:bg-accent/10 transition-colors">
                            <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i> {{ trans('audit-trail::messages.clear') }}
                        </a>
                    @endif
                @endif

                {{-- Sort pill — same dropdown-panel pattern as Event and
                     Source (owner pass 4): real radios in a labelled
                     fieldset, live submit on change, native <details>
                     keeps it operable with JS off. --}}
                <details class="relative">
                    <summary class="{{ $pillClasses }}">
                        <span class="text-gray-400 dark:text-gray-500">{{ trans('audit-trail::messages.sort_by') }}:</span>
                        <span class="font-semibold">{{ (string) trans('audit-trail::messages.' . ($sortLabels[$sort] ?? $sort)) }}</span>
                        <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                    </summary>
                    <div class="{{ $panelClasses }} w-40">
                        <fieldset class="border-0 p-0 m-0 min-w-0">
                            <legend class="sr-only">{{ trans('audit-trail::messages.sort_by') }}</legend>
                            @foreach ($schema['sorts']['options'] as $option)
                                <label class="flex items-center justify-between gap-2 px-3 py-2 text-sm cursor-pointer hover:bg-gray-50 dark:hover:bg-night-hover{{ $sort === $option ? ' text-accent font-semibold' : '' }}"
                                       for="at-input-sort-{{ $option }}">
                                    <span>{{ (string) trans('audit-trail::messages.' . ($sortLabels[$option] ?? $option)) }}</span>
                                    <input id="at-input-sort-{{ $option }}" type="radio" name="{{ $schema['sorts']['param'] }}" value="{{ $option }}"
                                           class="accent-accent"
                                           @checked($sort === $option)>
                                </label>
                            @endforeach
                        </fieldset>
                    </div>
                </details>

                {{-- Long-tail filters collapse so a one-field filter is one
                     control, not a full form (owner-approved toolbar UX).
                     Apply/Clear live in the popover: the row stays
                     prototype-clean while no-JS submit still works. --}}
                <details class="relative">
                    <summary class="{{ $pillClasses }}">
                        <i class="fa-solid fa-sliders text-xs text-gray-400" aria-hidden="true"></i>
                        <span class="font-semibold">{{ trans('audit-trail::messages.more_filters') }}</span>
                        <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                    </summary>
                    <div class="absolute right-0 mt-2 w-[22rem] max-w-[calc(100vw-2rem)] rounded-xl border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev shadow-xl p-4 z-40">
                        <div class="grid grid-cols-2 gap-3">
                            @foreach ($schema['filters'] as $filter)
                                @continue(in_array((string) $filter['key'], $rowFilterKeys, true))
                                @php
                                    $key = (string) $filter['key'];
                                    $label = (string) trans('audit-trail::messages.' . ($filterLabels[$key] ?? $key));
                                    $fieldId = 'at-input-' . $key;
                                    $value = $filters[$key] ?? null;
                                    $error = $fieldError($key);
                                @endphp

                                <div>
                                    <label class="label" for="{{ $fieldId }}">{{ $label }}</label>
                                    @if (($filter['type'] ?? 'text') === 'select')
                                        <select class="{{ $fieldClasses }}" id="{{ $fieldId }}" name="{{ $filter['param'] }}">
                                            <option value="">{{ trans('audit-trail::messages.all') }}</option>
                                            @foreach ($filter['options'] as $option)
                                                <option value="{{ $option }}" @selected((string) $value === (string) $option)>{{ $option }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <input class="{{ $fieldClasses }}" id="{{ $fieldId }}"
                                               type="{{ $inputTypes[$filter['type'] ?? 'text'] ?? 'text' }}"
                                               name="{{ $filter['param'] }}"
                                               value="{{ is_scalar($value) ? (string) $value : '' }}"
                                               @if($key === 'user_id') min="1" @endif
                                               @if($key === 'ip') maxlength="45" @elseif($key === 'url') maxlength="199" @endif
                                               @if($error !== null) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
                                    @endif
                                    @if ($error !== null)
                                        <p class="at-field-error mt-1 text-xs text-red-600 dark:text-red-400" id="{{ $fieldId }}-error">{{ $error }}</p>
                                    @endif
                                </div>
                            @endforeach

                            <div>
                                <label class="label" for="at-input-per-page">{{ trans('audit-trail::messages.per_page') }}</label>
                                <select class="{{ $fieldClasses }}" id="at-input-per-page" name="{{ $schema['pagination']['size_param'] }}">
                                    @foreach ($perPageOptions as $size)
                                        <option value="{{ $size }}" @selected($perPage === (int) $size)>{{ $size }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="mt-4 flex items-center justify-end gap-2">
                            @if ($filterMethod === 'post')
                                <button type="submit" name="at_action" value="clear"
                                        class="inline-flex items-center rounded-lg border border-gray-200 dark:border-night-line px-3 py-2 text-sm font-semibold hover:bg-gray-50 dark:hover:bg-night-hover transition-colors bg-transparent cursor-pointer">{{ trans('audit-trail::messages.clear_filters') }}</button>
                            @else
                                <a href="{{ $clearUrl }}"
                                   class="inline-flex items-center rounded-lg border border-gray-200 dark:border-night-line px-3 py-2 text-sm font-semibold hover:bg-gray-50 dark:hover:bg-night-hover transition-colors">{{ trans('audit-trail::messages.clear_filters') }}</a>
                            @endif
                            <button class="inline-flex items-center rounded-lg bg-accent hover:bg-accent-hover text-white px-4 py-2 text-sm font-semibold shadow-sm shadow-accent/30 transition-colors"
                                    type="submit">{{ trans('audit-trail::messages.apply') }}</button>
                        </div>
                    </div>
                </details>

                {{-- Refresh --}}
                <a class="w-9 h-9 rounded-lg border border-gray-200 dark:border-night-line flex items-center justify-center text-gray-500 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-night-hover transition-colors"
                   href="{{ request()->fullUrl() }}"
                   aria-label="{{ trans('audit-trail::messages.refresh') }}">
                    <i class="fa-solid fa-rotate-right text-sm" aria-hidden="true"></i>
                </a>
            </form>
        </div>
    </div>

    {{-- Progressive enhancement only ("live way", owner 2026-12-12): pills
         apply on change and the two text controls debounce-submit as you
         type; with JS off the Apply button is the submit path. --}}
    <script>
        (function () {
            var form = document.getElementById('at-filter-form');
            if (!form) { return; }
            form.addEventListener('change', function (event) {
                if (event.target && event.target.matches && event.target.matches('select[data-at-autosubmit], input[type="checkbox"], input[type="radio"]')) {
                    form.submit();
                }
            });
            var timer = null;
            form.addEventListener('input', function (event) {
                if (!event.target || !event.target.matches || !event.target.matches('[data-at-live]')) { return; }
                clearTimeout(timer);
                timer = setTimeout(function () { form.submit(); }, 400);
            });

            /*
             * Dropdown etiquette (owner 2026-12-12): opening one pill closes
             * any other, and a background click dismisses the open panel.
             * Progressive enhancement only — with JS off the native
             * <details> stay independently operable.
             */
            form.addEventListener('toggle', function (event) {
                var opened = event.target;
                if (!opened || opened.tagName !== 'DETAILS' || !opened.open) { return; }
                form.querySelectorAll('details').forEach(function (other) {
                    if (other !== opened) { other.open = false; }
                });
            }, true);

            document.addEventListener('click', function (event) {
                if (event.target && event.target.closest && event.target.closest('details')) { return; }
                form.querySelectorAll('details').forEach(function (details) { details.open = false; });
            });
        })();
    </script>
@endsection

{{-- ============ TABLE ============ --}}
@section('audit-trail.body')
    @if ($errorBag->isNotEmpty())
        {{-- A rejected filter value is reported as an alert, never
             silently rendered as an empty list. --}}
        <div class="mb-4 rounded-xl border border-red-200 dark:border-red-500/25 bg-red-50 dark:bg-red-500/10 px-4 py-3 text-sm text-red-600 dark:text-red-400" role="alert">
            <ul class="m-0 pl-5 list-disc">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-2xl border border-gray-200 dark:border-night-line bg-white dark:bg-night shadow-sm overflow-hidden transition-colors">
        @if ($rows === [])
            {{-- Empty state — prototype markup: icon tile, title, hint
                 and a working reset control. --}}
            <div class="py-20 px-6 text-center">
                <div class="mx-auto w-14 h-14 rounded-2xl bg-gray-100 dark:bg-night-elev flex items-center justify-center text-gray-400 mb-4">
                    <i class="fa-solid fa-magnifying-glass text-xl" aria-hidden="true"></i>
                </div>
                <h3 class="text-base font-bold">{{ trans('audit-trail::messages.no_records') }}</h3>
                <p class="text-sm text-gray-500 dark:text-gray-400 mt-1 mb-5">{{ trans('audit-trail::messages.empty_hint') }}</p>
                {{-- Session-state clear: a standalone POST to the same apply
                     route, because a link to the clean index URL would
                     render the very same filtered empty state again. A
                     read-only guest has no session state, so their reset is
                     exactly that link (plus their own carry parameters). --}}
                @if ($filterMethod === 'post')
                    <form method="post" action="{{ $filterAction }}" class="m-0 inline-block">
                        @csrf
                        <input type="hidden" name="at_action" value="clear">
                        <button type="submit"
                                class="rounded-lg border border-accent/40 px-4 py-2 text-sm font-bold text-accent hover:bg-accent hover:text-white transition-colors bg-transparent cursor-pointer">{{ trans('audit-trail::messages.clear_filters') }}</button>
                    </form>
                @else
                    <a href="{{ $clearUrl }}"
                       class="inline-block rounded-lg border border-accent/40 px-4 py-2 text-sm font-bold text-accent hover:bg-accent hover:text-white transition-colors">{{ trans('audit-trail::messages.clear_filters') }}</a>
                @endif
            </div>
        @else
            {{-- Desktop rows: semantic table wearing the prototype's grid
                 proportions (2.3 / 1.1 / 1.2 / 1.7 / 1.3 / 1.1 / auto). --}}
            <div class="hidden md:block">
                <table class="w-full table-fixed border-collapse text-left">
                    <caption class="sr-only">{{ trans('audit-trail::messages.audit_log') }}</caption>
                    <colgroup>
                        <col style="width:21%"><col style="width:10%"><col style="width:12%">
                        <col style="width:16%"><col style="width:13%"><col style="width:12%"><col style="width:16%">
                    </colgroup>
                    <thead>
                        <tr class="bg-gray-50/80 dark:bg-night-elev/40 border-b border-gray-100 dark:border-night-line text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500">
                            <th scope="col" class="px-6 py-3"@if(($sortedColumn[$sort] ?? null) === 'user') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.actor') }}
                            </th>
                            <th scope="col" class="px-6 py-3"@if(($sortedColumn[$sort] ?? null) === 'action') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.event') }}
                            </th>
                            <th scope="col" class="px-6 py-3"@if(($sortedColumn[$sort] ?? null) === 'model') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.model') }}
                            </th>
                            <th scope="col" class="px-6 py-3">{{ trans('audit-trail::messages.changed_fields') }}</th>
                            <th scope="col" class="px-6 py-3">{{ trans('audit-trail::messages.source_ip') }}</th>
                            <th scope="col" class="px-6 py-3"@if(($sortedColumn[$sort] ?? null) === 'date') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.when') }}
                            </th>
                            <th scope="col" class="px-6 py-3"><span class="sr-only">{{ trans('audit-trail::messages.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-night-line/60">
                        @foreach ($rows as $audit)
                            @php
                                $badge = $eventBadge($audit->event);
                                $actor = $actorLabel($audit);
                                // Only visible changed fields.
                                $fields = $audit->changedFieldsView();
                                $shown = array_slice($fields, 0, 3);
                                $rest = count($fields) - count($shown);
                                $avatar = $audit->user_id === null
                                    ? 'bg-gray-100 text-gray-500 dark:bg-night-elev dark:text-gray-300'
                                    : 'bg-accent/10 text-accent';
                            @endphp
                            <tr class="hover:bg-gray-50/70 dark:hover:bg-night-hover/50 transition-colors">
                                {{-- Actor cell is the row
                                     header; record ID + URL ride the detail page. --}}
                                <th scope="row" class="px-6 py-4 font-normal">
                                    <span class="flex items-center gap-3 min-w-0">
                                        <span class="w-9 h-9 shrink-0 rounded-full flex items-center justify-center text-xs font-bold {{ $avatar }}" aria-hidden="true">{{ $initials($actor) }}</span>
                                        <span class="min-w-0 text-left">
                                            <span class="block text-sm font-semibold truncate">{{ $actor }}</span>
                                            @if ($audit->user_email)
                                                <span class="block text-xs text-gray-400 dark:text-gray-500 truncate">{{ $audit->user_email }}</span>
                                            @endif
                                        </span>
                                    </span>
                                </th>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.event') }}">
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold capitalize {{ $badge['badge'] }}">
                                        <span class="w-1.5 h-1.5 rounded-full {{ $badge['dot'] }}" aria-hidden="true"></span>
                                        <span>{{ $badge['label'] }}</span>
                                    </span>
                                </td>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.model') }}">
                                    <span class="text-sm font-semibold">{{ class_basename($audit->auditable_type) }}</span>
                                    <span class="at-mono font-normal ml-1 font-mono text-xs text-gray-400">#{{ $audit->auditable_id }}</span>
                                </td>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.changed_fields') }}">
                                    @if ($fields === [])
                                        <span class="text-sm text-gray-400">—</span>
                                    @else
                                        <span class="flex flex-wrap gap-1">
                                            @foreach ($shown as $field)
                                                <span class="rounded-md bg-gray-100 dark:bg-night-elev px-1.5 py-0.5 font-mono text-[11px] text-gray-600 dark:text-gray-300">{{ $field }}</span>
                                            @endforeach
                                            @if ($rest > 0)
                                                <span class="rounded-md bg-accent/10 text-accent px-1.5 py-0.5 font-mono text-[11px]">
                                                    {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                                </span>
                                            @endif
                                        </span>
                                    @endif
                                </td>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.source_ip') }}">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <i class="text-gray-400 text-sm {{ $sourceIcon($audit->source) }}" aria-hidden="true"></i>
                                        <span class="min-w-0 text-left">
                                            <span class="block text-xs font-semibold capitalize">{{ $audit->source ?? '—' }}</span>
                                            <span class="block text-xs font-mono text-gray-400 truncate">{{ $audit->ip_address ?: '—' }}</span>
                                        </span>
                                    </span>
                                </td>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.when') }}">
                                    <span class="block text-sm text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ $audit->created_at?->diffForHumans() }}</span>
                                    <span class="block text-xs text-gray-400 dark:text-gray-500 whitespace-nowrap">{{ AuditPresenter::format($audit->created_at) }}</span>
                                </td>
                                <td class="px-6 py-4" data-label="{{ trans('audit-trail::messages.actions') }}">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <a class="whitespace-nowrap rounded-lg border border-accent/40 px-3 py-1.5 text-xs font-bold text-accent hover:bg-accent hover:text-white transition-colors"
                                           href="{{ $url('show', ['audit' => $audit->id]) }}">
                                            {{ trans('audit-trail::messages.view_detail') }}
                                        </a>

                                        @if (isset($rollback[$audit->id]))
                                            {{-- Danger-tinted outline: this is the
                                                 destructive action of the row, and it
                                                 lands on the panel that asks for the
                                                 confirm phrase. The glyph is
                                                 fa-clock-rotate-left, NOT the
                                                 toolbar Clear's fa-rotate-left: one
                                                 is a row-level undo of a recorded
                                                 change, the other resets filters, and
                                                 the guard keys on that icon. --}}
                                            <a class="whitespace-nowrap rounded-lg border border-red-300 dark:border-red-500/40 px-3 py-1.5 text-xs font-bold text-red-600 dark:text-red-400 hover:bg-red-600 hover:text-white transition-colors"
                                               href="{{ $url('show', ['audit' => $audit->id]) }}#at-restore"
                                               data-at-rollback="true">
                                                <i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i>
                                                {{ trans('audit-trail::messages.rollback') }}
                                            </a>
                                        @endif
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile cards — prototype card variant: same rows, same
                 presenter calls, same detail links. --}}
            <ul class="md:hidden divide-y divide-gray-100 dark:divide-night-line/60 list-none m-0 p-0">
                @foreach ($rows as $audit)
                    @php
                        $badge = $eventBadge($audit->event);
                        $actor = $actorLabel($audit);
                        $fields = $audit->changedFieldsView();
                        $shown = array_slice($fields, 0, 2);
                        $rest = count($fields) - count($shown);
                        $avatar = $audit->user_id === null
                            ? 'bg-gray-100 text-gray-500 dark:bg-night-elev dark:text-gray-300'
                            : 'bg-accent/10 text-accent';
                    @endphp
                    <li class="px-4 py-4 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="w-9 h-9 shrink-0 rounded-full flex items-center justify-center text-xs font-bold {{ $avatar }}" aria-hidden="true">{{ $initials($actor) }}</div>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold truncate">{{ $actor }}</p>
                                    @if ($audit->user_email)
                                        <p class="text-xs text-gray-400 truncate">{{ $audit->user_email }}</p>
                                    @endif
                                </div>
                            </div>
                            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold capitalize shrink-0 {{ $badge['badge'] }}">
                                <span class="w-1.5 h-1.5 rounded-full {{ $badge['dot'] }}" aria-hidden="true"></span>
                                <span>{{ $badge['label'] }}</span>
                            </span>
                        </div>

                        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 m-0">
                            <div>
                                <dt class="label">{{ trans('audit-trail::messages.model') }}</dt>
                                <dd class="m-0 text-sm font-semibold">
                                    {{ class_basename($audit->auditable_type) }}
                                    <span class="font-mono text-xs text-gray-400">#{{ $audit->auditable_id }}</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="label">{{ trans('audit-trail::messages.when') }}</dt>
                                <dd class="m-0 text-sm text-gray-600 dark:text-gray-300">{{ $audit->created_at?->diffForHumans() }}</dd>
                            </div>
                            <div>
                                <dt class="label">{{ trans('audit-trail::messages.source_ip') }}</dt>
                                <dd class="m-0 text-sm flex items-center gap-1.5">
                                    <i class="text-gray-400 text-xs {{ $sourceIcon($audit->source) }}" aria-hidden="true"></i>
                                    <span class="capitalize">{{ $audit->source ?? '—' }}</span>
                                    <span class="font-mono text-xs text-gray-400">{{ $audit->ip_address ?: '—' }}</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="label">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                                <dd class="m-0 flex flex-wrap gap-1 mt-0.5">
                                    @foreach ($shown as $field)
                                        <span class="rounded-md bg-gray-100 dark:bg-night-elev px-1.5 py-0.5 font-mono text-[11px] text-gray-600 dark:text-gray-300">{{ $field }}</span>
                                    @endforeach
                                    @if ($rest > 0)
                                        <span class="rounded-md bg-accent/10 text-accent px-1.5 py-0.5 font-mono text-[11px]">
                                            {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                        </span>
                                    @endif
                                </dd>
                            </div>
                        </dl>

                        <span class="flex items-stretch gap-2">
                            <a class="block w-full text-center rounded-lg border border-accent/40 px-3 py-2 text-xs font-bold text-accent hover:bg-accent hover:text-white transition-colors"
                               href="{{ $url('show', ['audit' => $audit->id]) }}">
                                {{ trans('audit-trail::messages.view_detail') }}
                            </a>

                            @if (isset($rollback[$audit->id]))
                                {{-- Same affordance as the desktop actions cell:
                                     the md:hidden card variant never drops a
                                     control the table offers. --}}
                                <a class="block w-full text-center whitespace-nowrap rounded-lg border border-red-300 dark:border-red-500/40 px-3 py-2 text-xs font-bold text-red-600 dark:text-red-400 hover:bg-red-600 hover:text-white transition-colors"
                                   href="{{ $url('show', ['audit' => $audit->id]) }}#at-restore"
                                   data-at-rollback="true">
                                    <i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i>
                                    {{ trans('audit-trail::messages.rollback') }}
                                </a>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>

            {{-- ============ FOOTER / PAGINATION (in-card strip) ============ --}}
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 md:px-6 py-3 border-t border-gray-100 dark:border-night-line bg-gray-50/60 dark:bg-night-elev/30">
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ trans('audit-trail::messages.showing_entries', [
                        'from' => (string) $paginator->firstItem(),
                        'to' => (string) $paginator->lastItem(),
                        'total' => (string) $total,
                    ]) }}
                </p>

                @if ($paginator->hasPages())
                    {{-- Pagination: real links, current page marked with
                         aria-current, unavailable edges rendered disabled
                         rather than as dead links. --}}
                    <nav class="flex items-center gap-1.5" aria-label="{{ trans('audit-trail::messages.pagination') }}">
                        <ol class="flex items-center gap-1.5 list-none m-0 p-0">
                            <li>
                                @if ($current <= 1)
                                    <span class="h-8 px-2.5 rounded-lg border border-gray-200 dark:border-night-line inline-flex items-center justify-center text-gray-500 dark:text-gray-300 opacity-40" aria-disabled="true">
                                        <i class="fa-solid fa-chevron-left text-xs" aria-hidden="true"></i>
                                        <span class="sr-only">{{ trans('audit-trail::messages.previous_page') }}</span>
                                    </span>
                                @else
                                    <a class="h-8 px-2.5 rounded-lg border border-gray-200 dark:border-night-line inline-flex items-center justify-center text-gray-500 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-night-hover transition-colors"
                                       href="{{ $paginator->previousPageUrl() }}" rel="prev">
                                        <i class="fa-solid fa-chevron-left text-xs" aria-hidden="true"></i>
                                        <span class="sr-only">{{ trans('audit-trail::messages.previous_page') }}</span>
                                    </a>
                                @endif
                            </li>

                            @foreach ($pageWindow($current, $paginator->lastPage()) as $page)
                                @if ($page === 'gap')
                                    <li aria-hidden="true"><span class="h-8 w-8 inline-flex items-center justify-center text-sm text-gray-400" tabindex="-1">…</span></li>
                                @elseif ($page === $current)
                                    <li>
                                        <span class="h-8 w-8 rounded-lg border border-accent bg-accent text-white shadow-sm shadow-accent/30 inline-flex items-center justify-center text-sm font-semibold" aria-current="page">
                                            <span class="sr-only">
                                                {{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}
                                            </span>
                                            <span aria-hidden="true">{{ $page }}</span>
                                        </span>
                                    </li>
                                @else
                                    <li>
                                        <a class="h-8 w-8 rounded-lg border border-gray-200 dark:border-night-line inline-flex items-center justify-center text-sm font-semibold text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-night-hover transition-colors"
                                           href="{{ $paginator->url($page) }}"
                                           aria-label="{{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}">
                                            {{ $page }}
                                        </a>
                                    </li>
                                @endif
                            @endforeach

                            <li>
                                @if ($paginator->hasMorePages())
                                    <a class="h-8 px-2.5 rounded-lg border border-gray-200 dark:border-night-line inline-flex items-center justify-center text-gray-500 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-night-hover transition-colors"
                                       href="{{ $paginator->nextPageUrl() }}" rel="next">
                                        <i class="fa-solid fa-chevron-right text-xs" aria-hidden="true"></i>
                                        <span class="sr-only">{{ trans('audit-trail::messages.next_page') }}</span>
                                    </a>
                                @else
                                    <span class="h-8 px-2.5 rounded-lg border border-gray-200 dark:border-night-line inline-flex items-center justify-center text-gray-500 dark:text-gray-300 opacity-40" aria-disabled="true">
                                        <i class="fa-solid fa-chevron-right text-xs" aria-hidden="true"></i>
                                        <span class="sr-only">{{ trans('audit-trail::messages.next_page') }}</span>
                                    </span>
                                @endif
                            </li>
                        </ol>
                    </nav>
                @endif
            </div>
        @endif
    </div>
@endsection
