{{--
    Wrapper-contract region shared by every Bootstrap page, per the theming
    decision and theming.md: the single `.audit-trail-root` element carrying
    data-at-theme="bootstrap" / data-at-dark, the page header (title + theme
    toggle), the stylesheet hook and the yielded body.

    The wrapper contract is theme-independent (the theming decision): same div, same
    data-at-* attributes, same scoping rules. The only Bootstrap-specific
    addition here is the vanilla-JS dark-mode toggle logic (mirroring
    data-bs-theme semantics within the package region per the theming decision) and
    the offcanvas drawer shell at the end (populated by the list view's
    progressive-enhancement script; invisible without JS, never an inert
    control).

    Nothing is copied from the read-only prototype (the theming decision): no CDN
    <link>/<script>, no FontAwesome (icons are inline SVG, decorative ones
    aria-hidden), no global localStorage key, no host <html> stamping in
    embedded mode.
--}}
@php
    $theme = $theme ?? 'bootstrap';
    $darkMode = $darkMode ?? 'auto';
    $isStandalone = ($isStandalone ?? false) === true;
    $assetUrl = $assetUrl ?? static fn (string $file): string => asset('vendor/audit-trail/' . $file);

    // The theming decision: `auto` is the only mode that pins a preference, so it is
    // the only mode that renders a toggle or runs a script.
    $showToggle = $darkMode === 'auto';
@endphp
<div class="audit-trail-root"
     id="audit-trail"
     data-at-theme="{{ $theme }}"
     data-at-dark="{{ $darkMode }}"
     style="min-height:100vh">
    @if (! $isStandalone)
        {{-- Embedded mode: the package owns no <head>, so its mandatory
             stylesheet is linked inside its own region instead. --}}
        <link rel="stylesheet" href="{{ $assetUrl('audit-trail-base.css') }}">
    @endif

    @if ($showToggle)
        {{--
            Pre-paint resolver (runs inside the wrapper before it paints):
            sets data-at-dark on the wrapper AND data-bs-theme on the same
            element (Bootstrap 5.3 convention within our scope). In standalone
            mode the <head> snippet already stamped <html>; here we ensure the
            wrapper is consistent. Namespaced storage key only.
        --}}
        <script>
            (function (root) {
                try {
                    var pin = localStorage.getItem('audit-trail:dark-mode');
                    if (pin !== 'light' && pin !== 'dark') {
                        pin = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                    }
                    root.setAttribute('data-at-dark', pin === 'dark' ? 'on' : 'off');
                    root.setAttribute('data-bs-theme', pin);
                    root.classList.toggle('dark', pin === 'dark');
                } catch (e) { /* storage disabled: media-query floor stands */ }
            }(document.currentScript.parentElement));
        </script>
    @endif

    <header class="container-xl at-header px-3 px-md-5 pt-4 pb-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <h1 class="at-title h4 fw-bold mb-0">
                {{ trans('audit-trail::messages.audit_log') }}
            </h1>

            @if ($showToggle)
                {{-- `d-none` until the resolver unhides: never an inert button. --}}
                <button type="button" class="at-btn at-icon-btn btn btn-sm btn-outline-secondary d-none"
                        data-at-toggle
                        aria-label="{{ trans('audit-trail::messages.toggle_theme') }}"
                        aria-pressed="false">
                    <svg class="at-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="18" height="18">
                        <circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"></circle>
                        <path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5L19 19M19 5l-1.5 1.5M6.5 17.5L5 19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                    </svg>
                </button>
                <script>
                    (function () {
                        var KEY = 'audit-trail:dark-mode';

                        function apply(root, dark) {
                            root.setAttribute('data-at-dark', dark ? 'on' : 'off');
                            root.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
                            root.classList.toggle('dark', dark);
                        }

                        // Unhide toggle after resolver ran
                        var root = document.querySelector('.audit-trail-root');
                        var btn = root && root.querySelector('[data-at-toggle]');
                        if (btn) { btn.classList.remove('d-none'); }

                        if (!root) return;

                        root.addEventListener('click', function (event) {
                            var button = event.target.closest('[data-at-toggle]');
                            if (!button) return;
                            var dark = root.getAttribute('data-at-dark') !== 'on';
                            apply(root, dark);
                            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
                            try { localStorage.setItem(KEY, dark ? 'dark' : 'light'); } catch (e) {}
                        });

                        // Cross-tab sync 
                        document.addEventListener('storage', function (event) {
                            if (event.key !== KEY) return;
                            document.querySelectorAll('.audit-trail-root').forEach(function (r) {
                                apply(r, event.newValue === 'dark');
                            });
                        });
                    }());
                </script>
            @endif
        </div>
    </header>

    <main class="container-xl at-page px-3 px-md-5 pb-5">
        @yield('audit-trail.body')
    </main>
</div>
