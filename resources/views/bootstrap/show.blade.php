{{--
    Bootstrap detail page.

    One record, six regions, all fed by the sanitized Audit display surface:
    event summary, user information, request information,
    old/new values with the changed fields highlighted, the
    shared diff component and the optional raw-JSON viewer.

    Bootstrap theme: Bootstrap card classes (card, card-header,
    card-body), definition lists in grid columns, table for values.

    Safety: values come from Audit::displayOldValues()/displayNewValues(),
    changedFieldsView(), displayMetadata() and rawJson() — hidden fields are
    absent and excluded names can never reach this markup. Everything prints through {{ }} escaping; the JSON viewer is
    a plain presenter string inside <pre><code>.

    Responsive: cards stack full-width below md and go two-up from
    md up (Bootstrap row/col-md-6); the diff table scrolls horizontally
    (table-responsive); nothing needs a wide viewport.

    Drawer: the offcanvas shell lives on the list page (index) only; this is
    a full standalone detail page — accessible without JS, no overlay.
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
            'diff' => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0') . '/diff',
            default => rtrim($basePath, '/') . '/' . ($params['audit'] ?? '0'),
        };
    };
    $indexUrl = $url('index');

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

    $actor = $audit->user_name ?: ($audit->user_id !== null
        ? (string) trans('audit-trail::messages.unknown')
        : (string) (in_array($audit->source, ['console', 'queue', 'system'], true)
            ? trans('audit-trail::messages.system')
            : trans('audit-trail::messages.guest')));

    $badge = $eventBadge($audit->event);

    $changed = array_fill_keys($audit->changedFieldsView(), true);
    $valueCards = [
        ['label' => (string) trans('audit-trail::messages.old_value'), 'values' => AuditPresenter::valueMap($audit->displayOldValues())],
        ['label' => (string) trans('audit-trail::messages.new_value'), 'values' => AuditPresenter::valueMap($audit->displayNewValues())],
    ];
    $metadata = AuditPresenter::valueMap($audit->displayMetadata());

    $dash = '—';
@endphp

@extends('audit-trail::bootstrap.layouts.app')

