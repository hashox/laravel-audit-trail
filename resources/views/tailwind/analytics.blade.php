{{--
    Tailwind analytics page (widgets, bulk change
    detection, anomaly rules, v2.0).

    Renders the bounded report BuildAuditAnalytics produced for the resolved
    window: the five aggregate widgets (most active users, most changed
    models, changes per day, failed events, top IP addresses) and the
    explainable anomaly signals. This view re-encodes NO query logic and no
    thresholds — every number arrives aggregated, tenant-scoped and bounded
    (top_n / sample_limit) from the action, and every signal carries the rule
    `params` that produced it, which this page renders as a translated
    explanation sentence ("configurable and explainable").

    Not a SIEM, not real-time streaming, not machine learning (all explicitly
    out of scope): the explanation sentences describe plain counters over the
    stored rows and the exact rule parameters behind them, and never claim
    detection beyond that. Actor emails arrive already masked by the action
    every value renders through {{ }} escaping.

    The toolbar is one GET form carrying the bounded window (date_from /
    date_to through the shared vocabulary in $schema) — no JavaScript,
    fully keyboard usable. Wider-than-allowed spans are rejected upstream by
    the action and surface through the error bag, never truncated.

    The wrapper owns the page <h1> ("Audit Log"); this body adds one <h2> per
    panel, so the outline stays a single-h1 dashboard (theming.md).
--}}
@php
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');

    // Same link degrade as the other pages: with
    // `register_routes = false` the host owns the URIs, so the back link
    // falls back to the configured dashboard path instead of throwing.
    $indexUrl = Route::has($prefix . '.index')
        ? route($prefix . '.index')
        : rtrim($basePath, '/');

    // The GET toolbar submits to the current analytics URL: the browser keeps
    // the path and replaces only the query, so the window stays on this page.
    $analyticsUrl = app('url')->current();

    // `$errors` is only shared by the session-backed web stack; stay renderable
    // without it (error reporting must not be a fatal).
    $errorBag = match (true) {
        ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag => $errors->getBag('default'),
        ($errors ?? null) instanceof \Illuminate\Support\MessageBag => $errors,
        default => new \Illuminate\Support\MessageBag(),
    };

    // Explainability: one translated sentence per rule, rendered with the
    // exact params the action evaluated — no threshold is opaque.
    $explain = static function (array $signal): string {
        $params = $signal['params'] ?? [];

        return (string) trans('audit-trail::messages.anomaly_' . $signal['rule'] . '_explanation', match ($signal['rule']) {
            'unusual_ip' => ['days' => (string) ($params['lookback_days'] ?? '')],
            'unusual_time' => ['from' => (string) ($params['from'] ?? ''), 'to' => (string) ($params['to'] ?? '')],
            'unusual_volume' => ['threshold' => (string) ($params['threshold'] ?? '')],
            'unusual_behavior' => ['days' => (string) ($params['lookback_days'] ?? '')],
            default => [],
        });
    };

    // Sample column headers reuse the list-page vocabulary; map internal
    // column names to existing lang keys, degrade to the raw name otherwise.
    $sampleLabel = static function (string $column): string {
        $map = ['auditable_type' => 'model', 'user_name' => 'user', 'created_at' => 'date', 'ip_address' => 'ip_address', 'event' => 'event'];

        return (string) trans('audit-trail::messages.' . ($map[$column] ?? $column));
    };

    $signals = $report['signals'] ?? [];
    $hasRows = ($report['changes_per_day'] ?? []) !== []
        || ($report['active_users'] ?? []) !== []
        || ($report['changed_models'] ?? []) !== []
        || ($report['top_ips'] ?? []) !== [];
