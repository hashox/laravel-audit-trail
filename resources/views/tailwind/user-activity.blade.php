{{--
    Tailwind user-activity page (`/user/{id}/audit-activity`
    concept).

    "All changes made by one user": the actor-scoped sibling of the list page.
    Rows arrive already validated, sorted, paginated AND scoped to the exact
    resolved user_type + user_id (+ optional guard) by UserActivityController
    through the shared seam (AuditLogQuery::forUser), so this view
    re-encodes no query logic and can never widen to another identity's rows
 Control vocabulary comes from AuditLogQuery::schema; every
    value renders through AuditPresenter + {{ }} escaping.

    Responsive anatomy: a semantic <table> from md up and a card list
    below it — same rows, same presenter calls, same action links — switched by
    the package's own .at-table-wrap/.at-cards CSS (the md: utilities are polish
    for a host that scans package views).

    Each entry links to its authorized detail and diff views through the same
    route-name-prefix links the list page uses, degrading to the configured
    dashboard path when `register_routes = false`.

    The wrapper owns the page <h1> ("Audit Log"); this body adds one <h2> actor
    heading, so the outline stays a single-h1 dashboard with the identity as its
    sub-heading (theming.md).

    Bounded decisions for this feature (mirroring the model-history views):
    - The toolbar carries search + sort + per page only: the identity is already
      pinned to one user type + id (+ guard), so the global list's user/guard
      filters are redundant here and stay on the list page. Both themes match.
    - No export control: exports the global filtered set, not one
      actor's activity, so shipping it here would misrepresent its scope.
    - The User column is dropped from the row grid — every row is the same
      identity, so it would repeat the heading (guest/system labels can
      never appear in these rows anyway; the scope requires a concrete
      user_id). Model/Record columns stay: one actor touches many records.
    - The heading label is the cached display name from the identity's
      most recent entry, so it stays usable after the related user is deleted
      with no cached name it degrades to `#id`.
    - An identity with no entries renders the actor-scoped empty state, not a
      404; the 404 belongs to an unresolvable type or malformed id, which the
      controller settles before this view is reached.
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
    // so search/sort/per_page stay scoped to this identity without extra
    // hidden inputs.
    $activityUrl = app('url')->current();

    // `$errors` is only shared by the session-backed web stack; stay renderable
    // without it (error reporting must not be a fatal).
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

    // Which column the active ordering belongs, for aria-sort.
    $sortedColumn = ['newest' => 'date', 'oldest' => 'date', 'user' => 'user', 'model' => 'model', 'event' => 'action'];
    $sortedDirection = $sort === 'newest' ? 'descending' : 'ascending';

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

    // The identity scope guarantees a concrete user_id on every row, so
    // the Guest/System labels (presentation of an ABSENT identity) can
    // never apply here — which is why the row grid carries no actor column
    // and the heading uses the controller-resolved cached label instead.

    // The audited subject of a row, as class basename + record key.
    $recordLabel = static function (Audit $audit): string {
        return class_basename((string) $audit->auditable_type) . ' #' . $audit->auditable_id;
    };

    $rows = $paginator->items();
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

    // Every pager link keeps the active search/sort parameters (paginator path
    // is already this identity's URL, so paging stays actor-scoped).
    $paginator->withQueryString();

    // Pager chevrons: literal package-owned SVG markup, never request-derived,
    // which is why the views may echo it unescaped (applies to data).
    $chevron = static fn (string $path): string => '<svg class="at-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' . $path . '"></path></svg>';
@endphp

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs" aria-label="{{ trans('audit-trail::messages.user_activity') }}">
        <a class="at-link" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.user_activity') }}</span>
    </nav>

    {{-- Actor identity: the resolved user type + key (and guard when the
         activity is narrowed to one) this page is scoped to. Showing the exact
         identity reinforces the actor context for an already-authorized viewer. --}}
    <section class="at-panel" aria-labelledby="at-activity-heading">
        <h2 class="at-panel-title" id="at-activity-heading">{{ $heading }}</h2>

        <div class="at-panel-body">
            <p class="at-muted mb-0">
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
                <p class="at-muted mb-0 mt-1">
                    {{ trans('audit-trail::messages.email') }}:
                    <span class="at-mono">{{ $userEmail }}</span>
                </p>
            @endif
        </div>
    </section>

    @if ($errorBag->isNotEmpty())
        {{-- A rejected search/sort value is reported as an alert, never
             silently rendered as an empty list. --}}
        <div class="at-errors" role="alert">
            <ul class="m-0 pl-5">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Actor-scoped toolbar (bounded: search + sort + per page). One GET form
         — no JavaScript, fully keyboard usable. --}}
    <section class="at-toolbar" aria-labelledby="at-activity-controls">
        <h2 id="at-activity-controls" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        <form method="get" action="{{ $activityUrl }}" class="at-toolbar-form" aria-label="{{ trans('audit-trail::messages.filter_form') }}">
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
                    @foreach ($schema['sorts']['options'] as $option)
                        <option value="{{ $option }}" @selected($sort === $option)>
                            {{ (string) trans('audit-trail::messages.' . ($sortLabels[$option] ?? $option)) }}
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
                <a class="at-btn at-btn-ghost" href="{{ $activityUrl }}">{{ trans('audit-trail::messages.clear_filters') }}</a>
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
        @if ($rows === [])
            {{-- Actor-scoped empty state: the identity resolved but has no
                 entries yet (or none match the search) — including an identity
                 whose user has since been deleted. Distinct from a 404,
                 which the controller raises only for an unresolvable type or
                 malformed id. --}}
            <div class="at-empty">
                <p class="at-empty-title">{{ trans('audit-trail::messages.user_activity_empty') }}</p>
                <p class="at-empty-text">{{ trans('audit-trail::messages.empty_hint') }}</p>
                <a class="at-btn at-btn-ghost" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
            </div>
        @else
            <div class="at-table-wrap">
                <table class="at-list">
                    <caption>{{ $heading }}</caption>
                    <thead>
                        <tr>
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
                                <th scope="row" class="at-mono font-normal">{{ $audit->id }}</th>
                                <td data-label="{{ trans('audit-trail::messages.date') }}" class="whitespace-nowrap">
                                    {{ AuditPresenter::format($audit->created_at) }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.model') }}">
                                    {{ class_basename((string) $audit->auditable_type) }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.record') }}" class="at-mono">
                                    {{ $audit->auditable_id }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.action') }}">
                                    <span class="at-badge {{ $badge['class'] }}">
                                        <span class="at-badge-dot" aria-hidden="true"></span>
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.changed_fields') }}">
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
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.ip_address') }}" class="at-mono">
                                    {{ $audit->ip_address ?: '—' }}
                                </td>
                                <td data-label="{{ trans('audit-trail::messages.actions') }}">
                                    {{-- Every entry links to its authorized detail + diff views. --}}
                                    <span class="at-actions">
                                        <a class="at-link" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                            {{ trans('audit-trail::messages.view_detail') }}
                                        </a>
                                        <a class="at-link" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                                            {{ trans('audit-trail::messages.diff') }}
                                        </a>
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile card list — same rows, same actions. --}}
            <ul class="at-cards md:hidden list-none m-0 p-4">
                @foreach ($rows as $audit)
                    @php
                        $badge = $eventBadge($audit->event);
                        $fields = $audit->changedFieldsView();
                        $shown = array_slice($fields, 0, 3);
                        $rest = count($fields) - count($shown);
                    @endphp
                    <li class="at-card">
                        <div class="at-card-head">
                            <span class="at-badge {{ $badge['class'] }}">
                                <span class="at-badge-dot" aria-hidden="true"></span>
                                {{ $badge['label'] }}
                            </span>
                            <span class="at-mono at-muted">#{{ $audit->id }}</span>
                        </div>

                        <dl class="at-card-grid">
                            <div>
                                <dt class="at-card-label">{{ trans('audit-trail::messages.date') }}</dt>
                                <dd class="m-0">{{ AuditPresenter::format($audit->created_at) }}</dd>
                            </div>
                            <div>
                                <dt class="at-card-label">{{ trans('audit-trail::messages.model') }}</dt>
                                <dd class="m-0">{{ $recordLabel($audit) }}</dd>
                            </div>
                            <div>
                                <dt class="at-card-label">{{ trans('audit-trail::messages.ip_address') }}</dt>
                                <dd class="m-0 at-mono">{{ $audit->ip_address ?: '—' }}</dd>
                            </div>
                            <div class="col-span-2">
                                <dt class="at-card-label">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                                <dd class="m-0 at-chips">
                                    @foreach ($shown as $field)
                                        <span class="at-chip">{{ $field }}</span>
                                    @endforeach
                                    @if ($rest > 0)
                                        <span class="at-chip at-chip-more">
                                            {{ trans('audit-trail::messages.changed_fields_more', ['count' => (string) $rest]) }}
                                        </span>
                                    @endif
                                </dd>
                            </div>
                        </dl>

                        <span class="at-actions">
                            <a class="at-btn at-btn-ghost" href="{{ $url('show', ['audit' => $audit->id]) }}">
                                {{ trans('audit-trail::messages.view_detail') }}
                            </a>
                            <a class="at-btn at-btn-ghost" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                                {{ trans('audit-trail::messages.diff') }}
                            </a>
                        </span>
                    </li>
                @endforeach
            </ul>

            @if ($paginator->hasPages())
                {{-- Pagination: real links, current page marked with
                     aria-current, unavailable edges rendered disabled rather
                     than as dead links (the theming decision). --}}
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
