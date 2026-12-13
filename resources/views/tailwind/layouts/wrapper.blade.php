{{--
    Wrapper-contract region shared by every Tailwind page — PROTOTYPE PARITY
    (owner decision 2026-12-12, supersedes the theming decision for THIS theme): the
    markup now mirrors ui/ui-tailwind.html — brand logos (light/dark), title
    stack, accent Export slot and the FA-icon theme toggle. It still owns the
    single `.audit-trail-root` element carrying data-at-theme / data-at-dark
    so component pages (detail/diff/history…) keep their package CSS hooks.

    Embedded mode is retired for this theme (owner: "no need in app option"):
    layouts/app.blade.php always renders the full standalone document and
    links base.css in <head>, so this region never emits a stylesheet.

    Page sections: `audit-trail.toolbar` renders as a FULL-BLEED band between
    header and main (the prototype's sticky filter bar), `audit-trail.body`
    inside the centered container, `audit-trail.header-actions` in the header
    cluster. The dark-state script only ever writes the package's own storage
    key and this document — never host state.
--}}
@php
    /*
     * Contract with the includer (layouts/app.blade.php, the only one): it
     * passes `theme`, `darkMode`, `isStandalone` and an `assetUrl` callable
     * (theming.md source resolution lives there, because
     * a standalone page needs its <link> inside <head>).
     */
    $theme = $theme ?? 'tailwind';
    $darkMode = $darkMode ?? 'auto';
    $assetUrl = $assetUrl ?? static fn (string $file): string => asset('vendor/audit-trail/' . $file);

    // The theming decision: `auto` is the only mode that pins a preference, so it is
    // the only mode that renders a toggle or runs a script. `off` persists and
    // reads nothing; `on` is fully server-rendered.
    $showToggle = $darkMode === 'auto';
@endphp
<div class="audit-trail-root{{ $darkMode === 'on' ? ' dark' : '' }}"
     id="audit-trail"
     data-at-theme="{{ $theme }}"
     data-at-dark="{{ $darkMode }}">
    @if ($showToggle)
        {{--
            Runs while the parser is inside the wrapper — before this region
            paints (the theming decision "no FOUC") — and unhides the toggle below, so
            a visitor with JavaScript off never sees an inert control.
            Without the script the CSS `prefers-color-scheme` floor still
            decides, which is the whole no-JS contract for `auto`. Mirrors the
            class onto <html> so the Play CDN's `darkMode:'class'` and the
            pre-paint stamp in layouts/app.blade.php stay in agreement.
        --}}
        <script>
            (function (root) {
                try {
                    var pin = localStorage.getItem('audit-trail:dark-mode');
                    var dark = (pin === 'true' || pin === 'dark')
                        ? true
                        : ((pin === 'false' || pin === 'light')
                            ? false
                            : window.matchMedia('(prefers-color-scheme: dark)').matches);
                    root.setAttribute('data-at-dark', dark ? 'on' : 'off');
                    root.classList.toggle('dark', dark);
                    document.documentElement.classList.toggle('dark', dark);
                } catch (e) { /* storage disabled: media-query floor stands */ }
            }(document.currentScript.parentElement));
        </script>
    @endif

    {{-- No at-* surface hooks here: the prototype utilities own this chrome
         and base.css must never fight them (owner parity pass 2026-12-12). --}}
    <header class="max-w-[1400px] mx-auto px-4 md:px-8 pt-8 pb-6 flex flex-wrap items-center justify-between gap-4">
        <div class="flex items-center gap-3 min-w-0">
            {{-- THEME-AWARE LOGO (prototype markup): logo.png light, logo-dark.png dark. --}}
            <img src="{{ $assetUrl('logo.png') }}" alt="Laravel Audit Trail" class="w-48 dark:hidden">
            <img src="{{ $assetUrl('logo-dark.png') }}" alt="Laravel Audit Trail" class="w-48 hidden dark:block">

            <div class="min-w-0">
                <h1 class="text-xl md:text-2xl font-extrabold tracking-tight">
                    {{ trans('audit-trail::messages.audit_log') }}
                </h1>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ trans('audit-trail::messages.page_subtitle') }}</p>
            </div>
        </div>

        <div class="flex items-center gap-2">
            {{-- Per-page actions (e.g. the list page's export control).
                 Pages fill it with @section('audit-trail.header-actions'). --}}
            @yield('audit-trail.header-actions')

            @if ($showToggle)
            {{-- `hidden` until the resolver runs: never an inert button. --}}
            <button type="button" hidden
                    data-at-toggle
                    class="at-btn at-btn-ghost at-icon-btn w-9 h-9 rounded-lg border border-gray-200 dark:border-night-line flex items-center justify-center text-gray-500 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-night-hover transition-colors"
                    aria-label="{{ trans('audit-trail::messages.toggle_theme') }}"
                    aria-pressed="false">
                <i class="fa-solid fa-sun text-accent dark:hidden" aria-hidden="true"></i>
                <i class="fa-solid fa-moon hidden dark:block" aria-hidden="true"></i>
            </button>
            <script>
                (function () {
                    var KEY = 'audit-trail:dark-mode';

                    function apply(root, dark) {
                        root.setAttribute('data-at-dark', dark ? 'on' : 'off');
                        root.classList.toggle('dark', dark);
                        document.documentElement.classList.toggle('dark', dark);
                    }

                    document.addEventListener('click', function (event) {
                        var button = event.target.closest('[data-at-toggle]');
                        var root = button && button.closest('.audit-trail-root');
                        if (!root) {
                            return;
                        }
                        var dark = root.getAttribute('data-at-dark') !== 'on';
                        apply(root, dark);
                        button.setAttribute('aria-pressed', dark ? 'true' : 'false');
                        try {
                            localStorage.setItem(KEY, dark ? 'true' : 'false');
                        } catch (e) { /* ignore unavailable storage */ }
                    });

                    // Cross-tab sync; the key is owned by the package.
                    document.addEventListener('storage', function (event) {
                        if (event.key !== KEY) {
                            return;
                        }
                        document.querySelectorAll('.audit-trail-root').forEach(function (root) {
                            apply(root, event.newValue === 'true' || event.newValue === 'dark');
                        });
                    });
                }());
            </script>
            @endif
        </div>
    </header>

    {{-- Full-bleed band for the prototype's sticky filter toolbar (list page). --}}
    @yield('audit-trail.toolbar')

    <main class="max-w-[1400px] mx-auto px-4 md:px-8 py-6 pb-12">
        @yield('audit-trail.body')
    </main>
</div>
