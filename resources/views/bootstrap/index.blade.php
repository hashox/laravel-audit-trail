{{--
    Bootstrap list page.

    Server data only: rows come from the seam through
    AuditLogController::index() (already validated, filtered, sorted and
    paginated), the control vocabulary comes from AuditLogQuery::schema()
    (a theme never re-encodes query logic) and every value is
    rendered through AuditPresenter + {{ }} escaping.

     Bootstrap theme: uses Bootstrap table classes (table, table-hover,
    table-sm), card classes (card, card-body), badge classes (badge), button
    classes (btn btn-sm btn-outline-primary), responsive grid (container-xl,
    row, col-), and utility display classes (d-none d-md-block / d-md-none)
    for the desktop-table/mobile-card switch. The package's own
    audit-trail-base.css carries the 768px media-query switch so rendering
    never depends on a host loading Bootstrap CSS.

    Offcanvas drawer: a Bootstrap-shaped `<div class="offcanvas
    offcanvas-end">` shell sits at the page end. A small vanilla-JS
    progressive-enhancement script intercepts clicks on `data-at-drawer`
    links, fetches the target URL, injects the rendered main content into
    the drawer body, and shows it. Without JS: links navigate normally to
    the full page (always functional). The drawer shell is invisible by
    default (Bootstrap's .offcanvas carries visibility:hidden until .show
    is added) so no inert overlay ships.

    Rollback control (owner decision 2026-12-12, "please add rollback option
    button(do not use create or if delete is not soft delete no need)"): rows
    the restore action can actually undo gain a danger-outline Rollback link
    next to View details / Diff, in the table and in the mobile card. It is a
    plain navigation link (no data-at-drawer) into the detail page's #at-restore
    panel, which keeps down to one confirm-phrase surface.

    Nothing from the read-only prototype ships as a feature (the theming decision):
    no demo records, no CDN, no FontAwesome, no Bootstrap JS bundle
    dependency. The prototype's inert Export button became a real control in
 The shared <x-audit-trail::export-form> component below renders
    only when the export feature, the permission and the configured
    formats allow it; Restore stays unshipped in the list
    page.
--}}
@php
    use Hashox\AuditTrail\Actions\RestoreAuditVersion;
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditGate;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';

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
     * string is their only transport. `$filterCarry` carries the parameters such
     * a visitor arrived with that are not filters themselves — above all their
     * own `access_token` — since a form submission replaces the query string
     * wholesale; a header-presented token is never reflected into markup.
     * register_routes = false degrades both targets to the current URL, same as
     * the index link above.
     */
    $filterMethod = ($filterMethod ?? 'post') === 'get' ? 'get' : 'post';
    $filterCarry = array_filter(is_array($filterCarry ?? null) ? $filterCarry : [], 'is_scalar');
    $filterAction = $filterMethod === 'post' ? $url('filters') : $indexUrl;
    // Where every Clear control points on the GET transport: the bare list URL
    // plus the carry, i.e. with no filter parameter at all.
    $clearUrl = $filterCarry === [] ? $indexUrl : $indexUrl . '?' . http_build_query($filterCarry);

    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };
    $fieldError = static fn (string $key): ?string => ($errorBag->has($key) ? $errorBag->first($key) : null);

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

    $sortedColumn = ['newest' => 'date', 'oldest' => 'date', 'user' => 'user', 'model' => 'model', 'event' => 'action'];
    $sortedDirection = $sort === 'newest' ? 'descending' : 'ascending';

    $inputTypes = ['date' => 'date', 'number' => 'number', 'text' => 'text'];

    $eventBadge = static function (?string $event): array {
        $known = ['created', 'updated', 'deleted', 'restored'];

        if ($event !== null && in_array($event, $known, true)) {
            return ['class' => 'at-badge-' . $event, 'label' => (string) trans('audit-trail::messages.' . $event)];
        }

        return [
            'class' => 'at-badge-neutral',
            'label' => (string) ($event ?? trans('audit-trail::messages.unknown')),
        ];
    };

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

    $initials = static function (string $name): string {
        $letters = preg_replace('/\PL/u', '', mb_convert_case($name, MB_CASE_TITLE, 'UTF-8')) ?? '';

        return $letters === '' ? '—' : mb_substr($letters, 0, 2);
    };

    $rows = $paginator->items();
    $total = $paginator->total();
    $current = $paginator->currentPage();

    /*
     * Rollback affordance — same rule and same cost as the Tailwind list
     * (owner decision 2026-12-12): eligibility comes from the write action's
     * own probe so markup never restates it, `created` entries are never
     * offered, a `deleted` entry is offered only while its subject uses
     * SoftDeletes and the row is still trashed, and an `updated` entry is offered
     * as an undo only while the row still holds the entry's post-change baseline
     * (shared restorableFields()/undoBaselineMismatch() predicates). Gated on the
     * opt-in switch, the registered route and the AuditGate ability, so a
     * read-only guest never sees a control they could not use.
     */
    $rollback = [];

    if (
        (bool) config('audit-trail.restore.enabled', false)
        && Route::has($prefix . '.restore')
        && app(AuditGate::class)->permits('restore', auth()->user())
    ) {
        $rollback = RestoreAuditVersion::rollbackableIds($rows);
    }

    $perPageOptions = array_values(array_unique(array_filter(
        [$perPage, 10, 25, 50, 100],
        static fn (int $size): bool => $size >= 1 && $size <= (int) ($schema['pagination']['max_size'] ?? 100),
    )));
    sort($perPageOptions);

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

    $paginator->withQueryString();

    $chevron = static fn (string $path): string => '<svg class="at-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="16" height="16"><path d="' . $path . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path></svg>';
