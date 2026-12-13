{{--
    Tailwind timeline page (timeline view, v1.2).

    The chronological view mode of the model-history route (`?view=timeline`),
    NOT a second surface: ModelHistoryController resolved the same `{type}`
    allow-list, the same `forRecord()` type+id scope, the same login + `view`
    gate, the same tenant predicate and the same pagination before this view was
    reached, so nothing here can widen the rows. Entries arrive already
    ordered on the `created_at` axis by AuditLogQuery::chronological() and
    already bucketed into day groups by the controller — in the same display
    timezone AuditPresenter::format() renders each time in — so this view
    re-encodes no query logic and no calendar math (and the "timezone ordering appears incorrect" risk).

    Semantics: an ordered list of days (`<ol class="at-timeline">`), each day an
    `<h3>` heading with a machine-readable `<time datetime>` plus its entry
    count, each entry a list item carrying time, event badge, actor, the
    changed-field summary and its authorized detail + diff links. Order is
    meaningful, hence `<ol>`; the marker dot is decorative (aria-hidden) and the
    event is never conveyed by color alone — the badge carries a dot AND a text
    label.

    Responsive anatomy: one single-column rail that is already the
    narrowest useful layout, so mobile and desktop render the SAME markup — the
    package's .at-timeline* CSS only tightens paddings below 768px. No table/card
    duplication is needed here (unlike the table view) and no framework CSS or JS
    is required (the theming decision).

    The wrapper owns the page <h1> ("Audit Log"); this body adds the <h2> record
    heading and one <h3> per day, keeping a single-h1 outline (theming.md).

    Bounded decisions for this feature:
    - The view switch (Table | Timeline) is two real links, never JavaScript:
      each carries the full active query string and only changes `view`, so
      search/sort/per_page/page survive the switch and a no-JS host loses
      nothing (the theming decision).
    - The direction control offers ONLY the two chronological keys
      (AuditLogQuery::TIMELINE_DIRECTIONS); `user`/`model`/`event` are valid list
      orderings but cannot be a time axis, so they are not offered here and the
      controller degraded them to newest-first before this view was reached.
    - Toolbar = view switch + search + direction + per page, mirroring the table
      view's bounded toolbar; no export control (exports
      the global filtered set, not one record's history).
    - A day group is page-scoped: a day spanning a page boundary repeats its
      heading on the next page rather than loading the whole history.
    - An audited record with no entries renders the timeline empty state as a
      200, exactly like the table view's empty state — never a 404.
--}}
@php
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');

    // Same link degrade as the list/detail/history pages: with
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

    // The GET toolbar submits to the current record URL: the browser keeps the
    // path (which carries the type + id) and replaces only the query, so the
    // hidden `view=timeline` input below is what keeps the timeline selected.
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

    // `$errors` is only shared by the session-backed web stack; stay renderable
    // without it (error reporting must not be a fatal).
    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };

    // The timeline's only two orderings (AuditLogQuery::TIMELINE_DIRECTIONS),
    // labeled with the frozen option keys.
    $directionLabels = ['newest' => 'sort_newest', 'oldest' => 'sort_oldest'];

    /*
     * Badge vocabulary: hue + leading dot + translated text, so the event
     * type is never distinguishable by color alone. A custom event name
     * is data, rendered as stored inside a neutral badge.
     */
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

    // An absent actor is System or Guest by request source; a stored user
    // id without a name degrades to Unknown instead of an empty line.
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

    $total = $paginator->total();
    $current = $paginator->currentPage();

    // Page-size options: the documented steps, capped by schema max_size,
    // plus whatever size is actually in effect.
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

    // Every pager link keeps the active search/direction/view parameters
    // (paginator path is already this record's URL, so paging stays scoped).
    $paginator->withQueryString();

    // Pager chevrons: literal package-owned SVG markup, never request-derived,
    // which is why the views may echo it unescaped (applies to data).
    $chevron = static fn (string $path): string => '<svg class="at-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' . $path . '"></path></svg>';