@section('audit-trail.body')
    <nav class="at-breadcrumbs d-flex flex-wrap align-items-center gap-2 mb-3 small" aria-label="{{ trans('audit-trail::messages.audit_log') }}">
        <a class="at-link text-decoration-none" href="{{ $indexUrl }}">{{ trans('audit-trail::messages.back_to_list') }}</a>
        <span class="at-muted" aria-hidden="true">/</span>
        <span aria-current="page" class="at-mono">#{{ $audit->id }}</span>
        <span class="at-actions ms-auto">
            <a class="at-btn at-btn-ghost btn btn-sm btn-outline-primary" href="{{ $url('diff', ['audit' => $audit->id]) }}">
                {{ trans('audit-trail::messages.diff') }}
            </a>
        </span>
    </nav>

    {{-- Event summary --}}
    <section class="at-panel card mb-4" aria-labelledby="at-event-summary">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-event-summary">{{ trans('audit-trail::messages.event_summary') }}</h2>

        <div class="at-panel-body card-body">
            <dl class="at-dl row g-3 mb-0">
                <div class="at-dl-row col-6 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.id') }}</dt>
                    <dd class="at-dd at-mono mb-0">{{ $audit->id }}</dd>
                </div>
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
                <div class="at-dl-row col-12 col-md-4">
                    <dt class="at-dt text-uppercase fw-bold small" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                    <dd class="at-dd at-chips mb-0 d-flex flex-wrap gap-1">
                        @if ($changed === [])
                            <span class="at-muted">{{ $dash }}</span>
                        @else
                            @foreach (array_keys($changed) as $field)
                                <span class="at-chip badge bg-light text-dark fw-normal">{{ $field }}</span>
                            @endforeach
                        @endif
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    <div class="at-values-grid row g-4 mb-4">
        {{-- User information --}}
        <section class="col-12 col-md-6" aria-labelledby="at-user-information">
            <div class="at-panel card h-100">
                <h2 class="at-panel-title card-header fw-semibold py-2" id="at-user-information">{{ trans('audit-trail::messages.user_information') }}</h2>

                <div class="at-panel-body card-body">
                    <dl class="at-dl mb-0">
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.user') }}</dt>
                            <dd class="at-dd mb-0 fw-semibold">{{ $actor }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.id') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->user_id ?? $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.user_type') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->user_type ? class_basename($audit->user_type) : $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.email') }}</dt>
                            <dd class="at-dd mb-0">{{ $audit->user_email ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.guard') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->guard ?: $dash }}</dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>

        {{-- Request information --}}
        <section class="col-12 col-md-6" aria-labelledby="at-request-information">
            <div class="at-panel card h-100">
                <h2 class="at-panel-title card-header fw-semibold py-2" id="at-request-information">{{ trans('audit-trail::messages.request_information') }}</h2>

                <div class="at-panel-body card-body">
                    <dl class="at-dl mb-0">
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.ip_address') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->ip_address ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.url') }}</dt>
                            <dd class="at-dd at-mono mb-0 at-truncate" style="max-width:18rem">{{ $audit->url ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.http_method') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->method ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.source') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->source ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.request_id') }}</dt>
                            <dd class="at-dd at-mono mb-0">{{ $audit->request_id ?: $dash }}</dd>
                        </div>
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ trans('audit-trail::messages.user_agent') }}</dt>
                            <dd class="at-dd at-mono mb-0 at-truncate" style="max-width:18rem">{{ $audit->user_agent ?: $dash }}</dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>
    </div>

    {{-- Full stored values, changed keys highlighted --}}
    <section class="at-panel card mb-4" aria-labelledby="at-values">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-values">{{ trans('audit-trail::messages.values') }}</h2>

        <div class="at-panel-body card-body row g-4">
            @foreach ($valueCards as $card)
                <div class="col-12 col-md-6">
                    <h3 class="at-card-label text-uppercase fw-bold small mb-2" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ $card['label'] }}</h3>

                    @if ($card['values'] === [])
                        <p class="at-muted mb-0 small">{{ trans('audit-trail::messages.no_records') }}</p>
                    @else
                        <ul class="at-value-list list-unstyled mb-0">
                            @foreach ($card['values'] as $key => $formatted)
                                <li class="at-value-item d-flex justify-content-between align-items-start py-1 px-2 rounded @isset($changed[$key]) at-value-changed @endisset"
                                    @isset($changed[$key]) style="background:var(--at-accent-bg,rgba(255,150,1,.08))" @endisset>
                                    <span class="at-value-key at-mono small fw-semibold">{{ $key }}</span>
                                    <span class="small text-end" style="word-break:break-word;min-width:0">{{ $formatted }}</span>
                                    @isset($changed[$key])
                                        <span class="at-sr-only">{{ trans('audit-trail::messages.changed_fields') }}</span>
                                    @endisset
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    {{-- Restore confirmation panel + coded result
         states; renders nothing unless feature + permission + restorable
         version all hold. --}}
    @include('audit-trail::bootstrap.partials.restore-form')

    {{-- The shared, theme-agnostic diff component --}}
    <section class="at-panel card mb-4" aria-labelledby="at-diff">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-diff">{{ trans('audit-trail::messages.diff') }}</h2>

        <div class="at-panel-body card-body">
            <x-audit-trail::diff :audit="$audit" mode="detail" />
        </div>
    </section>

    {{-- Metadata --}}
    <section class="at-panel card mb-4" aria-labelledby="at-metadata">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-metadata">{{ trans('audit-trail::messages.metadata') }}</h2>

        <div class="at-panel-body card-body">
            @if ($metadata === [])
                <p class="at-muted mb-0 small">{{ trans('audit-trail::messages.no_records') }}</p>
            @else
                <dl class="at-dl mb-0">
                    @foreach ($metadata as $key => $formatted)
                        <div class="at-dl-row d-flex justify-content-between py-1">
                            <dt class="at-dt" style="color:var(--at-muted,#6C757B)">{{ $key }}</dt>
                            <dd class="at-dd mb-0">{{ $formatted }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>
    </section>

    {{-- Opt-in raw viewer via <details> (keyboard-operable, no JS) --}}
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