@endphp

@extends('audit-trail::bootstrap.layouts.app')

@section('audit-trail.body')
    @if ($errorBag->isNotEmpty())
        <div class="alert alert-danger at-errors" role="alert">
            <ul class="mb-0 ps-3">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- One form — no JavaScript, fully keyboard usable. POST
         + session by default, GET for a read-only guest (see $filterMethod). --}}
    <section class="at-toolbar card card-body mb-4 py-3" aria-labelledby="at-filters-heading">
        <h2 id="at-filters-heading" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        <form method="{{ $filterMethod }}" action="{{ $filterAction }}" class="at-toolbar-form row g-2 align-items-end" aria-label="{{ trans('audit-trail::messages.filter_form') }}">
            @if ($filterMethod === 'post')
                @csrf
            @endif
            @foreach ($filterCarry as $carryName => $carryValue)
                <input type="hidden" name="{{ $carryName }}" value="{{ $carryValue }}">
            @endforeach
            <div class="at-field at-field-search col-12 col-md-auto">
                <label class="at-label form-label" for="at-input-search">{{ trans('audit-trail::messages.search') }}</label>
                <input class="at-input form-control form-control-sm" id="at-input-search" type="search"
                       name="{{ $schema['search']['param'] }}" maxlength="255"
                       value="{{ $filters['search'] ?? '' }}"
                       placeholder="{{ trans('audit-trail::messages.search_placeholder') }}">
            </div>

            @foreach ($schema['filters'] as $filter)
                @php
                    $key = (string) $filter['key'];
                    $label = (string) trans('audit-trail::messages.' . ($filterLabels[$key] ?? $key));
                    $fieldId = 'at-input-' . $key;
                    $value = $filters[$key] ?? null;
                    $error = $fieldError($key);
                @endphp

                {{-- Multiselect: a labelled fieldset of native checkboxes. --}}
                @if ($key === 'events')
                    <fieldset class="at-field col-auto border-0 p-0 m-0"
                            @if($error !== null) aria-describedby="{{ $fieldId }}-error" @endif>
                        <legend class="at-label form-label">{{ $label }}</legend>

                        <span class="at-events d-flex flex-wrap gap-2">
                            @foreach ($filter['options'] as $option)
                                <label class="at-event-toggle form-check form-check-inline" for="{{ $fieldId }}-{{ $option }}">
                                    <input class="form-check-input" id="{{ $fieldId }}-{{ $option }}" type="checkbox" name="{{ $filter['param'] }}[]" value="{{ $option }}"
                                           @checked(is_array($value) && in_array($option, $value, true))>
                                    <span class="form-check-label">{{ (string) trans('audit-trail::messages.' . $option) }}</span>
                                </label>
                            @endforeach
                        </span>

                        @if ($error !== null)
                            <span class="at-field-error invalid-feedback d-block">{{ $error }}</span>
                        @endif
                    </fieldset>
                @else
                    <div class="at-field col-auto">
                        <label class="at-label form-label" for="{{ $fieldId }}">{{ $label }}</label>

                        @if (($filter['type'] ?? 'text') === 'select')
                            <select class="at-select form-select form-select-sm" id="{{ $fieldId }}" name="{{ $filter['param'] }}">
                                <option value="">{{ trans('audit-trail::messages.all') }}</option>
                                @foreach ($filter['options'] as $option)
                                    <option value="{{ $option }}" @selected((string) $value === (string) $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                        @else
                            <input class="at-input form-control form-control-sm" id="{{ $fieldId }}"
                                   type="{{ $inputTypes[$filter['type'] ?? 'text'] ?? 'text' }}"
                                   name="{{ $filter['param'] }}"
                                   value="{{ is_scalar($value) ? (string) $value : '' }}"
                                   @if($key === 'user_id') min="1" @endif
                                   @if($key === 'ip') maxlength="45" @elseif($key === 'url') maxlength="199" @endif
                                   @if($error !== null) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
                        @endif

                        @if ($error !== null)
                            <span class="at-field-error invalid-feedback d-block">{{ $error }}</span>
                        @endif
                    </div>
                @endif
            @endforeach

            <div class="at-field col-auto">
                <label class="at-label form-label" for="at-input-sort">{{ trans('audit-trail::messages.sort') }}</label>
                <select class="at-select form-select form-select-sm" id="at-input-sort" name="{{ $schema['sorts']['param'] }}">
                    @foreach ($schema['sorts']['options'] as $option)
                        <option value="{{ $option }}" @selected($sort === $option)>
                            {{ (string) trans('audit-trail::messages.' . ($sortLabels[$option] ?? $option)) }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="at-field col-auto">
                <label class="at-label form-label" for="at-input-per-page">{{ trans('audit-trail::messages.per_page') }}</label>
                <select class="at-select form-select form-select-sm" id="at-input-per-page" name="{{ $schema['pagination']['size_param'] }}">
                    @foreach ($perPageOptions as $size)
                        <option value="{{ $size }}" @selected($perPage === (int) $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>

            <div class="at-actions col-auto d-flex align-items-end gap-2">
                <button class="at-btn at-btn-primary btn btn-sm btn-primary" type="submit">{{ trans('audit-trail::messages.apply') }}</button>
                {{-- Session-state clear (owner decision 2026-12-12): a submit
                     control, because a link to the clean URL would no longer
                     reset the session-carried filters. A read-only guest has
                     no session state, so their Clear is the link. --}}
                @if ($filterMethod === 'post')
                    <button class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary" type="submit" name="at_action" value="clear">{{ trans('audit-trail::messages.clear_filters') }}</button>
                @else
                    <a class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary" href="{{ $clearUrl }}">{{ trans('audit-trail::messages.clear_filters') }}</a>
                @endif
            </div>
        </form>
    </section>

    {{-- The real export control (the prototype's inert
         button replaced). Renders only while feature + permission + at least
         one enabled format allow it, and carries the current search/filter/
         sort state as hidden inputs. --}}
    <x-audit-trail::export-form theme="bootstrap" :total="$total" :state="$filters + ['sort' => $sort]" />

    @if ($total > 0)
        <p class="at-results small mb-2" aria-live="polite">
            {{ trans('audit-trail::messages.showing_entries', [
                'from' => (string) $paginator->firstItem(),
                'to' => (string) $paginator->lastItem(),
                'total' => (string) $total,
            ]) }}
        </p>
    @endif

    <div class="at-panel card">
        @if ($rows === [])
            {{-- Empty state --}}
            <div class="at-empty card-body text-center py-5">
                <p class="at-empty-title h6 fw-bold">{{ trans('audit-trail::messages.no_records') }}</p>
                <p class="at-empty-text text-secondary small mb-4">{{ trans('audit-trail::messages.empty_hint') }}</p>
                @if ($filterMethod === 'post')
                    <form method="post" action="{{ $filterAction }}" class="d-inline-block m-0">
                        @csrf
                        <input type="hidden" name="at_action" value="clear">
                        <button class="at-btn at-btn-ghost btn btn-sm btn-outline-primary px-4" type="submit">{{ trans('audit-trail::messages.clear_filters') }}</button>
                    </form>
                @else
                    <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary px-4 d-inline-block" href="{{ $clearUrl }}">{{ trans('audit-trail::messages.clear_filters') }}</a>
                @endif
            </div>
        @else
            {{-- Desktop table (visible from md up) --}}
            <div class="at-table-wrap d-none d-md-block table-responsive">
                <table class="at-list table table-hover table-sm mb-0">
                    <caption class="at-sr-only">{{ trans('audit-trail::messages.audit_log') }}</caption>
                    <thead>
                        <tr class="table-light">
                            <th scope="col">{{ trans('audit-trail::messages.id') }}</th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'date') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.date') }}
                            </th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'user') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.user') }}
                            </th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'action') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.action') }}
                            </th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'model') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.model') }}
                            </th>
                            <th scope="col">{{ trans('audit-trail::messages.record') }}</th>
                            <th scope="col">{{ trans('audit-trail::messages.changed_fields') }}</th>
                            <th scope="col">{{ trans('audit-trail::messages.ip_address') }}</th>
                            <th scope="col">{{ trans('audit-trail::messages.url') }}</th>
                            <th scope="col"><span class="at-sr-only">{{ trans('audit-trail::messages.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $audit)
                            @php
                                $badge = $eventBadge($audit->event);
                                $actor = $actorLabel($audit);
                                $fields = $audit->changedFieldsView();
                                $shown = array_slice($fields, 0, 3);
                                $rest = count($fields) - count($shown);
                            @endphp
                            <tr>
                                <th scope="row" class="at-mono fw-normal">{{ $audit->id }}</th>
                                <td data-label="{{ trans('audit-trail::messages.date') }}" class="text-nowrap">
                                    {{ AuditPresenter::format($audit->created_at) }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.user') }}">
                                    <span class="at-actor d-flex align-items-center gap-2">
                                        <span class="at-avatar rounded-circle d-inline-flex align-items-center justify-content-center" style="width:2rem;height:2rem;font-size:.7rem;background:var(--at-accent-bg,rgba(255,150,1,.12));color:var(--at-accent-ink,#9A5B00);font-weight:700" aria-hidden="true">{{ $initials($actor) }}</span>
                                        <span class="min-w-0">
                                            <span class="at-actor-name d-block fw-semibold small text-truncate">{{ $actor }}</span>
                                            @if ($audit->user_email)
                                                <span class="at-actor-sub d-block text-truncate" style="font-size:.75rem;color:var(--at-muted,#6C757B)">{{ $audit->user_email }}</span>
                                            @endif
                                        </span>
                                    </span>
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.action') }}">
                                    <span class="at-badge badge {{ $badge['class'] }}">
                                        <span class="at-badge-dot" aria-hidden="true"></span>
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.model') }}" class="at-mono">{{ class_basename($audit->auditable_type) }}</td>
                                <td data-label="{{ trans('audit-trail::messages.record') }}" class="at-mono">{{ $audit->auditable_id }}</td>
                                <td data-label="{{ trans('audit-trail::messages.changed_fields') }}">
                                    @if ($fields === [])
                                        <span class="at-muted">—</span>
                                    @else
                                        <span class="at-chips d-flex flex-wrap gap-1">
                                            @foreach ($shown as $field)
                                                <span class="at-chip badge bg-light text-dark fw-normal">{{ $field }}</span>
                                            @endforeach
                                            @if ($rest > 0)
                                                <span class="at-chip at-chip-more badge bg-light fw-normal" style="color:var(--at-accent-ink,#9A5B00)">
                                                    {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                                </span>
                                            @endif
                                        </span>
                                    @endif
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.ip_address') }}" class="at-mono small">
                                    {{ $audit->ip_address ?: '—' }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.url') }}">
                                    <span class="at-mono at-truncate small">{{ $audit->url ?: '—' }}</span>
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.actions') }}">
                                    <span class="at-actions d-inline-flex gap-1">
                                        <a class="at-link btn btn-sm btn-outline-primary py-0 px-2" href="{{ $url('show', ['audit' => $audit->id]) }}" data-at-drawer="true">
                                            {{ trans('audit-trail::messages.view_detail') }}
                                        </a>
                                        <a class="at-link btn btn-sm btn-outline-secondary py-0 px-2" href="{{ $url('diff', ['audit' => $audit->id]) }}" data-at-drawer="true">
                                            {{ trans('audit-trail::messages.diff') }}
                                        </a>

                                        @if (isset($rollback[$audit->id]))
                                            {{-- No data-at-drawer here: the rollback
                                                 panel needs the real page — a typed
                                                 confirm phrase, a POST and the
                                                 redirect carrying the flash state
                                                 back. --}}
                                            <a class="at-link btn btn-sm btn-outline-danger py-0 px-2" href="{{ $url('show', ['audit' => $audit->id]) }}#at-restore" data-at-rollback="true">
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

            {{-- Mobile card list (visible below md) --}}
            <ul class="at-cards d-md-none list-unstyled mb-0 p-3">
                @foreach ($rows as $audit)
                    @php
                        $badge = $eventBadge($audit->event);
                        $actor = $actorLabel($audit);
                        $fields = $audit->changedFieldsView();
                        $shown = array_slice($fields, 0, 3);
                        $rest = count($fields) - count($shown);
                    @endphp
                    <li class="at-card card mb-3">
                        <div class="card-body py-3">
                            <div class="at-card-head d-flex justify-content-between align-items-start mb-2">
                                <span class="at-badge badge {{ $badge['class'] }}">
                                    <span class="at-badge-dot" aria-hidden="true"></span>
                                    {{ $badge['label'] }}
                                </span>
                                <span class="at-mono small" style="color:var(--at-muted,#6C757B)">#{{ $audit->id }}</span>
                            </div>

                            <dl class="at-card-grid row g-2 mb-3 small">
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.date') }}</dt>
                                    <dd class="mb-0">{{ AuditPresenter::format($audit->created_at) }}</dd>
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.user') }}</dt>
                                    <dd class="mb-0">{{ $actor }}</dd>
                                    @if ($audit->user_email)
                                        <dd class="mb-0 at-card-label" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ $audit->user_email }}</dd>
                                    @endif
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.model') }}</dt>
                                    <dd class="mb-0 at-mono">{{ class_basename($audit->auditable_type) }}</dd>
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.record') }}</dt>
                                    <dd class="mb-0 at-mono">{{ $audit->auditable_id }}</dd>
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.ip_address') }}</dt>
                                    <dd class="mb-0 at-mono">{{ $audit->ip_address ?: '—' }}</dd>
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.url') }}</dt>
                                    <dd class="mb-0 at-mono at-truncate">{{ $audit->url ?: '—' }}</dd>
                                </div>
                                <div class="col-12">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                                    <dd class="mb-0 at-chips d-flex flex-wrap gap-1">
                                        @foreach ($shown as $field)
                                            <span class="at-chip badge bg-light text-dark fw-normal">{{ $field }}</span>
                                        @endforeach
                                        @if ($rest > 0)
                                            <span class="at-chip at-chip-more badge bg-light fw-normal" style="color:var(--at-accent-ink,#9A5B00)">
                                                {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                            </span>
                                        @endif
                                    </dd>
                                </div>
                            </dl>

                            <span class="at-actions d-flex gap-2">
                                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary w-100" href="{{ $url('show', ['audit' => $audit->id]) }}" data-at-drawer="true">
                                    {{ trans('audit-trail::messages.view_detail') }}
                                </a>
                                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary w-100" href="{{ $url('diff', ['audit' => $audit->id]) }}" data-at-drawer="true">
                                    {{ trans('audit-trail::messages.diff') }}
                                </a>

                                @if (isset($rollback[$audit->id]))
                                    {{-- Same affordance as the table row: the mobile
                                         card variant never drops a control the
                                         desktop table offers. --}}
                                    <a class="at-btn at-btn-ghost btn btn-sm btn-outline-danger w-100" href="{{ $url('show', ['audit' => $audit->id]) }}#at-restore" data-at-rollback="true">
                                        {{ trans('audit-trail::messages.rollback') }}
                                    </a>
                                @endif
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>

            @if ($paginator->hasPages())
                {{-- Pagination: Bootstrap pagination component --}}
                <nav class="at-pager card-footer d-flex flex-wrap align-items-center justify-content-between px-3 py-2" aria-label="{{ trans('audit-trail::messages.pagination') }}">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item @if($current <= 1) disabled @endif">
                            @if ($current > 1)
                                <a class="page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="{{ trans('audit-trail::messages.previous_page') }}">
                                    {!! $chevron('M15 6l-6 6 6 6') !!}
                                </a>
                            @else
                                <span class="page-link" aria-disabled="true">
                                    {!! $chevron('M15 6l-6 6 6 6') !!}
                                </span>
                            @endif
                        </li>

                        @foreach ($pageWindow($current, $paginator->lastPage()) as $page)
                            @if ($page === 'gap')
                                <li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>
                            @elseif ($page === $current)
                                <li class="page-item active">
                                    <span class="page-link" aria-current="page">
                                        <span class="at-sr-only">{{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}</span>
                                        <span aria-hidden="true">{{ $page }}</span>
                                    </span>
                                </li>
                            @else
                                <li class="page-item">
                                    <a class="page-link" href="{{ $paginator->url($page) }}"
                                       aria-label="{{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}">
                                        {{ $page }}
                                    </a>
                                </li>
                            @endif
                        @endforeach

                        <li class="page-item @if(! $paginator->hasMorePages()) disabled @endif">
                            @if ($paginator->hasMorePages())
                                <a class="page-link" href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="{{ trans('audit-trail::messages.next_page') }}">
                                    {!! $chevron('M9 6l6 6-6 6') !!}
                                </a>
                            @else
                                <span class="page-link" aria-disabled="true">
                                    {!! $chevron('M9 6l6 6-6 6') !!}
                                </span>
                            @endif
                        </li>
                    </ul>
                </nav>
            @endif
        @endif
    </div>

    {{-- Offcanvas drawer shell: empty container populated by vanilla JS
         on data-at-drawer clicks. Hidden by CSS (visibility:hidden) until .show
         is added. Without JS: invisible, never an inert control; the real links
         above navigate to the full page. --}}
    <div class="offcanvas offcanvas-end at-drawer" tabindex="-1" id="at-diff-drawer"
         aria-labelledby="at-drawer-title" aria-hidden="true">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title at-title h6 mb-0" id="at-drawer-title">{{ trans('audit-trail::messages.audit_log') }}</h5>
            <button type="button" class="btn-close" data-at-drawer-close="true"
                    aria-label="{{ trans('audit-trail::messages.close') }}"></button>
        </div>
        <div class="offcanvas-body at-drawer-body p-3">
            {{-- Populated by JS fetch of the linked route --}}
        </div>
    </div>

    {{-- Progressive-enhancement drawer script (~35 lines vanilla JS):
         intercepts clicks on [data-at-drawer] links, fetches the target URL,
         extracts main content, injects it, and shows the offcanvas.
         Escape key and close button hide it and restore focus. --}}
    <script>
    (function(){
        var drawer = document.getElementById('at-diff-drawer');
        if (!drawer) return;
        var body = drawer.querySelector('.at-drawer-body');
        var closeBtn = drawer.querySelector('[data-at-drawer-close]');
        var lastTrigger = null;

        function openDrawer(url, trigger) {
            lastTrigger = trigger;
            fetch(url, {headers:{'X-Requested-With':'XMLHttpRequest'}})
                .then(function(r){return r.text();})
                .then(function(html){
                    var doc = new DOMParser().parseFromString(html,'text/html');
                    var main = doc.querySelector('main.at-page');
                    body.innerHTML = main ? main.innerHTML : '';
                    drawer.classList.add('show');
                    drawer.setAttribute('aria-hidden','false');
                    drawer.style.visibility='visible';
                    closeBtn.focus();
                }).catch(function(){window.location.href=url;});
        }

        function closeDrawer() {
            drawer.classList.remove('show');
            drawer.setAttribute('aria-hidden','true');
            drawer.style.visibility='hidden';
            body.innerHTML='';
            if(lastTrigger) lastTrigger.focus();
        }

        document.addEventListener('click', function(e){
            var link = e.target.closest('[data-at-drawer]');
            if (link && link.getAttribute('href')) {
                e.preventDefault();
                openDrawer(link.getAttribute('href'), link);
                return;
            }
            if (e.target.closest('[data-at-drawer-close]')) { closeDrawer(); return; }
            // Backdrop-like close: click outside drawer
            if (drawer.classList.contains('show') && !drawer.contains(e.target)) { closeDrawer(); }
        });

        document.addEventListener('keydown', function(e){
            if (e.key === 'Escape' && drawer.classList.contains('show')) { closeDrawer(); }
        });
    }());
    </script>
@endsection
