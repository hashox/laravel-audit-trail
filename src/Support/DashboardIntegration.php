<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Hashox\AuditTrail\Data\MenuItem;
use Illuminate\Support\Facades\Route;

/**
 * Builder for the dashboard-integration data — the seam behind
 * the public `menu` helper and the menu-item component the
 * dashboard views ship.
 *
 * The integration methods this package supports without extra glue:
 * 1. link to the package route (`url()` below, route-generated so a changed
 * prefix or domain is reflected automatically);
 * 2. mount under a host prefix (the path is pure config);
 * 3. reuse {@see \Hashox\AuditTrail\Http\Controllers\AuditLogController} in
 * host routes (controllers are public, resolvable even
 * when package routes are disabled via `register_routes = false`);
 * 4./5. Blade components and JSON endpoints land with their own.
 *
 * @internal Implementation detail (src/Support/*); the public
 * surface is the `menu()` helper, the `Data\MenuItem` DTO shape and the
 * config keys they read.
 */
final class DashboardIntegration
{
    /** Example label; no config key is defined for it (bounded). */
    public const DEFAULT_LABEL = 'Audit Trail';

    /** Example icon; no config key is defined for it (bounded). */
    public const DEFAULT_ICON = 'history';

    /** Route name (without the prefix) of the dashboard list. */
    public const INDEX_ROUTE = 'index';

    private AuditConfig $config;

    private AuditGate $gate;

    public function __construct(?AuditConfig $config = null, ?AuditGate $gate = null)
    {
        $this->config = $config ?? AuditConfig::fromRuntime();
        $this->gate = $gate ?? app(AuditGate::class);
    }

    /**
     * The `permissions.view` ability name a host menu should check
     * before rendering the entry (the name is whatever config says).
     */
    public function viewPermission(): string
    {
        return $this->gate->abilityFor('view');
    }

    /**
     * URL of the dashboard list. Route-generated whenever the package routes
     * are registered (honors prefix/domain/name config automatically);
     * falls back to the configured path for hosts that disabled package
     * routes and mounted the controller themselves under `dashboard.path`.
     */
    public function url(): string
    {
        $name = $this->routeName(self::INDEX_ROUTE);

        if (Route::has($name)) {
            return route($name);
        }

        return url('/' . ltrim($this->config->path, '/'));
    }

    /**
     * Fully-qualified route name for a package route action, e.g.
     * `audit-trail.show`. Reads `route_name_prefix` — independent of the URL
     * prefix so names stay stable when the path moves.
     */
    public function routeName(string $action): string
    {
        $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail'));

        return ($prefix === '' ? 'audit-trail' : $prefix) . '.' . $action;
    }

    /**
     * Menu entry for the current viewer, or null when it must not render:
     * package/dashboard disabled, routes not registered, or the view
     * permission denied through the shared {@see AuditGate} seam — the same
     * decision path the routes themselves take. An unregistered ability
     * never hides the menu from a logged-in viewer; a registered one is
     * authoritative.
     */
    public function menuItem(mixed $user = null): ?MenuItem
    {
        if (! $this->config->enabled || ! $this->config->dashboardEnabled || ! $this->config->registerRoutes) {
            return null;
        }

        if (! $this->gate->permits('view', $user)) {
            return null;
        }

        return new MenuItem(
            label: self::DEFAULT_LABEL,
            url: $this->url(),
            permission: $this->viewPermission(),
            icon: self::DEFAULT_ICON,
        );
    }
}
