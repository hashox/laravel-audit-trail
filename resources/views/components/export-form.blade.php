{{--
    Shared export control (wires
    ExportAuditController into both dashboard themes).

    Resolved as <x-audit-trail::export-form> from resources/views/components
    (the <x-audit-trail::diff> precedent, theming.md): one component,
    theme-agnostic `at-*` markup, with Bootstrap utility classes layered on
    only when the caller passes theme="bootstrap" (the theming decision — no CDN, no
    FontAwesome, no framework JS; the control is a plain GET form).

    Props:
      - theme   'tailwind' (default) | 'bootstrap' — additive class hooks only.
      - total   int — the server-side count of the CURRENT filtered result
                set ($paginator->total() from the list page). 0 renders the
                empty state instead of the form; the server stays
                authoritative either way — proved an empty export is a
                valid document, this is presentation only.
      - action?string — host override for the form target (method 3:
                a host that mounts ExportAuditController on its own route
                passes its URL; by default the registered `<prefix>.export`
                route is used, with the same dashboard.path degradation the
                theme views apply when register_routes = false).
      - state   ?array — the caller's effective list state (session-carried
                filters/search/sort; owner decision 2026-12-12). Used as the
                carry fallback for params absent from the current query
                string, so a clean-URL dashboard still exports exactly the
                predicate it rendered. Explicit query params win.

    Visibility (decided server-side, so denied markup never
    reaches the page): renders only while export.enabled, at least one
    implemented format is configured, the acting user passes the very
    AuditGate seam the route middleware and ExportAuditController re-assert
    (`export`, or `view` when export.permission_required = false —
    docs/export.md spells out that decision), and the export route is reachable.
    A guest can never pass while read_only_for_guest is on.
    A denied visitor sees NOTHING — the control is simply absent, echoing
    the restore panel's no-leak rule (no config or ability detail is ever
    rendered, a deliberate discipline).

    State preservation: every schema-vocabulary parameter of the
    current request (search, the filters, the sort — names read
    from AuditLogQuery::schema(), never hardcoded) rides along as hidden
    inputs, so the download is the same predicate the server just rendered.
    `page`/`per_page` are deliberately NOT carried: pagination shapes the
    HTML page, not the export (the row budget is export.max_rows). All values
    print through {{ }} escaping.

    Formats: the select lists only the configured ∩ implemented
    formats (ExportAuditLogs::IMPLEMENTED_FORMATS — an `xlsx` config entry
    can never become an advertised-but-broken option); a single allowed
    format renders as one hidden input instead of a choice of one.
