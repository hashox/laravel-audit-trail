{{--
    Bootstrap theme layout (the theming decision, theming.md).

    Mirrors the Tailwind layout exactly in contract and structure:

      standalone (default, `ui.layout = null`) — full <!doctype html> document
        with Bootstrap-compatible <html data-bs-theme="…">, mandatory base CSS,
        viewport, robots noindex and the pre-paint dark-mode snippet.

      embedded (`ui.layout` = a view name the host owns) — the package region
        is captured as the `audit-trail.content` section and the named host
        layout is included; the package never stamps the host <html> or
        touches its data-bs-theme.

    Both branches include layouts/wrapper — which is the same Tailwind wrapper
    (the wrapper contract is theme-independent per the theming decision) — so the
    `div.audit-trail-root[data-at-theme="bootstrap"][data-at-dark]` contract
    holds identically.

     Bootstrap theme classes are present on components inside the views;
    base CSS carries all mandatory styling (the theming decision: no framework CSS or
    JS dependency). Bootstrap utility classes used here (d-none d-md-block etc.)
    are polish in a host that loads Bootstrap 5.3+ CSS; the package's own
    768 px switch in audit-trail-base.css guarantees correct rendering.
--}}
@php
    $hostLayout = $hostLayout ?? null;
    $theme = $theme ?? 'bootstrap';
    $darkMode = in_array($darkMode ?? 'auto', ['auto', 'on', 'off'], true) ? ($darkMode ?? 'auto') : 'auto';
    $isStandalone = ! is_string($hostLayout) || $hostLayout === '';

    /*
     * Asset source (theming.md): published copy wins for `published`
     * (and `auto` when present), otherwise the package streams via its own
     * `audit-trail.asset` route; `register_routes = false` → published path.
     */
    $assetUrl = static function (string $file): string {
        $source = (string) config('audit-trail.ui.assets', 'auto');
        $publishedPath = public_path('vendor/audit-trail/' . $file);
        $publishedUrl = asset('vendor/audit-trail/' . $file);

        // Content-version stamp: asset URLs are not hashed, so the file
        // mtime rides in the query and busts stale browser caches on every
        // package update (owner QA 2026-12-12 — an unversioned URL plus a
        // year-long max-age pinned old CSS and hid shipped fixes).
        $stamp = static fn (string $path): string => '?v=' . (string) (is_file($path) ? (filemtime($path) ?: 0) : 0);

        if ($source === 'published' || ($source === 'auto' && is_file($publishedPath))) {
            return $publishedUrl . $stamp($publishedPath);
        }

        $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
        // NOT __DIR__: a compiled Blade file lives in the host's storage
        // path, so the package root is resolved from a real class file.
        $distPath = dirname((new ReflectionClass(\Hashox\AuditTrail\AuditTrailServiceProvider::class))->getFileName(), 2)
            . '/resources/dist/' . $file;

        $base = \Illuminate\Support\Facades\Route::has($prefix . '.asset')
            ? route($prefix . '.asset', ['file' => $file])
            : $publishedUrl;

        return $base . $stamp($distPath);
    };

    $dashboardName = (string) trans('audit-trail::messages.dashboard_title');
    $pageTitle = isset($title) && $title !== '' ? $title . ' · ' . $dashboardName : $dashboardName;
@endphp
@if ($isStandalone)
<!doctype html>
<html lang="{{ str_replace('_', '-', strtolower((string) app()->getLocale())) }}"
      data-bs-theme="{{ $darkMode === 'on' ? 'dark' : ($darkMode === 'off' ? 'light' : '') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Audit rows are security-sensitive: never hand them to a crawler. --}}
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $pageTitle }}</title>
    <link rel="stylesheet" href="{{ $assetUrl('audit-trail-base.css') }}">

    @if ($darkMode === 'auto')
        {{--
            Pre-paint snippet (the theming decision): runs before body paints,
            stamps data-bs-theme on <html> (which the package owns in
            standalone mode) and the `dark` class (Tailwind-compatible).
            Keyed to the package's namespaced storage key.
        --}}
        <script>
            (function () {
                try {
                    var pin = localStorage.getItem('audit-trail:dark-mode');

                    if (pin !== 'light' && pin !== 'dark') {
                        pin = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                    }

                    document.documentElement.setAttribute('data-bs-theme', pin);
                    document.documentElement.classList.toggle('dark', pin === 'dark');
                } catch (e) { /* storage disabled: CSS media-query floor stands */ }
            }());
        </script>
    @endif
</head>
<body class="min-h-screen bg-white text-[#31383E]" style="background:var(--bs-body-bg,#fff);color:var(--bs-body-color,#31383E)">
    @include('audit-trail::bootstrap.layouts.wrapper', [
        'theme' => $theme,
        'darkMode' => $darkMode,
        'isStandalone' => true,
        'assetUrl' => $assetUrl,
    ])

    <footer class="container-xl px-3 px-md-5 pt-4 pb-5 small" style="color:var(--bs-secondary-color,#6C757B)">
        {{ $dashboardName }}
    </footer>
</body>
</html>
@else
    {{--
        Embedded mode. Same rationale as Tailwind (see comments):
        @extends($hostLayout) cannot be conditional in Blade, so the region
        is captured as `audit-trail.content` and the host layout is included.
    --}}
    @section('audit-trail.content')
        @include('audit-trail::bootstrap.layouts.wrapper', [
            'theme' => $theme,
            'darkMode' => $darkMode,
            'isStandalone' => false,
            'assetUrl' => $assetUrl,
        ])
    @endsection

    @include($hostLayout)
@endif
