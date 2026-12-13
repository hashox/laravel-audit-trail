<?php

declare(strict_types=1);

namespace Hashox\AuditTrail;

use Hashox\AuditTrail\Data\MenuItem;
use Hashox\AuditTrail\Support\DashboardIntegration;

if (! function_exists('Hashox\AuditTrail\menu')) {
    /**
     * Returns the dashboard menu entry for the current viewer, or null when the
     * entry should not be shown: the package or dashboard is disabled, the
     * package routes are not registered (register_routes = false), or the host
     * has a permissions.view ability defined and has denied it. The permission
     * check runs through the same gate the dashboard routes use, so the menu and
     * the routes always agree.
     */
    function menu(): ?MenuItem
    {
        return app(DashboardIntegration::class)->menuItem(auth()->user());
    }
}
