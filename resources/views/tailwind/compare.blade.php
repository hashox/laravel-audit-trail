{{--
    Tailwind two-version comparison page (compare two versions,
    V1.2).

    The comparison view mode of the model-history route (`?view=compare`), NOT a
    second surface: ModelHistoryController resolved the same `{type}` allow-list,
    scoped BOTH selected entries through one `forRecord()` + tenant query, and
    re-checked the `view_detail` gate before this view was reached, so nothing
    here can widen the rows or expose a value the diff page would not (and
    the goal "comparison cannot become an alternate data-exposure path"). The
    controller oriented the two versions chronologically and built `$rows` with
    the SAME AuditPresenter the diff component uses, so classification,
    truncation, long-text expanders, JSON viewers, masking
    hidden-field floor behave identically to the normal diff view —
    this view re-encodes none of that logic, it only lays it out.

    Semantics: a version picker (two selects over the record's bounded, in-scope
    entries) plus, once two are chosen, two labeled version cards (base = earlier,
    target = later) and a field-difference table in the shared `at-diff-*`
    markup. Added/removed/modified are distinguishable by text label, glyph and
    hue (never color alone); every value prints through {{ }} escaping on
    plain presenter strings and every label comes from the frozen
    audit-trail::messages.* namespace — no hardcoded English.

    The wrapper owns the page <h1> ("Audit Log"); this body adds the <h2> record
    heading, keeping a single-h1 outline (theming.md).

    Bounded decisions mirror the timeline view: the Table | Timeline | Compare
    switch is three real links (no JavaScript) preserving every active parameter;
    the picker is one GET form so a no-JS host loses nothing (the theming decision); a
    record with fewer than two versions, and a not-yet-chosen pair, render clear
    200 states rather than a 404. The picker lists the most recent versions
    (bound); comparing two versions is a read of the same view-gated data.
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

    // `$errors` is only shared by the session-backed web stack; stay renderable
    // without it (error reporting must not be a fatal).
    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };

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

    // A version card's one-line time: the display-timezone timestamp, or the
    // localized Unknown for an undated row (created_at is nullable).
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

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs" aria-label="{{ trans('audit-trail::messages.compare') }}">
        <a class="at-link" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link" href="{{ $tableUrl }}">{{ trans('audit-trail::messages.model_history') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.compare') }}</span>
    </nav>

    {{-- Record identity: identical to the table/timeline views, so
         switching modes never looks like it left the record. --}}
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
        {{-- A rejected parameter is reported as an alert, never silently
             rendered as an empty comparison. --}}
        <div class="at-errors" role="alert">
            <ul class="m-0 pl-5">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Mode switch (bounded: Table | Timeline | Compare). Three real links, the
         active one marked with aria-current; none depends on script. --}}
    <section class="at-toolbar" aria-labelledby="at-compare-controls">
        <h2 id="at-compare-controls" class="at-sr-only">{{ trans('audit-trail::messages.view_mode') }}</h2>

        <nav class="at-view-switch" aria-label="{{ trans('audit-trail::messages.view_mode') }}">
            <a class="at-view-switch-link" href="{{ $tableUrl }}">
                {{ trans('audit-trail::messages.view_table') }}
            </a>
            <a class="at-view-switch-link" href="{{ $switchUrl('timeline') }}">
                {{ trans('audit-trail::messages.view_timeline') }}
            </a>
            <a class="at-view-switch-link" href="{{ $switchUrl('compare') }}" aria-current="true">
                {{ trans('audit-trail::messages.view_compare') }}
            </a>
        </nav>
    </section>

    {{-- Version picker ("select two audit entries"): one GET form, two
         selects over the record's bounded in-scope versions, no JavaScript. --}}
    <section class="at-panel at-compare-picker" aria-labelledby="at-compare-picker">
        <h2 class="at-panel-title" id="at-compare-picker">{{ trans('audit-trail::messages.compare_picker') }}</h2>

        <div class="at-panel-body">
            @if (! $hasTwoVersions)
                {{-- Fewer than two in-scope versions: a clear 200 state, never a
                     404 (the record is audited, it just has nothing to compare). --}}
                <p class="at-empty-title at-compare-few">{{ trans('audit-trail::messages.compare_few_versions') }}</p>
            @else
                <form method="get" action="{{ $recordUrl }}" class="at-toolbar-form" aria-label="{{ trans('audit-trail::messages.compare_picker') }}">
                    {{-- Keeps the comparison selected when the picker is submitted. --}}
                    <input type="hidden" name="view" value="compare">

                    <div class="at-field">
                        <label class="at-label" for="at-compare-from">{{ trans('audit-trail::messages.compare_first') }}</label>
                        <select class="at-select" id="at-compare-from" name="from">
                            <option value="">{{ $dash }}</option>
                            @foreach ($versions as $version)
                                <option value="{{ $version['id'] }}" @selected(($fromId ?? null) === $version['id'])>
                                    {{ $version['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="at-field">
                        <label class="at-label" for="at-compare-to">{{ trans('audit-trail::messages.compare_second') }}</label>
                        <select class="at-select" id="at-compare-to" name="to">
                            <option value="">{{ $dash }}</option>
                            @foreach ($versions as $version)
                                <option value="{{ $version['id'] }}" @selected(($toId ?? null) === $version['id'])>
                                    {{ $version['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="at-actions items-end">
                        <button class="at-btn at-btn-primary" type="submit">{{ trans('audit-trail::messages.compare_submit') }}</button>
                    </div>
                </form>
            @endif
        </div>
    </section>

    @if ($prompt)
        {{-- Not-yet-chosen state (200): landing on the mode is not an error. --}}
        <div class="at-panel">
            <div class="at-empty">
                <p class="at-empty-title at-compare-prompt">{{ trans('audit-trail::messages.compare_select_prompt') }}</p>
            </div>
        </div>
    @else
        @php
            $olderBadge = $eventBadge($older->event);
            $newerBadge = $eventBadge($newer->event);
        @endphp

        {{-- The two labeled versions being compared. Naming both points in time
             is the mitigation for the known risk "non-adjacent versions mistaken
             for a direct transition": the reader sees exactly which two entries
             these are and that each links to its own detail/diff. --}}
        <section class="at-compare-versions" aria-labelledby="at-compare-versions-head">
            <h2 id="at-compare-versions-head" class="at-sr-only">{{ trans('audit-trail::messages.compare') }}</h2>

            @foreach ([['side' => 'compare_base', 'audit' => $older, 'badge' => $olderBadge],
                       ['side' => 'compare_target', 'audit' => $newer, 'badge' => $newerBadge]] as $side)
                <article class="at-panel at-compare-version at-compare-version-{{ $side['side'] }}" aria-label="{{ trans('audit-trail::messages.' . $side['side']) }}">
                    <h3 class="at-panel-title">
                        {{ trans('audit-trail::messages.' . $side['side']) }}
                        <span class="at-mono at-muted">#{{ $side['audit']->id }}</span>
                    </h3>

                    <div class="at-panel-body">
                        <dl class="at-dl">
                            <div class="at-dl-row">
                                <dt class="at-dt">{{ trans('audit-trail::messages.action') }}</dt>
                                <dd class="at-dd">
                                    <span class="at-badge {{ $side['badge']['class'] }}">
                                        <span class="at-badge-dot" aria-hidden="true"></span>
                                        {{ $side['badge']['label'] }}
                                    </span>
                                </dd>
                            </div>
                            <div class="at-dl-row">
                                <dt class="at-dt">{{ trans('audit-trail::messages.date') }}</dt>
                                <dd class="at-dd">{{ $versionTime($side['audit']) }}</dd>
                            </div>
                            <div class="at-dl-row">
                                <dt class="at-dt">{{ trans('audit-trail::messages.user') }}</dt>
                                <dd class="at-dd">{{ $actorLabel($side['audit']) }}</dd>
                            </div>
                        </dl>

                        {{-- Parity: each compared version still links to its
                             own authorized detail + diff views. --}}
                        <span class="at-actions">
                            <a class="at-link" href="{{ $url('show', ['audit' => $side['audit']->id]) }}">
                                {{ trans('audit-trail::messages.view_detail') }}
                            </a>
                            <a class="at-link" href="{{ $url('diff', ['audit' => $side['audit']->id]) }}">
                                {{ trans('audit-trail::messages.diff') }}
                            </a>
                        </span>
                    </div>
                </article>
            @endforeach
        </section>

        {{-- Scope note (known risk mitigation): the comparison is between two
             captured versions, not a single transition. --}}
        <p class="at-compare-note at-muted">{{ trans('audit-trail::messages.compare_note') }}</p>

        {{-- The field-difference table, in the shared at-diff-*
             markup the diff component uses, over the presenter rows the
             controller built. Old = base version, new = target version. --}}
        <section class="at-panel" aria-labelledby="at-compare-table">
            <h2 class="at-panel-title" id="at-compare-table">{{ trans('audit-trail::messages.compare_differences') }}</h2>

            <div class="at-panel-body">
                <div class="at-diff-scroll">
                    @if ($rows === [])
                        <p class="at-diff-empty at-compare-same">{{ trans('audit-trail::messages.compare_no_difference') }}</p>
                    @else
                        <table class="at-diff at-compare-table"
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
                                        // A long plain-text value always shows the
                                        // clipped preview; the detail context exposes the full text.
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
                                                {{-- Pretty JSON is always the full value --}}
                                                <pre class="at-diff-json"><code>{{ $row['old'] }}</code></pre>
                                            @else
                                                {{ $preview($row['old']) }}
                                            @endif

                                            @if ($row['is_long_old'] && ! $oldIsJson)
                                                {{-- Expandable long text; <details> is
                                                     keyboard-operable with no JavaScript --}}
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