@endphp

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs" aria-label="{{ trans('audit-trail::messages.timeline') }}">
        <a class="at-link" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link" href="{{ $tableUrl }}">{{ trans('audit-trail::messages.model_history') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.timeline') }}</span>
    </nav>

    {{-- Record identity: the resolved type + key this timeline is scoped
         to — identical to the table view, so the switch never looks like it left
         the record. --}}
    <section class="at-panel" aria-labelledby="at-history-heading">
        <h2 class="at-panel-title" id="at-history-heading">{{ $heading }}</h2>

        <div class="at-panel-body">
            <p class="at-muted mb-0">
                {{ trans('audit-trail::messages.model_history_type') }}:
                <span class="at-mono">{{ $recordType }}</span>
                <span class="at-muted" aria-hidden="true">·</span>
                {{ trans('audit-trail::messages.record') }}:
                <span class="at-mono">{{ $recordId }}</span>
            </p>
        </div>
    </section>

    @if ($errorBag->isNotEmpty())
        {{-- A rejected search/direction value is reported as an alert,
             never silently rendered as an empty timeline. --}}
        <div class="at-errors" role="alert">
            <ul class="m-0 pl-5">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Record-scoped toolbar (bounded: view switch + search + direction + per
         page). One GET form — no JavaScript, fully keyboard usable. --}}
    <section class="at-toolbar" aria-labelledby="at-timeline-controls">
        <h2 id="at-timeline-controls" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        {{-- Opt-in switch: both states are real links, the active one is
             marked with aria-current, and neither depends on script. --}}
        <nav class="at-view-switch" aria-label="{{ trans('audit-trail::messages.view_mode') }}">
            <a class="at-view-switch-link" href="{{ $tableUrl }}">
                {{ trans('audit-trail::messages.view_table') }}
            </a>
            <a class="at-view-switch-link" href="{{ $switchUrl('timeline') }}" aria-current="true">
                {{ trans('audit-trail::messages.view_timeline') }}
            </a>
        </nav>

        <form method="get" action="{{ $recordUrl }}" class="at-toolbar-form" aria-label="{{ trans('audit-trail::messages.filter_form') }}">
            {{-- Keeps the timeline selected when the toolbar is submitted. --}}
            <input type="hidden" name="view" value="timeline">

            <div class="at-field at-field-search">
                <label class="at-label" for="at-input-search">{{ trans('audit-trail::messages.search') }}</label>
                <input class="at-input" id="at-input-search" type="search"
                       name="{{ $schema['search']['param'] }}" maxlength="255"
                       value="{{ $filters['search'] ?? '' }}"
                       placeholder="{{ trans('audit-trail::messages.search_placeholder') }}">
            </div>

            <div class="at-field">
                <label class="at-label" for="at-input-sort">{{ trans('audit-trail::messages.sort') }}</label>
                <select class="at-select" id="at-input-sort" name="{{ $schema['sorts']['param'] }}">
                    @foreach ($directions as $option)
                        <option value="{{ $option }}" @selected($sort === $option)>
                            {{ (string) trans('audit-trail::messages.' . ($directionLabels[$option] ?? $option)) }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="at-field">
                <label class="at-label" for="at-input-per-page">{{ trans('audit-trail::messages.per_page') }}</label>
                <select class="at-select" id="at-input-per-page" name="{{ $schema['pagination']['size_param'] }}">
                    @foreach ($perPageOptions as $size)
                        <option value="{{ $size }}" @selected($perPage === (int) $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>

            <div class="at-actions items-end">
                <button class="at-btn at-btn-primary" type="submit">{{ trans('audit-trail::messages.apply') }}</button>
                <a class="at-btn at-btn-ghost" href="{{ $recordUrl }}?view=timeline">{{ trans('audit-trail::messages.clear_filters') }}</a>
            </div>
        </form>
    </section>

    @if ($total > 0)
        {{-- Result counts straight from the paginator (server truth). --}}
        <p class="at-results">
            {{ trans('audit-trail::messages.showing_entries', [
                'from' => (string) $paginator->firstItem(),
                'to' => (string) $paginator->lastItem(),
                'total' => (string) $total,
            ]) }}
        </p>
    @endif

    <div class="at-panel">
        @if ($days === [])
            {{-- Empty state: the type is audited but this record has no
                 entries to place on a timeline (or none match the search).
                 Distinct from the controller's generic 404 for a non-audited
                 type, which is raised before any view renders. --}}
            <div class="at-empty">
                <p class="at-empty-title">{{ trans('audit-trail::messages.timeline_empty') }}</p>
                <p class="at-empty-text">{{ trans('audit-trail::messages.empty_hint') }}</p>
                <a class="at-btn at-btn-ghost" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
            </div>
        @else
            <div class="at-panel-body">
                {{-- One chronological axis, grouped by day. Ordered list
                     because the order IS the content. --}}
                <ol class="at-timeline" aria-labelledby="at-history-heading">
                    @foreach ($days as $day)
                        <li class="at-timeline-day">
                            <h3 class="at-timeline-day-head">
                                @if ($day['date'] !== '')
                                    <time datetime="{{ $day['date'] }}">{{ $day['label'] }}</time>
                                @else
                                    {{-- Undated rows (created_at is nullable) still
                                         render, in their own localized group. --}}
                                    <span>{{ $day['label'] }}</span>
                                @endif
                                <span class="at-timeline-count">
                                    {{ trans_choice('audit-trail::messages.timeline_day_count', count($day['entries'])) }}
                                </span>
                            </h3>

                            <ol class="at-timeline-entries">
                                @foreach ($day['entries'] as $entry)
                                    @php
                                        $audit = $entry['audit'];
                                        $badge = $eventBadge($audit->event);
                                        $actor = $actorLabel($audit);
                                        // Only visible changed fields.
                                        $fields = $audit->changedFieldsView();
                                        $shown = array_slice($fields, 0, 3);
                                        $rest = count($fields) - count($shown);
                                    @endphp
                                    <li class="at-timeline-entry">
                                        <span class="at-timeline-marker" data-at-event="{{ $audit->event }}" aria-hidden="true"></span>

                                        <div class="at-timeline-body">
                                            <p class="at-timeline-head">
                                                {{-- Time: the datetime attribute and the
                                                     visible text are the same display timezone. --}}
                                                @if ($entry['time'] !== '')
                                                    <time class="at-timeline-time" datetime="{{ $entry['time'] }}">
                                                        {{ AuditPresenter::format($audit->created_at) }}
                                                    </time>
                                                @else
                                                    <span class="at-timeline-time at-muted">
                                                        {{ trans('audit-trail::messages.unknown') }}
                                                    </span>
                                                @endif

                                                {{-- Event: dot + text, never color alone. --}}
                                                <span class="at-badge {{ $badge['class'] }}">
                                                    <span class="at-badge-dot" aria-hidden="true"></span>
                                                    {{ $badge['label'] }}
                                                </span>

                                                <span class="at-mono at-muted">#{{ $audit->id }}</span>
                                            </p>

                                            {{-- Actor. --}}
                                            <p class="at-timeline-actor">
                                                <span class="at-avatar" aria-hidden="true">{{ $initials($actor) }}</span>
                                                <span class="at-actor-name">{{ $actor }}</span>
                                                @if ($audit->user_email)
                                                    <span class="at-actor-sub">{{ $audit->user_email }}</span>
                                                @endif
                                            </p>

                                            {{-- Changed-field summary: the same
                                                 visible-field chips the table view renders. --}}
                                            <p class="at-timeline-fields">
                                                <span class="at-sr-only">{{ trans('audit-trail::messages.changed_fields') }}: </span>
                                                @if ($fields === [])
                                                    <span class="at-muted">—</span>
                                                @else
                                                    <span class="at-chips">
                                                        @foreach ($shown as $field)
                                                            <span class="at-chip">{{ $field }}</span>
                                                        @endforeach
                                                        @if ($rest > 0)
                                                            <span class="at-chip at-chip-more">
                                                                {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                                            </span>
                                                        @endif
                                                    </span>
                                                @endif
                                            </p>

                                            {{-- Authorized detail + diff views. --}}
                                            <span class="at-actions">
                                                <a class="at-link" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                                    {{ trans('audit-trail::messages.view_detail') }}
                                                </a>
                                                <a class="at-link" href="{{ $url('diff', ['audit' => $audit->id]) }}">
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
                {{-- Pagination: large histories stay paged, with real
                     links, aria-current on the current page and disabled edges
                     instead of dead links (the theming decision). --}}
                <nav class="at-pager" aria-label="{{ trans('audit-trail::messages.pagination') }}">
                    <ol class="at-pager-list">
                        <li>
                            @if ($current <= 1)
                                <span class="at-pager-link" aria-disabled="true">
                                    {!! $chevron('M15 6l-6 6 6 6') !!}
                                    {{ trans('audit-trail::messages.previous_page') }}
                                </span>
                            @else
                                <a class="at-pager-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">
                                    {!! $chevron('M15 6l-6 6 6 6') !!}
                                    <span class="at-sr-only">{{ trans('audit-trail::messages.previous_page') }}</span>
                                </a>
                            @endif
                        </li>

                        @foreach ($pageWindow($current, $paginator->lastPage()) as $page)
                            @if ($page === 'gap')
                                <li aria-hidden="true"><span class="at-pager-link" tabindex="-1">…</span></li>
                            @elseif ($page === $current)
                                <li>
                                    <span class="at-pager-link" aria-current="page">
                                        <span class="at-sr-only">
                                            {{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}
                                        </span>
                                        <span aria-hidden="true">{{ $page }}</span>
                                    </span>
                                </li>
                            @else
                                <li>
                                    <a class="at-pager-link" href="{{ $paginator->url($page) }}"
                                       aria-label="{{ trans('audit-trail::messages.page_number', ['page' => (string) $page]) }}">
                                        {{ $page }}
                                    </a>
                                </li>
                            @endif
                        @endforeach

                        <li>
                            @if ($paginator->hasMorePages())
                                <a class="at-pager-link" href="{{ $paginator->nextPageUrl() }}" rel="next">
                                    {!! $chevron('M9 6l6 6-6 6') !!}
                                    <span class="at-sr-only">{{ trans('audit-trail::messages.next_page') }}</span>
                                </a>
                            @else
                                <span class="at-pager-link" aria-disabled="true">
                                    {!! $chevron('M9 6l6 6-6 6') !!}
                                    {{ trans('audit-trail::messages.next_page') }}
                                </span>
                            @endif
                        </li>
                    </ol>
                </nav>
            @endif
        @endif
    </div>
@endsection
