{{--
    Tailwind theme document shell — PROTOTYPE PARITY (owner decision
    2026-12-12, supersedes the theming decision for THIS theme): the dashboard
    always renders as its own standalone document ("show it separate
    window"), replicating ui/ui-tailwind.html head-for-head — Tailwind Play
    CDN with the prototype's inline theme config, FontAwesome + Inter via
    CDN, class-based dark mode stamped on <html> before paint.

    Retired for this theme (owner: "no need in app option"): embedded mode.
    `$hostLayout` is accepted but ignored so includers keep working; the
    Bootstrap theme still owns the shared embedded contract.

     floor survives the CDN stack: every control in the pages below is
    a native form element (GET form, details/summary popovers, real links);
    with every CDN unreachable the page still renders server data unstyled,
    never inert. The prototype's Alpine.js is deliberately NOT shipped —
    its dropdowns are details/summary so no-JS filtering still works.
--}}
@php
    // Standalone-only by owner decision; parameter kept for includer parity.
    $hostLayout = null;
    $theme = 'tailwind';
    $darkMode = in_array($darkMode ?? 'auto', ['auto', 'on', 'off'], true) ? ($darkMode ?? 'auto') : 'auto';
    $isStandalone = true;

    /*
     * Asset source (theming.md): a published copy under
     * public/vendor/audit-trail wins for `published` (and for `auto` when the
     * file is really there), otherwise the package streams the file through
     * its own `audit-trail.asset` route; with `register_routes = false` the
     * published path is referenced so the host pipeline can supply it.
     * URLs carry ?v=<mtime> so unhashed names still bust stale caches.
     */
    $assetUrl = static function (string $file): string {
        $source = (string) config('audit-trail.ui.assets', 'auto');
        $publishedPath = public_path('vendor/audit-trail/' . $file);
        $publishedUrl = asset('vendor/audit-trail/' . $file);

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

    /*
     * Document title: the per-page title from the controller plus the
     * configured dashboard name (both halves localized).
     */
    $dashboardName = (string) trans('audit-trail::messages.dashboard_title');
    $pageTitle = isset($title) && $title !== '' ? $title . ' · ' . $dashboardName : $dashboardName;
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', strtolower((string) app()->getLocale())) }}" class="{{ $darkMode === 'on' ? 'dark' : '' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Audit rows are security-sensitive: never hand them to a crawler. --}}
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $pageTitle }}</title>

    <script src="https://cdn.tailwindcss.com"></script>
    {{-- Pinned with the publisher's SRI hash (cdnjs, font-awesome 6.4.0).
         The Play CDN script and Google Fonts cannot carry SRI (dynamic
         payloads): accepted residual risk per owner decision 2026-12-12. --}}
    <link rel="stylesheet" crossorigin="anonymous" referrerpolicy="no-referrer"
          integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw=="
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter','ui-sans-serif','system-ui'] },
                    colors: {
                        ink:    '#31383E',
                        accent: { DEFAULT:'#FF9601', hover:'#E68700' },
                        night:  { DEFAULT:'#31383E', elev:'#3B434B', line:'#4A535B', hover:'#394046' }
                    }
                }
            }
        }
    </script>

    @if ($darkMode === 'auto')
        {{-- Apply saved theme BEFORE paint (no flash, no FOUC) — prototype
             mechanism, package-owned storage key so a host page sharing the
             origin can never collide with it. --}}
        <script>
            try {
                if (localStorage.getItem('audit-trail:dark-mode') === 'true') {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) { /* storage disabled: OS preference floor stands */ }
        </script>
    @endif

    <style>
        html{ color-scheme: light; }
        html.dark{ color-scheme: dark; }
        ::-webkit-scrollbar{width:6px;height:6px}
        ::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:3px}
        .dark ::-webkit-scrollbar-thumb{background:#4A535B}
    </style>

    {{-- @apply MUST live in type="text/tailwindcss" for the Play CDN to compile it --}}
    <style type="text/tailwindcss">
        .toolbar-btn{ @apply inline-flex items-center gap-2 rounded-lg border border-gray-200 dark:border-night-line bg-white dark:bg-night-elev px-3 py-2 text-sm hover:bg-gray-50 dark:hover:bg-night-hover transition-colors; }
        .label{ @apply text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 mb-0.5; }
        /* The package CSS below still styles the at-* component pages
           (detail/diff/history); on this prototype surface the wrapper must
           stay transparent so the body canvas shows through. */
        .audit-trail-root{ background: transparent; }
    </style>

    {{-- Component pages (detail, diff, history, analytics…) still ride the
         package stylesheet; the list page itself is pure prototype utilities. --}}
    <link rel="stylesheet" href="{{ $assetUrl('audit-trail-base.css') }}">
</head>
<body class="min-h-screen bg-white dark:bg-night text-ink dark:text-gray-100 font-sans antialiased transition-colors duration-300">
    @include('audit-trail::tailwind.layouts.wrapper', [
        'theme' => $theme,
        'darkMode' => $darkMode,
        'isStandalone' => true,
        'assetUrl' => $assetUrl,
    ])
</body>
</html>