@endphp

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs" aria-label="{{ trans('audit-trail::messages.analytics') }}">
        <a class="at-link" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.analytics') }}</span>
    </nav>

    {{-- The resolved analysis window: every figure below belongs to
         exactly this bounded range, stated in words so no aggregate is
         silently unbounded. --}}
    <section class="at-panel" aria-labelledby="at-analytics-heading">
        <h2 class="at-panel-title" id="at-analytics-heading">{{ $heading }}</h2>

        <div class="at-panel-body">
            <p class="at-muted mb-0">
                {{ trans('audit-trail::messages.analytics_window', [
                    'from' => $report['range_from'],
                    'to' => $report['range_to'],
                ]) }}
            </p>
        </div>
    </section>

    @if ($errorBag->isNotEmpty())
        {{-- A rejected window (inverted or wider than
             analytics.max_window_days) is reported as an alert, never
             silently defaulted. --}}
        <div class="at-errors" role="alert">
            <ul class="m-0 pl-5">
                @foreach ($errorBag->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Bounded window toolbar: the shared date vocabulary from
         AuditLogQuery::schema(), one GET form, no JavaScript. --}}
    <section class="at-toolbar" aria-labelledby="at-analytics-controls">
        <h2 id="at-analytics-controls" class="at-sr-only">{{ trans('audit-trail::messages.filters') }}</h2>

        <form method="get" action="{{ $analyticsUrl }}" class="at-toolbar-form" aria-label="{{ trans('audit-trail::messages.analytics_window_form') }}">
            @foreach ($schema['filters'] as $filter)
                @if ($filter['type'] === 'date')
                    <div class="at-field">
                        <label class="at-label" for="at-input-{{ $filter['param'] }}">
                            {{ (string) trans('audit-trail::messages.' . ($filter['param'] === 'date_from' ? 'from_date' : 'to_date')) }}
                        </label>
                        <input class="at-input" id="at-input-{{ $filter['param'] }}" type="date"
                               name="{{ $filter['param'] }}"
                               value="{{ $filters[$filter['param']] ?? '' }}">
                    </div>
                @endif
            @endforeach

            <div class="at-actions items-end">
                <button class="at-btn at-btn-primary" type="submit">{{ trans('audit-trail::messages.apply') }}</button>
                <a class="at-btn at-btn-ghost" href="{{ $analyticsUrl }}">{{ trans('audit-trail::messages.clear_filters') }}</a>
            </div>
        </form>
    </section>

    @unless ($hasRows)
        <div class="at-empty">
            <p class="at-empty-title">{{ trans('audit-trail::messages.no_records') }}</p>
            <p class="at-empty-text">{{ trans('audit-trail::messages.analytics_empty') }}</p>
        </div>
    @endunless

    {{-- Widget: most active users. The email column arrives already
         masked by the action — this view never sees the raw value. --}}
    <section class="at-panel" aria-labelledby="at-widget-users">
        <h2 class="at-panel-title" id="at-widget-users">{{ trans('audit-trail::messages.analytics_active_users') }}</h2>

        <div class="at-panel-body">
            @if (($report['active_users'] ?? []) === [])
                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_widget_empty') }}</p>
            @else
                <div class="at-table-wrap">
                    <table class="at-list">
                        <caption>{{ trans('audit-trail::messages.analytics_active_users') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ trans('audit-trail::messages.user') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.email') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['active_users'] as $row)
                                <tr>
                                    <td>{{ $row['label'] }}</td>
                                    <td class="at-mono">{{ $row['email'] ?? trans('audit-trail::messages.unknown') }}</td>
                                    <td>{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Widget: most changed models (stored auditable_type, as data). --}}
    <section class="at-panel" aria-labelledby="at-widget-models">
        <h2 class="at-panel-title" id="at-widget-models">{{ trans('audit-trail::messages.analytics_changed_models') }}</h2>

        <div class="at-panel-body">
            @if (($report['changed_models'] ?? []) === [])
                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_widget_empty') }}</p>
            @else
                <div class="at-table-wrap">
                    <table class="at-list">
                        <caption>{{ trans('audit-trail::messages.analytics_changed_models') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ trans('audit-trail::messages.model') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['changed_models'] as $row)
                                <tr>
                                    <td class="at-mono">{{ class_basename($row['label']) }}</td>
                                    <td>{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Widget: changes per calendar day inside the window. --}}
    <section class="at-panel" aria-labelledby="at-widget-days">
        <h2 class="at-panel-title" id="at-widget-days">{{ trans('audit-trail::messages.analytics_changes_per_day') }}</h2>

        <div class="at-panel-body">
            @if (($report['changes_per_day'] ?? []) === [])
                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_widget_empty') }}</p>
            @else
                <div class="at-table-wrap">
                    <table class="at-list">
                        <caption>{{ trans('audit-trail::messages.analytics_changes_per_day') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ trans('audit-trail::messages.date') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['changes_per_day'] as $row)
                                <tr>
                                    <td class="at-mono">{{ $row['day'] }}</td>
                                    <td>{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Widget: failed events (configurable name patterns —
         analytics.failed_event_patterns). --}}
    <section class="at-panel" aria-labelledby="at-widget-failed">
        <h2 class="at-panel-title" id="at-widget-failed">{{ trans('audit-trail::messages.analytics_failed_events') }}</h2>

        <div class="at-panel-body">
            <p class="at-muted">
                {{ trans('audit-trail::messages.analytics_failed_total', ['count' => (string) ($report['failed_events']['total'] ?? 0)]) }}
            </p>

            @if (($report['failed_events']['by_event'] ?? []) !== [])
                <div class="at-table-wrap">
                    <table class="at-list">
                        <caption>{{ trans('audit-trail::messages.analytics_failed_events') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ trans('audit-trail::messages.event') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['failed_events']['by_event'] as $row)
                                <tr>
                                    <td class="at-mono">{{ $row['event'] }}</td>
                                    <td>{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Widget: top IP addresses (nulls excluded — console/queue rows). --}}
    <section class="at-panel" aria-labelledby="at-widget-ips">
        <h2 class="at-panel-title" id="at-widget-ips">{{ trans('audit-trail::messages.analytics_top_ips') }}</h2>

        <div class="at-panel-body">
            @if (($report['top_ips'] ?? []) === [])
                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_widget_empty') }}</p>
            @else
                <div class="at-table-wrap">
                    <table class="at-list">
                        <caption>{{ trans('audit-trail::messages.analytics_top_ips') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ trans('audit-trail::messages.ip_address') }}</th>
                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['top_ips'] as $row)
                                <tr>
                                    <td class="at-mono">{{ $row['ip'] }}</td>
                                    <td>{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Signals: only ENABLED rules appear (each disabled rule
         is absent from the report). A signal with count 0 is rendered as an
         explicit "nothing matched" line, so an enabled rule is never
         invisible — and each non-zero signal explains itself in words with
         its rule parameters, its bounded breakdown/samples and its count. --}}
    <section class="at-panel" aria-labelledby="at-analytics-signals">
        <h2 class="at-panel-title" id="at-analytics-signals">{{ trans('audit-trail::messages.analytics_signals') }}</h2>

        <div class="at-panel-body">
            @if ($signals === [])
                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_no_signals') }}</p>
            @else
                @foreach ($signals as $signal)
                    <article class="at-panel mb-3">
                        <h3 class="at-panel-title">
                            {{ (string) trans('audit-trail::messages.anomaly_' . $signal['rule']) }}
                            <span class="at-badge at-badge-neutral">{{ $signal['count'] }}</span>
                        </h3>

                        <div class="at-panel-body">
                            <p class="at-muted">{{ $explain($signal) }}</p>

                            @if ((int) $signal['count'] === 0)
                                <p class="at-muted mb-0">{{ trans('audit-trail::messages.analytics_signal_none') }}</p>
                            @endif

                            @if (($signal['breakdown'] ?? []) !== [])
                                <div class="at-table-wrap">
                                    <table class="at-list">
                                        <caption>{{ (string) trans('audit-trail::messages.anomaly_' . $signal['rule']) }}</caption>
                                        <thead>
                                            <tr>
                                                <th scope="col">{{ trans('audit-trail::messages.user') }}</th>
                                                <th scope="col">{{ trans('audit-trail::messages.count') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($signal['breakdown'] as $row)
                                                <tr>
                                                    <td>{{ $row['label'] }}</td>
                                                    <td>{{ $row['total'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif

                            @if (($signal['samples'] ?? []) !== [])
                                <div class="at-table-wrap">
                                    <table class="at-list">
                                        <caption>{{ trans('audit-trail::messages.analytics_signal_samples') }}</caption>
                                        <thead>
                                            <tr>
                                                @foreach (array_keys($signal['samples'][0]) as $column)
                                                    <th scope="col">{{ $sampleLabel((string) $column) }}</th>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($signal['samples'] as $sample)
                                                <tr>
                                                    @foreach ($sample as $value)
                                                        <td class="at-mono">{{ $value ?? trans('audit-trail::messages.unknown') }}</td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </article>
                @endforeach
            @endif
        </div>
    </section>
@endsection