--}}
@php
    use Hashox\AuditTrail\Actions\ExportAuditLogs;
    use Hashox\AuditTrail\Queries\AuditLogQuery;
    use Hashox\AuditTrail\Support\AuditGate;
    use Illuminate\Support\Facades\Route;

    $attributes ??= new \Illuminate\View\ComponentAttributeBag([]);

    $theme = ($theme ?? 'tailwind') === 'bootstrap' ? 'bootstrap' : 'tailwind';
    $total = (int) ($total ?? 0);
    $action = (is_string($action ?? null) && ($action ?? '') !== '') ? (string) $action : null;
    $state = is_array($state ?? null) ? $state : [];

    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $exportRouteName = $prefix . '.export';

    if ($action === null) {
        // Same degradation as the theme views' $url() helper: with
        // register_routes = false the host owns the URIs, so the form points
        // at the configured dashboard path instead of throwing.
        $basePath = '/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/');
        $action = Route::has($exportRouteName)
            ? route($exportRouteName)
            : rtrim($basePath, '/') . '/export';
    }

    // Configured ∩ implemented, in configured order, de-duplicated
    // — the same rule ExportAuditLogs::allowedFormats() enforces server-side,
    // restated with local variables so a Blade template never calls a private
    // method and never drifts into advertising an unimplemented format.
    $implemented = ExportAuditLogs::IMPLEMENTED_FORMATS;
    $formats = [];

    foreach ((array) config('audit-trail.export.formats', ['csv', 'json']) as $candidate) {
        if (! is_scalar($candidate)) {
            continue;
        }

        $candidate = strtolower(trim((string) $candidate));

        if (in_array($candidate, $implemented, true) && ! in_array($candidate, $formats, true)) {
            $formats[] = $candidate;
        }
    }

    // feature switch + the gate seam the route alias and the
    // controller both re-assert, evaluated for the acting user.
    $gateAction = (bool) config('audit-trail.export.permission_required', true) ? 'export' : 'view';
    $canExport = (bool) config('audit-trail.export.enabled', true)
        && $formats !== []
        && app(AuditGate::class)->permits($gateAction, auth()->user());

    /*
     * carry the current search/filter/sort state. The parameter
     * vocabulary comes from the schema (a theme never
     * re-encodes query logic), the values from the live request, echoed only
     * when non-empty. Anything outside the vocabulary (page, per_page,
     * format, rows, junk) is dropped, so the form can never smuggle a
     * parameter the list page would not accept.
     */
    $schema = AuditLogQuery::schema();
    $carryParams = array_merge(
        [(string) $schema['search']['param']],
        array_map(static fn (array $filter): string => (string) $filter['param'], $schema['filters']),
        [(string) $schema['sorts']['param']],
    );

    $requestQuery = request()->query();
    $carried = [];

    foreach ($carryParams as $param) {
        $value = is_array($requestQuery) ? ($requestQuery[$param] ?? null) : null;

        // Clean-URL fallback (owner decision 2026-12-12): with filter state
        // riding the session the query string carries nothing, so the
        // caller's effective state supplies the hidden inputs instead.
        if ($value === null || $value === '' || $value === []) {
            $value = $state[$param] ?? null;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_scalar($item) && (string) $item !== '') {
                    $carried[] = ['name' => $param . '[]', 'value' => (string) $item];
                }
            }

            continue;
        }

        if (is_scalar($value) && (string) $value !== '') {
            $carried[] = ['name' => $param, 'value' => (string) $value];
        }
    }

    $isBootstrap = $theme === 'bootstrap';
    // Prototype parity (owner decision 2026-12-12): the Tailwind variant is
    // the ui/ui-tailwind.html accent Export button — pure Play-CDN
    // utilities, no at-* surface classes, FA download glyph. Bootstrap keeps
    // the shared at-* component skin.
    $formClass = $isBootstrap
        ? 'at-export-form d-flex flex-wrap align-items-end gap-2'
        : 'flex flex-wrap items-center gap-2';
    $selectClass = $isBootstrap
        ? 'at-select form-select form-select-sm'
        : 'rounded-lg border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev px-2.5 py-2 text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/30 transition';
    $buttonClass = $isBootstrap
        ? 'at-btn at-btn-primary btn btn-sm btn-primary'
        : 'inline-flex items-center gap-2 rounded-lg bg-accent hover:bg-accent-hover text-white px-4 py-2 text-sm font-semibold shadow-sm shadow-accent/30 transition-colors';
@endphp

@if ($canExport)
    <section class="at-export{{ $isBootstrap ? ' mb-4' : '' }}" data-at-export="{{ $total > 0 ? 'form' : 'empty' }}" aria-labelledby="at-export-heading" {{ $attributes->except(['theme', 'total', 'action', 'state']) }}>
        <h2 class="at-sr-only" id="at-export-heading">{{ trans('audit-trail::messages.export') }}</h2>

        @if ($total > 0)
            {{-- One GET form — no JavaScript, fully keyboard usable, and
                 the browser cannot lose the server state because the server
                 state is what renders the hidden inputs (a known risk). --}}
            <form method="get" action="{{ $action }}" class="{{ $formClass }}" aria-label="{{ trans('audit-trail::messages.export_form') }}">
                @foreach ($carried as $carry)
                    <input type="hidden" name="{{ $carry['name'] }}" value="{{ $carry['value'] }}">
                @endforeach

                @if (count($formats) > 1)
                    {{-- Only enabled CSV/JSON options are rendered. --}}
                    <span class="{{ $isBootstrap ? 'at-field' : 'flex items-center' }}">
                        <label class="{{ $isBootstrap ? 'at-label form-label' : 'sr-only' }}" for="at-export-format">
                            {{ trans('audit-trail::messages.export_format') }}
                        </label>
                        <select class="{{ $selectClass }}" id="at-export-format" name="format">
                            @foreach ($formats as $format)
                                <option value="{{ $format }}">{{ strtoupper($format) }}</option>
                            @endforeach
                        </select>
                    </span>
                @else
                    <input type="hidden" name="format" value="{{ $formats[0] }}">
                @endif

                <button class="{{ $buttonClass }}" type="submit">
                    @if (! $isBootstrap)
                        <i class="fa-solid fa-download" aria-hidden="true"></i>
                    @endif
                    {{ trans('audit-trail::messages.export') }}
                </button>
            </form>
        @else
            {{-- Empty state: clear, accessible, and honest — the control
                 is withheld rather than rendered inert (the theming decision). --}}
            <p class="{{ $isBootstrap ? 'at-muted mb-0' : 'text-sm text-gray-500 dark:text-gray-400 m-0' }}" data-at-state="export-empty" role="status">
                {{ trans('audit-trail::messages.export_empty') }}
            </p>
        @endif
    </section>
@endif
