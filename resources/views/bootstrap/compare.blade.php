{{--
    Bootstrap two-version comparison page (compare two versions,
    V1.2).

    The Bootstrap twin of the Tailwind comparison: identical data (the same
    `$versions`, `$older`/`$newer` and presenter-built `$rows` computed once by
    ModelHistoryController), identical chronological orientation and identical
    link set, rendered with Bootstrap classes (card, badge, btn, row/col,
    small, table-responsive) as additive polish — the package's own .at-diff* /
    .at-panel rules in audit-trail-base.css carry the layout, so this page renders
    correctly in a host that loads no Bootstrap CSS at all (the theming decision) and
    needs no Bootstrap JS.

    Like the timeline it is a *view mode of the model-history route*
    (`?view=compare`): the controller resolved the `{type}` allow-list, scoped
    BOTH selected entries through one forRecord() + tenant query and re-checked
    the `view_detail` gate, so this view can never widen the rows or expose a
    value the diff page would not (and the goal "comparison cannot become an
    alternate data-exposure path"). Added/removed/modified stay distinguishable
    by text label + glyph + hue (never color alone); every value prints
    through {{ }} escaping on plain presenter strings and every label
    comes from the frozen audit-trail::messages.* namespace.

    The wrapper owns the page <h1> ("Audit Log"); this body adds the <h2> record
    heading (theming.md).

    Bounded decisions mirror the Tailwind view exactly: the Table | Timeline
    | Compare switch is three real links preserving every active parameter; the
    picker is one GET form (no JavaScript); a record with fewer than two versions
    and a not-yet-chosen pair render clear 200 states rather than a 404.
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

    // The GET picker submits to the current record URL; the hidden
    // `view=compare` input below is what keeps the comparison selected.
    $recordUrl = app('url')->current();

    /*
     * View-switch URLs: every active parameter is preserved and only `view`
     * changes — null drops it (the table view is the default, so the cleaner URL
     * wins). Real links, no JavaScript (the theming decision).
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

    $versionTime = static function (Audit $audit): string {
        return $audit->created_at !== null
            ? AuditPresenter::format($audit->created_at)
            : (string) trans('audit-trail::messages.unknown');
    };

    $versions = $versions ?? [];
    $prompt = $prompt ?? true;
    $rows = $rows ?? [];
    $older = $older ?? null;
    $newer = $newer ?? null;
    $hasTwoVersions = count($versions) >= 2;
    $dash = '—';
@endphp

@extends('audit-trail::bootstrap.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs d-flex flex-wrap align-items-center gap-2 mb-3 small" aria-label="{{ trans('audit-trail::messages.compare') }}">
        <a class="at-link text-decoration-none" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link text-decoration-none" href="{{ $tableUrl }}">{{ trans('audit-trail::messages.model_history') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.compare') }}</span>
    </nav>

    {{-- Record identity: identical to the table/timeline views, so
         switching modes never looks like it left the record. --}}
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

    {{-- Mode switch (bounded: Table | Timeline | Compare). Bootstrap btn-group is
         polish only; the active one is marked with aria-current. --}}
    <section class="at-toolbar card card-body mb-4 py-3" aria-labelledby="at-compare-controls">
        <h2 id="at-compare-controls" class="at-sr-only">{{ trans('audit-trail::messages.view_mode') }}</h2>

        <nav class="at-view-switch btn-group btn-group-sm" role="group" aria-label="{{ trans('audit-trail::messages.view_mode') }}">
            <a class="at-view-switch-link btn btn-outline-secondary" href="{{ $tableUrl }}">
                {{ trans('audit-trail::messages.view_table') }}
            </a>
            <a class="at-view-switch-link btn btn-outline-secondary" href="{{ $switchUrl('timeline') }}">
                {{ trans('audit-trail::messages.view_timeline') }}
            </a>
            <a class="at-view-switch-link btn btn-outline-secondary" href="{{ $switchUrl('compare') }}" aria-current="true">
                {{ trans('audit-trail::messages.view_compare') }}
            </a>
        </nav>
    </section>

    {{-- Version picker ("select two audit entries"): one GET form, two
         selects over the record's bounded in-scope versions, no JavaScript. --}}
    <section class="at-panel at-compare-picker card mb-4" aria-labelledby="at-compare-picker">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-compare-picker">{{ trans('audit-trail::messages.compare_picker') }}</h2>

        <div class="at-panel-body card-body">
            @if (! $hasTwoVersions)
                {{-- Fewer than two in-scope versions: a clear 200 state, never a
                     404 (the record is audited, it just has nothing to compare). --}}
                <p class="at-empty-title at-compare-few fw-semibold mb-0">{{ trans('audit-trail::messages.compare_few_versions') }}</p>
            @else
                <form method="get" action="{{ $recordUrl }}" class="at-toolbar-form row g-2 align-items-end" aria-label="{{ trans('audit-trail::messages.compare_picker') }}">
                    {{-- Keeps the comparison selected when the picker is submitted. --}}
                    <input type="hidden" name="view" value="compare">

                    <div class="at-field col-12 col-md">
                        <label class="at-label form-label" for="at-compare-from">{{ trans('audit-trail::messages.compare_first') }}</label>
                        <select class="at-select form-select form-select-sm" id="at-compare-from" name="from">
                            <option value="">{{ $dash }}</option>
                            @foreach ($versions as $version)
                                <option value="{{ $version['id'] }}" @selected(($fromId ?? null) === $version['id'])>
                                    {{ $version['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="at-field col-12 col-md">
                        <label class="at-label form-label" for="at-compare-to">{{ trans('audit-trail::messages.compare_second') }}</label>
                        <select class="at-select form-select form-select-sm" id="at-compare-to" name="to">
                            <option value="">{{ $dash }}</option>
                            @foreach ($versions as $version)
                                <option value="{{ $version['id'] }}" @selected(($toId ?? null) === $version['id'])>
                                    {{ $version['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="at-actions col-12 col-md-auto d-flex align-items-end">
                        <button class="at-btn at-btn-primary btn btn-sm btn-primary" type="submit">{{ trans('audit-trail::messages.compare_submit') }}</button>
                    </div>
                </form>
            @endif
        </div>
    </section>

    @if ($prompt)
        {{-- Not-yet-chosen state (200): landing on the mode is not an error. --}}
        <div class="at-panel card">
            <div class="at-empty card-body text-center py-5">
                <p class="at-empty-title at-compare-prompt h6 fw-bold mb-0">{{ trans('audit-trail::messages.compare_select_prompt') }}</p>
            </div>
        </div>
    @else
        @php
            $olderBadge = $eventBadge($older->event);
            $newerBadge = $eventBadge($newer->event);
        @endphp

        {{-- The two labeled versions being compared. Naming both points in time
             is the mitigation for the known risk "non-adjacent versions mistaken
             for a direct transition". --}}
        <section class="at-compare-versions row g-3 mb-3" aria-labelledby="at-compare-versions-head">
            <h2 id="at-compare-versions-head" class="at-sr-only">{{ trans('audit-trail::messages.compare') }}</h2>

            @foreach ([['side' => 'compare_base', 'audit' => $older, 'badge' => $olderBadge],
                       ['side' => 'compare_target', 'audit' => $newer, 'badge' => $newerBadge]] as $side)
                <article class="at-panel at-compare-version at-compare-version-{{ $side['side'] }} card col-12 col-md-6" aria-label="{{ trans('audit-trail::messages.' . $side['side']) }}">
                    <h3 class="at-panel-title card-header fw-semibold py-2 d-flex flex-wrap align-items-baseline gap-2">
                        {{ trans('audit-trail::messages.' . $side['side']) }}
                        <span class="at-mono at-muted small">#{{ $side['audit']->id }}</span>
                    </h3>

                    <div class="at-panel-body card-body">
                        <dl class="at-dl row g-2 mb-2">
                            <div class="at-dl-row col-12">
                                <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.action') }}</dt>
                                <dd class="at-dd mb-0">
                                    <span class="at-badge badge {{ $side['badge']['class'] }}">
                                        <span class="at-badge-dot" aria-hidden="true"></span>
                                        {{ $side['badge']['label'] }}
                                    </span>
                                </dd>
                            </div>
                            <div class="at-dl-row col-12">
                                <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.date') }}</dt>
                                <dd class="at-dd mb-0">{{ $versionTime($side['audit']) }}</dd>
                            </div>
                            <div class="at-dl-row col-12">
                                <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.user') }}</dt>
                                <dd class="at-dd mb-0">{{ $actorLabel($side['audit']) }}</dd>
                            </div>
                        </dl>

                        {{-- Parity: each compared version still links to its
                             own authorized detail + diff views. --}}
                        <span class="at-actions d-inline-flex gap-1">
                            <a class="at-link btn btn-sm btn-outline-primary py-0 px-2" href="{{ $url('show', ['audit' => $side['audit']->id]) }}">
                                {{ trans('audit-trail::messages.view_detail') }}
                            </a>
                            <a class="at-link btn btn-sm btn-outline-secondary py-0 px-2" href="{{ $url('diff', ['audit' => $side['audit']->id]) }}">
                                {{ trans('audit-trail::messages.diff') }}
                            </a>
                        </span>
                    </div>
                </article>
            @endforeach
        </section>

        {{-- Scope note (known risk mitigation): the comparison is between two
             captured versions, not a single transition. --}}
        <p class="at-compare-note at-muted small mb-3">{{ trans('audit-trail::messages.compare_note') }}</p>

        {{-- The field-difference table, in the shared at-diff-*
             markup the diff component uses, over the presenter rows the
             controller built. Old = base version, new = target version. --}}
        <section class="at-panel card" aria-labelledby="at-compare-table">
            <h2 class="at-panel-title card-header fw-semibold py-2" id="at-compare-table">{{ trans('audit-trail::messages.compare_differences') }}</h2>

            <div class="at-panel-body card-body">
                <div class="at-diff-scroll table-responsive">
                    @if ($rows === [])
                        <p class="at-diff-empty at-compare-same mb-0">{{ trans('audit-trail::messages.compare_no_difference') }}</p>
                    @else
                        <table class="at-diff at-compare-table table table-sm mb-0"
                               data-at-compare-from="{{ $older->id }}" data-at-compare-to="{{ $newer->id }}">
                            <caption>
                                {{ trans('audit-trail::messages.compare_caption', [
                                    'from' => (string) $older->id,
                                    'to' => (string) $newer->id,
                                ]) }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ trans('audit-trail::messages.field') }}</th>
                                    <th scope="col">{{ trans('audit-trail::messages.change') }}</th>
                                    <th scope="col">{{ trans('audit-trail::messages.old_value') }}</th>
                                    <th scope="col">{{ trans('audit-trail::messages.new_value') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    @php
                                        $oldIsJson = AuditPresenter::looksLikeJsonValue($row['raw_old']);
                                        $newIsJson = AuditPresenter::looksLikeJsonValue($row['raw_new']);
                                        $preview = static fn (string $text): string => AuditPresenter::truncate($text);
                                    @endphp
                                    <tr class="at-diff-{{ $row['kind'] }} at-compare-row">
                                        <td class="at-diff-field" data-label="{{ trans('audit-trail::messages.field') }}">{{ $row['field'] }}</td>
                                        <td data-label="{{ trans('audit-trail::messages.change') }}">
                                            <span class="at-diff-kind">{{ $row['kind_label'] }}</span>
                                            <span class="at-sr-only">
                                                {{ trans('audit-trail::messages.change_kind') }}: {{ $row['kind_label'] }}
                                            </span>
                                        </td>
                                        <td class="at-diff-old" data-label="{{ trans('audit-trail::messages.old_value') }}">
                                            @if ($oldIsJson)
                                                <pre class="at-diff-json"><code>{{ $row['old'] }}</code></pre>
                                            @else
                                                {{ $preview($row['old']) }}
                                            @endif

                                            @if ($row['is_long_old'] && ! $oldIsJson)
                                                <details class="at-diff-long">
                                                    <summary>{{ trans('audit-trail::messages.show_full_value') }}</summary>
                                                    <div class="at-diff-long-full">{{ $row['old'] }}</div>
                                                </details>
                                            @endif
                                        </td>
                                        <td class="at-diff-new" data-label="{{ trans('audit-trail::messages.new_value') }}">
                                            @if ($newIsJson)
                                                <pre class="at-diff-json"><code>{{ $row['new'] }}</code></pre>
                                            @else
                                                {{ $preview($row['new']) }}
                                            @endif

                                            @if ($row['is_long_new'] && ! $newIsJson)
                                                <details class="at-diff-long">
                                                    <summary>{{ trans('audit-trail::messages.show_full_value') }}</summary>
                                                    <div class="at-diff-long-full">{{ $row['new'] }}</div>
                                                </details>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </section>
    @endif
@endsection
