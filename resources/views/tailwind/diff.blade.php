{{--
    Tailwind diff page.

    The directly routable old/new view (`/{prefix}/{audit}/diff`). It
    has to stand on its own — a visitor can land here from a search result or
    a deep link — so besides the diff table it carries the same context the
    detail page does: what event this is, who performed it, which request
    produced it, the changed-field list and the optional raw JSON.

    The field-by-field table itself is the shared, theme-agnostic component
    from (<x-audit-trail::diff>), so the classification, truncation,
    long-text expanders, JSON viewers and the hidden-field floor
    exist exactly once and cannot drift between the two pages.

    Bounded decision: table / side-by-side / inline / JSON display
    modes. This page ships the **table** mode (old and new side by side per
    field, which is own wording for the table) plus the JSON viewer,
    because that is what the shared component provides; a second,
    word-level inline rendering is a v1.1 refinement (the theming decision deferrals)
    and nothing in v1.0 promises a mode switcher.

    Responsive: the diff table sits in a horizontal scroll region
    (`.at-diff-scroll`) so narrow viewports keep every column readable by
    scrolling, the context rows stack one per line below md, and no
    interactive element depends on hover.
--}}
@php
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';

    // Same link degrade as the list page: with
    // `register_routes = false` the host owns the URIs, so navigation links
    // fall back to the configured dashboard path instead of throwing.
    $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');
    $url = static function (string $name, array $params = []) use ($prefix, $basePath): string {
        $routeName = $prefix . '.' . $name;

        if (Route::has($routeName)) {
            return route($routeName, $params);
        }

        return match ($name) {
            'index' => rtrim($basePath, '/'),
            'show' => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0'),
            default => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0') . '/diff',
        };
    };

    $badge = (static function (?string $event): array {
        $known = ['created', 'updated', 'deleted', 'restored'];

        if ($event !== null && in_array($event, $known, true)) {
            return ['class' => 'at-badge-' . $event, 'label' => (string) trans('audit-trail::messages.' . $event)];
        }

        return [
            'class' => 'at-badge-neutral',
            'label' => (string) ($event ?? trans('audit-trail::messages.unknown')),
        ];
    })($audit->event);

    $actor = $audit->user_name ?: ($audit->user_id !== null
        ? (string) trans('audit-trail::messages.unknown')
        : (string) (in_array($audit->source, ['console', 'queue', 'system'], true)
            ? trans('audit-trail::messages.system')
            : trans('audit-trail::messages.guest')));

    // Visible changed field names only (values are stripped
    // upstream by the Audit display methods the component consumes).
    $fields = $audit->changedFieldsView();
    $dash = '—';
@endphp

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs" aria-label="{{ trans('audit-trail::messages.diff') }}">
        <a class="at-link" href="{{ $url('index') }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link" href="{{ $url('show', ['audit' => $audit->id]) }}">
            {{ trans('audit-trail::messages.audit_log') }} #{{ $audit->id }}
        </a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.diff') }}</span>
    </nav>

    {{-- Context: the diff is never presented without its event. --}}
    <section class="at-panel" aria-labelledby="at-diff-context">
        <h2 class="at-panel-title" id="at-diff-context">{{ trans('audit-trail::messages.event_summary') }}</h2>

        <div class="at-panel-body">
            <dl class="at-dl">
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.date') }}</dt>
                    <dd class="at-dd">{{ AuditPresenter::format($audit->created_at) }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.action') }}</dt>
                    <dd class="at-dd">
                        <span class="at-badge {{ $badge['class'] }}">
                            <span class="at-badge-dot" aria-hidden="true"></span>
                            {{ $badge['label'] }}
                        </span>
                    </dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.model') }}</dt>
                    <dd class="at-dd at-mono">{{ class_basename($audit->auditable_type) }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.record') }}</dt>
                    <dd class="at-dd at-mono">{{ $audit->auditable_id }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.user') }}</dt>
                    <dd class="at-dd">{{ $actor }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.email') }}</dt>
                    <dd class="at-dd">{{ $audit->user_email ?: $dash }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.ip_address') }}</dt>
                    <dd class="at-dd at-mono">{{ $audit->ip_address ?: $dash }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.url') }}</dt>
                    <dd class="at-dd at-mono">{{ $audit->url ?: $dash }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.http_method') }}</dt>
                    <dd class="at-dd at-mono">{{ $audit->method ?: $dash }}</dd>
                </div>
                <div class="at-dl-row">
                    <dt class="at-dt">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                    <dd class="at-dd at-chips">
                        @if ($fields === [])
                            <span class="at-muted">{{ $dash }}</span>
                        @else
                            @foreach ($fields as $field)
                                <span class="at-chip">{{ $field }}</span>
                            @endforeach
                        @endif
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    {{-- The shared field-level table. --}}
    <section class="at-panel" aria-labelledby="at-diff-table">
        <h2 class="at-panel-title" id="at-diff-table">{{ trans('audit-trail::messages.diff') }}</h2>

        <div class="at-panel-body">
            {{-- The component owns the empty case (with no visible
                 changed field): it renders the localized no-records
                 statement instead of a blank table. --}}
            <x-audit-trail::diff :audit="$audit" mode="detail" />
        </div>
    </section>

    {{-- The same record as formatted JSON (escaped), opt-in. --}}
    <section class="at-panel" aria-labelledby="at-raw-json">
        <h2 class="at-panel-title" id="at-raw-json">{{ trans('audit-trail::messages.raw_json') }}</h2>

        <div class="at-panel-body">
            <details class="at-json">
                <summary>{{ trans('audit-trail::messages.view_json') }}</summary>
                <pre class="at-json-block"><code>{{ AuditPresenter::rawJsonViewer($audit->rawJson()) }}</code></pre>
            </details>
        </div>
    </section>
@endsection
