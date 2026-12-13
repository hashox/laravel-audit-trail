{{--
    Bootstrap timeline page (timeline view, v1.2).

    The Bootstrap twin of the Tailwind timeline: identical data, identical day
    grouping (computed once by ModelHistoryController), identical ordering
    guarantee and identical link set, rendered with Bootstrap classes
    (card, badge, btn, d-flex, small, pagination) as additive polish — the
    package's own .at-timeline* rules in audit-trail-base.css carry the layout,
    so this page renders correctly in a host that loads no Bootstrap CSS at all
    (the theming decision) and needs no Bootstrap JS.

    Like the table view it is a *view mode of the model-history route*
    (`?view=timeline`): the controller already resolved the `{type}` allow-list,
    scoped the query with AuditLogQuery::forRecord(), enforced login + the `view`
    gate and composed the tenant predicate, so this view can never widen the rows
 Entries arrive chronologically ordered (AuditLogQuery::chronological)
    and pre-bucketed by day in the same display timezone AuditPresenter::format()
    renders, so no calendar math happens here.

    Semantics match the Tailwind view exactly: an `<ol>` of days, each with
    an `<h3>` day heading carrying a machine-readable `<time datetime>` and its
    entry count, each entry a list item with time, event badge (dot + text, never
    color alone —), actor, changed-field summary and authorized detail +
    diff links. The marker dot is decorative.

    The wrapper owns the page <h1> ("Audit Log"); this body adds the <h2> record
    heading and one <h3> per day (theming.md).

    Bounded decisions mirror the Tailwind view: the Table | Timeline switch is two
    real links (no JavaScript) preserving every active parameter; the direction
    control offers only the two chronological keys; the toolbar is switch + search
    + direction + per page; day groups are page-scoped so a day spanning a
    page boundary repeats its heading; an empty history is a 200 empty state.
--}}
@php
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');

    // Same link degrade as the other pages: with
    // `register_routes = false` the host owns the URIs, so entry links fall back
    // to the configured dashboard path instead of throwing.
    $url = static function (string $name, array $params = []) use ($prefix, $basePath): string {
        $routeName = $prefix . '.' . $name;

        if (Route::has($routeName)) {
            return route($routeName, $params);
        }

        return match ($name) {
            'index' => rtrim($basePath, '/'),
            'diff' => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0') . '/diff',
            default => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0'),
        };
    };
    $indexUrl = $url('index');

    // The GET toolbar submits to the current record URL; the hidden
    // `view=timeline` input below is what keeps the timeline selected.
    $recordUrl = app('url')->current();

    /*
     * View-switch URLs: every active parameter is preserved and only `view`
     * changes — null drops it (the table view is the default, so the cleaner URL
     * wins), 'timeline' sets it. Real links, no JavaScript (the theming decision).
     */
    $switchUrl = static function (?string $mode) use ($recordUrl, $query): string {
        $params = is_array($query) ? $query : [];

        if ($mode === null) {
            unset($params['view']);
        } else {
            $params['view'] = $mode;
        }

        return $params === [] ? $recordUrl : $recordUrl . '?' . http_build_query($params);
    };
    $tableUrl = $switchUrl(null);

    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };

    // The timeline's only two orderings (AuditLogQuery::TIMELINE_DIRECTIONS),
    // labeled with the frozen option keys.
    $directionLabels = ['newest' => 'sort_newest', 'oldest' => 'sort_oldest'];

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

    $total = $paginator->total();
    $current = $paginator->currentPage();

    $perPageOptions = array_values(array_unique(array_filter(
        [$perPage, 10, 25, 50, 100],
        static fn (int $size): bool => $size >= 1 && $size <= (int) ($schema['pagination']['max_size'] ?? 100),
    )));
    sort($perPageOptions);

    /*
     * Windowed page numbers: first, last and ±2 around the current page,
     * with gaps rendered as a non-interactive ellipsis.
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

    $paginator->withQueryString();

    $chevron = static fn (string $path): string => '<svg class="at-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="16" height="16"><path d="' . $path . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path></svg>';
@endphp

@extends('audit-trail::bootstrap.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs d-flex flex-wrap align-items-center gap-2 mb-3 small" aria-label="{{ trans('audit-trail::messages.timeline') }}">
        <a class="at-link text-decoration-none" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link text-decoration-none" href="{{ $tableUrl }}">{{ trans('audit-trail::messages.model_history') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.timeline') }}</span>
    </nav>

    {{-- Record identity: identical to the table view, so switching views
         never looks like it left the record. --}}
    <section class="at-panel card mb-4" aria-labelledby="at-history-heading">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-history-heading">{{ $heading }}</h2>

        <div class="at-panel-body card-body py-2">
            <p class="at-muted small mb-0">
                {{ trans('audit-trail::messages.model_history_type') }}:
                <span class="at-mono">{{ $recordType }}</span>
                <span class="at-muted" aria-hidden="true">·</span>
                {{ trans('audit-trail::messages.record') }}:
                <span class="at-mono">{{ $recordId }}</span>
            </p>
        </div>
    </section>

    @if ($errorBag->isNotEmpty())
        <div class="alert alert-danger at-errors" role="alert">
            <ul class="mb-0 ps-3">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Record-scoped toolbar (bounded: view switch + search + direction + per
         page). One GET form — no JavaScript, fully keyboard usable. --}}
    <section class="at-toolbar card card-body mb-4 py-3" aria-labelledby="at-timeline-controls">
        <h2 id="at-timeline-controls" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        {{-- Opt-in switch: both states are real links (Bootstrap
             btn-group is polish only), the active one marked with aria-current. --}}
        <nav class="at-view-switch btn-group btn-group-sm mb-3" role="group" aria-label="{{ trans('audit-trail::messages.view_mode') }}">
            <a class="at-view-switch-link btn btn-outline-secondary" href="{{ $tableUrl }}">
                {{ trans('audit-trail::messages.view_table') }}
            </a>
            <a class="at-view-switch-link btn btn-outline-secondary" href="{{ $switchUrl('timeline') }}" aria-current="true">
                {{ trans('audit-trail::messages.view_timeline') }}
            </a>
        </nav>

        <form method="get" action="{{ $recordUrl }}" class="at-toolbar-form row g-2 align-items-end" aria-label="{{ trans('audit-trail::messages.filter_form') }}">
            {{-- Keeps the timeline selected when the toolbar is submitted. --}}
            <input type="hidden" name="view" value="timeline">

            <div class="at-field at-field-search col-12 col-md-auto">
                <label class="at-label form-label" for="at-input-search">{{ trans('audit-trail::messages.search') }}</label>
                <input class="at-input form-control form-control-sm" id="at-input-search" type="search"
                       name="{{ $schema['search']['param'] }}" maxlength="255"
                       value="{{ $filters['search'] ?? '' }}"
                       placeholder="{{ trans('audit-trail::messages.search_placeholder') }}">
            </div>

            <div class="at-field col-auto">
                <label class="at-label form-label" for="at-input-sort">{{ trans('audit-trail::messages.sort') }}</label>
                <select class="at-select form-select form-select-sm" id="at-input-sort" name="{{ $schema['sorts']['param'] }}">
                    @foreach ($directions as $option)
                        <option value="{{ $option }}" @selected($sort === $option)>
                            {{ (string) trans('audit-trail::messages.' . ($directionLabels[$option] ?? $option)) }}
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
                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary" href="{{ $recordUrl }}?view=timeline">{{ trans('audit-trail::messages.clear_filters') }}</a>
            </div>
        </form>
    </section>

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
        @if ($days === [])
            {{-- Empty state: audited type, nothing to place on a timeline. --}}
            <div class="at-empty card-body text-center py-5">
                <p class="at-empty-title h6 fw-bold">{{ trans('audit-trail::messages.timeline_empty') }}</p>
                <p class="at-empty-text text-secondary small mb-4">{{ trans('audit-trail::messages.empty_hint') }}</p>
                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary px-4" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
            </div>
        @else
            <div class="at-panel-body card-body p-3 p-md-4">
                {{-- One chronological axis, grouped by day. Ordered list
                     because the order IS the content. --}}
                <ol class="at-timeline list-unstyled mb-0" aria-labelledby="at-history-heading">
                    @foreach ($days as $day)
                        <li class="at-timeline-day mb-4">
                            <h3 class="at-timeline-day-head d-flex flex-wrap align-items-baseline gap-2 h6 fw-bold mb-3">
                                @if ($day['date'] !== '')
                                    <time datetime="{{ $day['date'] }}">{{ $day['label'] }}</time>
                                @else
                                    {{-- Undated rows (created_at is nullable) still
                                         render, in their own localized group. --}}
                                    <span>{{ $day['label'] }}</span>
                                @endif
                                <span class="at-timeline-count badge rounded-pill bg-light text-dark fw-normal">
                                    {{ trans_choice('audit-trail::messages.timeline_day_count', count($day['entries'])) }}
                                </span>
                            </h3>

                            <ol class="at-timeline-entries list-unstyled mb-0">
                                @foreach ($day['entries'] as $entry)
                                    @php
                                        $audit = $entry['audit'];
                                        $badge = $eventBadge($audit->event);
                                        $actor = $actorLabel($audit);
                                        $fields = $audit->changedFieldsView();
                                        $shown = array_slice($fields, 0, 3);
                                        $rest = count($fields) - count($shown);
                                    @endphp
                                    <li class="at-timeline-entry">
                                        <span class="at-timeline-marker" data-at-event="{{ $audit->event }}" aria-hidden="true"></span>

                                        <div class="at-timeline-body">
                                            <p class="at-timeline-head d-flex flex-wrap align-items-center gap-2 mb-1">
                                                {{-- Time: the datetime attribute and the
                                                     visible text share one display timezone. --}}
                                                @if ($entry['time'] !== '')
                                                    <time class="at-timeline-time small text-nowrap" datetime="{{ $entry['time'] }}">
                                                        {{ AuditPresenter::format($audit->created_at) }}
                                                    </time>
                                                @else
                                                    <span class="at-timeline-time at-muted small">
                                                        {{ trans('audit-trail::messages.unknown') }}
                                                    </span>
                                                @endif

                                                {{-- Event: dot + text, never color alone. --}}
                                                <span class="at-badge badge {{ $badge['class'] }}">
                                                    <span class="at-badge-dot" aria-hidden="true"></span>
                                                    {{ $badge['label'] }}
                                                </span>

                                                <span class="at-mono small" style="color:var(--at-muted,#6C757B)">#{{ $audit->id }}</span>
                                            </p>

                                            {{-- Actor. --}}
                                            <p class="at-timeline-actor d-flex align-items-center gap-2 mb-1">
                                                <span class="at-avatar rounded-circle d-inline-flex align-items-center justify-content-center" style="width:1.75rem;height:1.75rem;font-size:.65rem;background:var(--at-accent-bg,rgba(255,150,1,.12));color:var(--at-accent-ink,#9A5B00);font-weight:700" aria-hidden="true">{{ $initials($actor) }}</span>
                                                <span class="at-actor-name fw-semibold small">{{ $actor }}</span>
                                                @if ($audit->user_email)
                                                    <span class="at-actor-sub small" style="color:var(--at-muted,#6C757B)">{{ $audit->user_email }}</span>
                                                @endif
                                            </p>

                                            {{-- Changed-field summary: the same
                                                 visible-field chips the table view renders. --}}
                                            <p class="at-timeline-fields mb-2">
                                                <span class="at-sr-only">{{ trans('audit-trail::messages.changed_fields') }}: </span>
                                                @if ($fields === [])
                                                    <span class="at-muted">—</span>
                                                @else
                                                    <span class="at-chips d-inline-flex flex-wrap gap-1">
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
                                            </p>

                                            {{-- Authorized detail + diff views. --}}
                                            <span class="at-actions d-inline-flex gap-1">
                                                <a class="at-link btn btn-sm btn-outline-primary py-0 px-2" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                                    {{ trans('audit-trail::messages.view_detail') }}
                                                </a>
                                                <a class="at-link btn btn-sm btn-outline-secondary py-0 px-2" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                                                    {{ trans('audit-trail::messages.diff') }}
                                                </a>
                                            </span>
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        </li>
                    @endforeach
                </ol>
            </div>

            @if ($paginator->hasPages())
                {{-- Pagination: Bootstrap pagination component. --}}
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
@endsection
