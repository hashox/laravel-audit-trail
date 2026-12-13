<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Contracts\View\View;

/**
 * The theme / layout render cascade shared by every dashboard
 * controller that answers a themed HTML page (extraction).
 *
 * This is the exact cascade that lived privately inside
 * {@see AuditLogController} (list/detail/diff). Model history
 * is a second read-and-render dashboard surface that must resolve the theme,
 * the custom namespace, the embedded host layout and the tri-state dark mode
 * *identically* — a page that drifted from the list theme would break the
 * "one dashboard, one theme" contract. Because {@see AuditLogController}
 * is `final` (it cannot be extended) and the cascade is behavior rather than
 * state, it is shared as a trait: one implementation, consumed by both
 * controllers, so the fallback rules can never diverge between pages.
 *
 * The cascade itself is unchanged by the extraction — same custom-namespace
 * probe, same `view->exists` soft fallback to Tailwind (the theming decision's rule
 * 5: never a blank page), same `ui.layout` embedding and same dark-mode
 * vocabulary guard.
 *
 * @internal Implementation detail (src/Http/Controllers/*); the
 * observable surface is the rendered theme, not this trait.
 */
trait RendersThemedAuditViews
{
    /**
     * Themes with shipped views. `bootstrap` joined; until a
     * theme has views it resolves through the same fallback as `auto`
     * (bounded decision, the theming decision's rule 5: Tailwind is the safe default,
     * never a blank page).
     */
    private const THEMES = ['tailwind', 'bootstrap'];

    /**
     * Render `audit-trail::<theme>::<view>` through the theming decision cascade:
     * an explicit `custom` theme with a configured namespace (or published
     * views) wins, otherwise the resolved framework theme, otherwise the
     * safe Tailwind fallback. `loadViewsFrom()` already puts the host's
     * published copy under `resources/views/vendor/audit-trail/` ahead of the
     * package path (publish-and-override), so an override needs no
     * extra probing here.
     *
     * Bounded decision: the Tailwind theme ships views from and
     * Bootstrap. A `custom` namespace whose views do not exist
     * yet falls back to Tailwind instead of throwing a MissingViewException
     * — the theming decision's rule 5 prescribes exactly that degradation. The boot-time
     * `ConfigurationException` for an *invalid* `ui.theme` value belongs to
     * the theme-resolution/assets, which owns that exception class.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $query
     */
    private function render(string $view, array $data, array $query = []): View
    {
        $config = AuditConfig::fromRuntime();
        $theme = $this->resolveTheme($config->uiTheme);
        $name = $this->viewName($view, $theme);

        if ($theme !== 'tailwind' && ! view()->exists($name)) {
            $theme = 'tailwind';
            $name = $this->viewName($view, $theme);
        }

        return view($name, $data + [
            'theme' => $theme,
            'darkMode' => $this->resolveDarkMode($config->uiDarkMode),
            'hostLayout' => $this->resolveLayout($config),
            'query' => $query,
        ]);
    }

    /**
     * Fully-qualified view name for a theme: shipped themes live under the
     * package hint namespace in a theme subdirectory
     * (`audit-trail::tailwind.index`), a custom theme under its own
     * (`my-audit-ui::index`, theming.md).
     */
    private function viewName(string $view, string $theme): string
    {
        if ($theme === 'custom') {
            return (string) config('audit-trail.ui.custom_view_namespace') . '::' . $view;
        }

        return 'audit-trail::' . $theme . '.' . $view;
    }

    /**
     * The theming decision (theming.md): `auto` resolves deterministically.
     * Full marker detection (tailwind.config / package.json / scss probes)
     * is the assets feature's surface; in v1.0 every non-custom value ends up
     * on a shipped theme, so `auto` and unknown values resolve to `tailwind`
     * — the documented safe fallback. Explicit `bootstrap` passes through.
     */
    private function resolveTheme(string $theme): string
    {
        if ($theme === 'custom') {
            $namespace = config('audit-trail.ui.custom_view_namespace');

            // fix: probe the SAME hint-namespace name viewName renders
            // (`<ns>::index`), not a dot-path (`<ns>.index`). FileViewFinder only
            // consults a registered namespace hint when the name contains `::`;
            // the previous dot-path probe never saw a host-registered
            // `custom_view_namespace` (theming.md, the theming decision's rule 2) and
            // silently degraded every custom theme to Tailwind.
            if (is_string($namespace) && $namespace !== '' && view()->exists("{$namespace}::index")) {
                return 'custom';
            }

            // rule 2/3 with no reachable custom views: fall back soft,
            // keeping the published-view override path in play.
            return self::THEMES[0];
        }

        return in_array($theme, self::THEMES, true) ? $theme : self::THEMES[0];
    }

    /**
     * Embedded layout resolution (theming.md): `ui.layout` names a
     * host-owned package-shaped stub view that yields `audit-trail.content`.
     * A missing/unresolvable view name degrades to standalone rather than
     * breaking the page (the theming decision's fail-soft rule). The Tailwind theme
     * IGNORES this value (owner decision 2026-12-12, restated in the theming
     * decision's addendum: prototype-parity standalone only); it still reaches
     * the Bootstrap
     * theme through the shared view data.
     */
    private function resolveLayout(AuditConfig $config): ?string
    {
        $layout = config('audit-trail.ui.layout');

        return is_string($layout) && $layout !== '' && view()->exists($layout) ? $layout : null;
    }

    /**
     * Tri-state dark mode (`ui.dark_mode`, the theming decision). An
     * out-of-vocabulary value resolves to `auto` — the CSS floor is
     * OS-following, which is the least-surprising safe reading.
     */
    private function resolveDarkMode(string $mode): string
    {
        return in_array($mode, ['auto', 'on', 'off'], true) ? $mode : 'auto';
    }
}
