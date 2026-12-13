{{--
    Bootstrap diff page.

    The directly routable old/new view (`/{prefix}/{audit}/diff`). It
    stands on its own — a visitor can land here from a search result or a deep
    link — so besides the diff table it carries the same context the detail
    page does: what event this is, who performed it, which request produced
    it, the changed-field list and the optional raw JSON.

     Bootstrap theme: card, table-responsive, badge, btn classes.
    The field-by-field table is the shared, theme-agnostic component from
     (<x-audit-trail::diff>), so classification, truncation, long-text
    expanders, JSON viewers and the hidden-field floor exist
    exactly once and cannot drift between the two pages.

    Responsive: the diff table sits in a horizontal scroll region
    (.at-diff-scroll / Bootstrap table-responsive) so narrow viewports keep
    every column readable by scrolling; the context definitions stack one
    per line below md.

 This page is keyboard-accessible without JS (links, <details>,
    native controls); it also functions as the content loaded inside the
    list page's offcanvas drawer when JS is available.
--}}
@php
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

    $fields = $audit->changedFieldsView();
    $dash = '—';
@endphp

@extends('audit-trail::bootstrap.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs d-flex flex-wrap align-items-center gap-2 mb-3 small" aria-label="{{ trans('audit-trail::messages.diff') }}">
        <a class="at-link text-decoration-none" href="{{ $url('index') }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <a class="at-link text-decoration-none" href="{{ $url('show', ['audit' => $audit->id]) }}">
            {{ trans('audit-trail::messages.audit_log') }} #{{ $audit->id }}
        </a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page">{{ trans('audit-trail::messages.diff') }}</span>
    </nav>

    {{-- Context: the diff is never presented without its event --}}
    <section class="at-panel card mb-4" aria-labelledby="at-diff-context">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-diff-context">{{ trans('audit-trail::messages.event_summary') }}</h2>

        <div class="at-panel-body card-body">
            <dl class="at-dl row g-3 mb-0">
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.date') }}</dt>
                    <dd class="at-dd mb-0">{{ AuditPresenter::format($audit->created_at) }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.action') }}</dt>
                    <dd class="at-dd mb-0">
                        <span class="at-badge badge {{ $badge['class'] }}">
                            <span class="at-badge-dot" aria-hidden="true"></span>
                            {{ $badge['label'] }}
                        </span>
                    </dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.model') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ class_basename($audit->auditable_type) }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.record') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ $audit->auditable_id }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.user') }}</dt>
                    <dd class="at-dd mb-0">{{ $actor }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.email') }}</dt>
                    <dd class="at-dd mb-0">{{ $audit->user_email ?: $dash }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.ip_address') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ $audit->ip_address ?: $dash }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.url') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ $audit->url ?: $dash }}</dd>
                </div>
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.http_method') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ $audit->method ?: $dash }}</dd>
                </div>
                <div class="at-dl-row col-12 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                    <dd class="at-dd at-chips mb-0 d-flex flex-wrap gap-1">
                        @if ($fields === [])
                            <span class="at-muted">{{ $dash }}</span>
                        @else
                            @foreach ($fields as $field)
                                <span class="at-chip badge bg-light text-dark fw-normal">{{ $field }}</span>
                            @endforeach
                        @endif
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    {{-- The shared field-level table --}}
    <section class="at-panel card mb-4" aria-labelledby="at-diff-table">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-diff-table">{{ trans('audit-trail::messages.diff') }}</h2>

        <div class="at-panel-body card-body">
            {{-- The component owns the empty case (with no visible
                 changed field): renders the localized no-records statement
                 instead of a blank table. --}}
            <x-audit-trail::diff :audit="$audit" mode="detail" />
        </div>
    </section>

    {{-- The same record as formatted JSON (escaped), opt-in --}}
    <section class="at-panel card" aria-labelledby="at-raw-json">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-raw-json">{{ trans('audit-trail::messages.raw_json') }}</h2>

        <div class="at-panel-body card-body">
            <details class="at-json">
                <summary class="cursor-pointer user-select-none">{{ trans('audit-trail::messages.view_json') }}</summary>
                <pre class="at-json-block mt-2 p-3 rounded small" style="background:var(--at-ink,#31383E);color:#F1F3F5;overflow-x:auto"><code>{{ AuditPresenter::rawJsonViewer($audit->rawJson()) }}</code></pre>
            </details>
        </div>
    </section>
@endsection
