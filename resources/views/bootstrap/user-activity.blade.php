{{--
    Bootstrap user-activity page (the `/user/{id}/audit-activity` concept).

    The Bootstrap twin of the Tailwind user-activity page: identical data,
    identical identity scoping, identical bounded toolbar (search + sort + per
    page), rendered with Bootstrap classes (card, table, badge, btn,
    row/col, pagination, d-none d-md-block / d-md-none) so both themes render
    the same real activity for one actor identity.

    Rows arrive already validated, sorted, paginated AND scoped to the exact
    resolved user_type + user_id (+ optional guard) by UserActivityController
    through the shared seam (AuditLogQuery::forUser), so this view
    re-encodes no query logic and can never widen to another identity's rows
 Control vocabulary comes from AuditLogQuery::schema; every
    value renders through AuditPresenter + {{ }} escaping. The
    package's own audit-trail-base.css carries the 768px switch, so rendering
    never depends on a host loading Bootstrap CSS.

    The wrapper owns the page <h1> ("Audit Log"); this body adds one <h2> actor
    heading, so the outline stays a single-h1 dashboard with the identity as its
    sub-heading (theming.md).

    Drawer: deliberately absent, matching bootstrap/model-history.blade.php —
    the offcanvas shell + progressive-enhancement script live on the list page
    only. The detail/diff links here are real navigations to the full pages, so
    every control works with or without JavaScript (the theming decision).

    Bounded decisions mirror the Tailwind view: search + sort + per page only;
    no export control (exports the global filtered set, not one actor);
    User column dropped from the row grid (every row is the same identity —
    and: guest/system rows carry a null user_id, so the scope can never
    match them); Model/Record columns stay; the heading label is the cached
     display name, usable after the user is deleted; an identity
    with no entries renders the actor-scoped empty state, not a 404.
--}}
@php
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');

    // Same link degrade as the list/detail pages: with
    // `register_routes = false` the host owns the URIs, so record links fall
    // back to the configured dashboard path instead of throwing.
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

    // The GET toolbar submits to the current activity URL: the browser keeps
    // the path (which carries the user type + id) and replaces only the query,
    // so search/sort/per_page stay scoped to this identity without hidden
    // inputs.
    $activityUrl = app('url')->current();

    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };

    $sortLabels = [
        'newest' => 'sort_newest',
        'oldest' => 'sort_oldest',
        'user' => 'sort_user',
        'model' => 'sort_model',
        'event' => 'sort_event',
    ];

    $sortedColumn = ['newest' => 'date', 'oldest' => 'date', 'user' => 'user', 'model' => 'model', 'event' => 'action'];
    $sortedDirection = $sort === 'newest' ? 'descending' : 'ascending';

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

    // The audited subject of a row, as class basename + record key.
    $recordLabel = static function (Audit $audit): string {
        return class_basename((string) $audit->auditable_type) . ' #' . $audit->auditable_id;
    };

    $rows = $paginator->items();
    $total = $paginator->total();
    $current = $paginator->currentPage();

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
    <nav class="at-breadcrumbs d-flex flex-wrap align-items-center gap-2 mb-3 small" aria-label="{{ trans('audit-trail::messages.user_activity') }}">
        <a class="at-link text-decoration-none" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.user_activity') }}</span>
    </nav>

    {{-- Actor identity: the resolved user type + key (and guard when the
         activity is narrowed to one) this page is scoped to. Showing the exact
         identity reinforces the actor context for an authorized viewer. --}}
    <section class="at-panel card mb-4" aria-labelledby="at-activity-heading">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-activity-heading">{{ $heading }}</h2>

        <div class="at-panel-body card-body py-2">
            <p class="at-muted small mb-0">
                {{ trans('audit-trail::messages.user_activity_type') }}:
                <span class="at-mono">{{ $userType }}</span>
                <span class="at-muted" aria-hidden="true">·</span>
                {{ trans('audit-trail::messages.record') }}:
                <span class="at-mono">{{ $userId }}</span>
                @if ($guard !== null)
                    <span class="at-muted" aria-hidden="true">·</span>
                    {{ trans('audit-trail::messages.user_activity_guard') }}:
                    <span class="at-mono">{{ $guard }}</span>
                @endif
            </p>
            @if ($userEmail !== null)
                {{-- The cached email, denormalized on the entry, so it
                     stays shown even after the related user is deleted. --}}
                <p class="at-muted small mb-0 mt-1">
                    {{ trans('audit-trail::messages.email') }}:
                    <span class="at-mono">{{ $userEmail }}</span>
                </p>
            @endif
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

    {{-- Actor-scoped toolbar (bounded: search + sort + per page). One GET form
         — no JavaScript, fully keyboard usable. --}}
    <section class="at-toolbar card card-body mb-4 py-3" aria-labelledby="at-activity-controls">
        <h2 id="at-activity-controls" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        <form method="get" action="{{ $activityUrl }}" class="at-toolbar-form row g-2 align-items-end" aria-label="{{ trans('audit-trail::messages.filter_form') }}">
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
                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary" href="{{ $activityUrl }}">{{ trans('audit-trail::messages.clear_filters') }}</a>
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
        @if ($rows === [])
            {{-- Actor-scoped empty state: resolved identity, no entries yet
                 (including a user that has since been deleted). --}}
            <div class="at-empty card-body text-center py-5">
                <p class="at-empty-title h6 fw-bold">{{ trans('audit-trail::messages.user_activity_empty') }}</p>
                <p class="at-empty-text text-secondary small mb-4">{{ trans('audit-trail::messages.empty_hint') }}</p>
                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary px-4" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
            </div>
        @else
            {{-- Desktop table (visible from md up) --}}
            <div class="at-table-wrap d-none d-md-block table-responsive">
                <table class="at-list table table-hover table-sm mb-0">
                    <caption class="at-sr-only">{{ $heading }}</caption>
                    <thead>
                        <tr class="table-light">
                            <th scope="col">{{ trans('audit-trail::messages.id') }}</th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'date') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.date') }}
                            </th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'model') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.model') }}
                            </th>
                            <th scope="col">{{ trans('audit-trail::messages.record') }}</th>
                            <th scope="col"@if(($sortedColumn[$sort] ?? null) === 'action') aria-sort="{{ $sortedDirection }}"@endif>
                                {{ trans('audit-trail::messages.action') }}
                            </th>
                            <th scope="col">{{ trans('audit-trail::messages.changed_fields') }}</th>
                            <th scope="col">{{ trans('audit-trail::messages.ip_address') }}</th>
                            <th scope="col"><span class="at-sr-only">{{ trans('audit-trail::messages.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $audit)
                            @php
                                $badge = $eventBadge($audit->event);
                                // Only visible changed fields.
                                $fields = $audit->changedFieldsView();
                                $shown = array_slice($fields, 0, 3);
                                $rest = count($fields) - count($shown);
                            @endphp
                            <tr>
                                <th scope="row" class="at-mono fw-normal">{{ $audit->id }}</th>
                                <td data-label="{{ trans('audit-trail::messages.date') }}" class="text-nowrap">
                                    {{ AuditPresenter::format($audit->created_at) }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.model') }}">
                                    {{ class_basename((string) $audit->auditable_type) }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.record') }}" class="at-mono small">
                                    {{ $audit->auditable_id }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.action') }}">
                                    <span class="at-badge badge {{ $badge['class'] }}">
                                        <span class="at-badge-dot" aria-hidden="true"></span>
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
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
                                <td data-label="{{ trans('audit-trail::messages.actions') }}">
                                    {{-- Every entry links to its authorized detail + diff views. --}}
                                    <span class="at-actions d-inline-flex gap-1">
                                        <a class="at-link btn btn-sm btn-outline-primary py-0 px-2" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                            {{ trans('audit-trail::messages.view_detail') }}
                                        </a>
                                        <a class="at-link btn btn-sm btn-outline-secondary py-0 px-2" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                                            {{ trans('audit-trail::messages.diff') }}
                                        </a>
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile card list (visible below md) — same rows, same actions. --}}
            <ul class="at-cards d-md-none list-unstyled mb-0 p-3">
                @foreach ($rows as $audit)
                    @php
                        $badge = $eventBadge($audit->event);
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
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.model') }}</dt>
                                    <dd class="mb-0">{{ $recordLabel($audit) }}</dd>
                                </div>
                                <div class="col-6">
                                    <dt class="at-card-label text-uppercase fw-bold" style="font-size:.7rem;color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.ip_address') }}</dt>
                                    <dd class="mb-0 at-mono">{{ $audit->ip_address ?: '—' }}</dd>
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
                                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary w-100" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                    {{ trans('audit-trail::messages.view_detail') }}
                                </a>
                                <a class="at-btn at-btn-ghost btn btn-sm btn-outline-secondary w-100" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                                    {{ trans('audit-trail::messages.diff') }}
                                </a>
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>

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
