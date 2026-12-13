{{--
    Tailwind detail page — PROTOTYPE PARITY (owner decision 2026-12-12,
    "card set in detail page as well"): every region is the prototype's card
    surface — rounded-2xl bordered white/night card, uppercase micro header
    strip, label/value rows, mono chips and the drawer's diff-card treatment
    for old/new values. Same data, same six regions:
    event summary, user information, request information, old/new values
    with changed keys highlighted, the shared diff component and the opt-in
    raw-JSON viewer.

    Safety unchanged: values come from Audit::displayOldValues()/
    displayNewValues(), changedFieldsView(), displayMetadata() and rawJson()
    — hidden fields are absent and excluded names can never reach this
    markup. Everything prints through {{ }} escaping;
    the JSON viewer is a plain presenter string inside <pre><code>.

    Responsive: value cards and the dl rows reflow at md; nothing is
    desktop-only. Drawer deliberately absent (the theming decision) — this page IS the
    accessible surface, so no JavaScript overlay ships here.
--}}
@php
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Illuminate\Support\Facades\Route;

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';

    // Same link degrade as the list page: with
    // `register_routes = false` the host owns the URIs, so the list link falls
    // back to the configured dashboard path instead of throwing.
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

    /*
     * Prototype eventStyle() map verbatim (same vocabulary as the list page):
     * hue utilities + dot + translated text, never color alone.
     */
    $eventBadge = static function (?string $event): array {
        $known = [
            'created' => ['badge' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-400', 'dot' => 'bg-emerald-500'],
            'updated' => ['badge' => 'bg-accent/10 text-accent', 'dot' => 'bg-accent'],
            'deleted' => ['badge' => 'bg-red-50 text-red-600 dark:bg-red-500/10 dark:text-red-400', 'dot' => 'bg-red-500'],
            'restored' => ['badge' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/10 dark:text-sky-400', 'dot' => 'bg-sky-500'],
        ];

        if ($event !== null && isset($known[$event])) {
            return $known[$event] + ['label' => (string) trans('audit-trail::messages.' . $event)];
        }

        return [
            'badge' => 'bg-gray-100 text-gray-600 dark:bg-night-elev dark:text-gray-300',
            'dot' => 'bg-gray-400',
            'label' => (string) ($event ?? trans('audit-trail::messages.unknown')),
        ];
    };

    $actor = $audit->user_name ?: ($audit->user_id !== null
        ? (string) trans('audit-trail::messages.unknown')
        : (string) (in_array($audit->source, ['console', 'queue', 'system'], true)
            ? trans('audit-trail::messages.system')
            : trans('audit-trail::messages.guest')));

    $badge = $eventBadge($audit->event);

    // Only visible changed fields are highlighted in the value cards.
    $changed = array_fill_keys($audit->changedFieldsView(), true);
    $valueCards = [
        ['label' => (string) trans('audit-trail::messages.old_value'), 'values' => AuditPresenter::valueMap($audit->displayOldValues())],
        ['label' => (string) trans('audit-trail::messages.new_value'), 'values' => AuditPresenter::valueMap($audit->displayNewValues())],
    ];
    $metadata = AuditPresenter::valueMap($audit->displayMetadata());

    $dash = '—';

    // Prototype card surfaces, shared by every region on this page.
    $card = 'rounded-2xl border border-gray-200 dark:border-night-line bg-white dark:bg-night shadow-sm overflow-hidden transition-colors';
    $cardHead = 'px-6 py-3 bg-gray-50/80 dark:bg-night-elev/40 border-b border-gray-100 dark:border-night-line text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500';
    $rowDt = 'text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 pt-0.5';
    $rowDd = 'm-0 text-sm font-semibold min-w-0 break-words text-right';
    $chip = 'rounded-md bg-gray-100 dark:bg-night-elev px-1.5 py-0.5 font-mono text-[11px] text-gray-600 dark:text-gray-300';
@endphp

@extends('audit-trail::tailwind.layouts.app')

@section('audit-trail.body')
    <div class="space-y-6">
        <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="{{ trans('audit-trail::messages.audit_log') }}">
            <a class="inline-flex items-center gap-1.5 font-semibold text-accent hover:underline" href="{{ $indexUrl }}">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>
                {{ trans('audit-trail::messages.back_to_list') }}
            </a>
            <span class="text-gray-300 dark:text-night-line" aria-hidden="true">/</span>
            <span aria-current="page" class="font-mono text-gray-500 dark:text-gray-400">#{{ $audit->id }}</span>
            <span class="ml-auto">
                <a class="whitespace-nowrap rounded-lg border border-accent/40 px-3 py-1.5 text-xs font-bold text-accent hover:bg-accent hover:text-white transition-colors"
                   href="{{ $url('diff', ['audit' => $audit->id]) }}">
                    {{ trans('audit-trail::messages.diff') }}
                </a>
            </span>
        </nav>

        {{-- What happened, to which record, when. --}}
        <section class="{{ $card }}" aria-labelledby="at-event-summary">
            <h2 class="{{ $cardHead }}" id="at-event-summary">{{ trans('audit-trail::messages.event_summary') }}</h2>

            <dl class="m-0 divide-y divide-gray-100 dark:divide-night-line/60">
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.id') }}</dt>
                    <dd class="{{ $rowDd }} font-mono">{{ $audit->id }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.date') }}</dt>
                    <dd class="{{ $rowDd }}">{{ AuditPresenter::format($audit->created_at) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.action') }}</dt>
                    <dd class="{{ $rowDd }}">
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold capitalize {{ $badge['badge'] }}">
                            <span class="w-1.5 h-1.5 rounded-full {{ $badge['dot'] }}" aria-hidden="true"></span>
                            <span>{{ $badge['label'] }}</span>
                        </span>
                    </dd>
                </div>
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.model') }}</dt>
                    <dd class="{{ $rowDd }} font-mono">{{ class_basename($audit->auditable_type) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.record') }}</dt>
                    <dd class="{{ $rowDd }} font-mono">{{ $audit->auditable_id }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                    <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.changed_fields') }}</dt>
                    <dd class="{{ $rowDd }} flex flex-wrap justify-end gap-1">
                        @if ($changed === [])
                            <span class="text-sm font-normal text-gray-400">{{ $dash }}</span>
                        @else
                            @foreach (array_keys($changed) as $field)
                                <span class="{{ $chip }}">{{ $field }}</span>
                            @endforeach
                        @endif
                    </dd>
                </div>
            </dl>
        </section>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            {{-- The actor behind the event. --}}
            <section class="{{ $card }}" aria-labelledby="at-user-information">
                <h2 class="{{ $cardHead }}" id="at-user-information">{{ trans('audit-trail::messages.user_information') }}</h2>

                <dl class="m-0 divide-y divide-gray-100 dark:divide-night-line/60">
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.user') }}</dt>
                        <dd class="{{ $rowDd }}">{{ $actor }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.id') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->user_id ?? $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.user_type') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->user_type ? class_basename($audit->user_type) : $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.email') }}</dt>
                        <dd class="{{ $rowDd }}">{{ $audit->user_email ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.guard') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->guard ?: $dash }}</dd>
                    </div>
                </dl>
            </section>

            {{-- The request (or console/queue run) that produced it. --}}
            <section class="{{ $card }}" aria-labelledby="at-request-information">
                <h2 class="{{ $cardHead }}" id="at-request-information">{{ trans('audit-trail::messages.request_information') }}</h2>

                <dl class="m-0 divide-y divide-gray-100 dark:divide-night-line/60">
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.ip_address') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->ip_address ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.url') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->url ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.http_method') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->method ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.source') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->source ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.request_id') }}</dt>
                        <dd class="{{ $rowDd }} font-mono">{{ $audit->request_id ?: $dash }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                        <dt class="{{ $rowDt }}">{{ trans('audit-trail::messages.user_agent') }}</dt>
                        <dd class="{{ $rowDd }} font-mono truncate">{{ $audit->user_agent ?: $dash }}</dd>
                    </div>
                </dl>
            </section>
        </div>

        {{-- Full stored values, changed keys highlighted —
             the prototype drawer's per-field card treatment. --}}
        <section class="{{ $card }}" aria-labelledby="at-values">
            <h2 class="{{ $cardHead }}" id="at-values">{{ trans('audit-trail::messages.values') }}</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 p-6">
                @foreach ($valueCards as $cardData)
                    <div class="rounded-xl border border-gray-100 dark:border-night-line bg-gray-50 dark:bg-night-elev/40 p-4">
                        <h3 class="text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 mb-3">{{ $cardData['label'] }}</h3>

                        @if ($cardData['values'] === [])
                            <p class="m-0 text-sm text-gray-400">{{ trans('audit-trail::messages.no_records') }}</p>
                        @else
                            <ul class="m-0 p-0 list-none divide-y divide-gray-100 dark:divide-night-line/60">
                                @foreach ($cardData['values'] as $key => $formatted)
                                    <li class="flex items-start justify-between gap-3 py-2 @isset($changed[$key]) rounded-lg bg-accent/5 px-2 @endisset">
                                        <span class="font-mono text-sm font-bold @isset($changed[$key]) text-accent @endisset">{{ $key }}</span>
                                        <span class="min-w-0 break-words text-right text-sm text-gray-600 dark:text-gray-300">{{ $formatted }}</span>
                                        @isset($changed[$key])
                                            <span class="sr-only">{{ trans('audit-trail::messages.changed_fields') }}</span>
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
        @include('audit-trail::tailwind.partials.restore-form')

        {{-- The shared, theme-agnostic diff component. --}}
        <section class="{{ $card }}" aria-labelledby="at-diff">
            <h2 class="{{ $cardHead }}" id="at-diff">{{ trans('audit-trail::messages.diff') }}</h2>

            <div class="p-6">
                <x-audit-trail::diff :audit="$audit" mode="detail" />
            </div>
        </section>

        {{-- Custom-event/tenant metadata, sanitized the same way. --}}
        <section class="{{ $card }}" aria-labelledby="at-metadata">
            <h2 class="{{ $cardHead }}" id="at-metadata">{{ trans('audit-trail::messages.metadata') }}</h2>

            @if ($metadata === [])
                <p class="m-0 px-6 py-4 text-sm text-gray-400">{{ trans('audit-trail::messages.no_records') }}</p>
            @else
                <dl class="m-0 divide-y divide-gray-100 dark:divide-night-line/60">
                    @foreach ($metadata as $key => $formatted)
                        <div class="flex items-start justify-between gap-4 px-6 py-2.5">
                            <dt class="{{ $rowDt }}">{{ $key }}</dt>
                            <dd class="{{ $rowDd }}">{{ $formatted }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </section>

        {{-- Opt-in raw viewer, labelled as its own region. Native
             <details> — keyboard-operable with no JavaScript, and collapsed by
             default so the row payload is never the first thing a visitor reads. --}}
        <section class="{{ $card }}" aria-labelledby="at-raw-json">
            <h2 class="{{ $cardHead }}" id="at-raw-json">{{ trans('audit-trail::messages.raw_json') }}</h2>

            <div class="p-6">
                <details>
                    <summary class="toolbar-btn list-none cursor-pointer select-none [&::-webkit-details-marker]:hidden">
                        <i class="fa-solid fa-code text-xs text-gray-400" aria-hidden="true"></i>
                        <span class="font-semibold">{{ trans('audit-trail::messages.view_json') }}</span>
                        <i class="fa-solid fa-chevron-down text-[10px] text-gray-400" aria-hidden="true"></i>
                    </summary>
                    <pre class="mt-3 mb-0 rounded-xl border border-gray-100 dark:border-night-line bg-gray-50 dark:bg-night-elev/40 p-4 font-mono text-xs overflow-x-auto"><code>{{ AuditPresenter::rawJsonViewer($audit->rawJson()) }}</code></pre>
                </details>
            </div>
        </section>
    </div>
@endsection
