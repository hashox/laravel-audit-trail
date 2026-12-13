<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Data;

/**
 * Menu-integration data for host dashboards (Public).
 *
 * Plain readonly DTO: Filament navigations, Blade sidebars and custom admin
 * menus consume label/url/permission/icon without depending on any package
 * internal. Built by {@see \Hashox\AuditTrail\Support\DashboardIntegration}
 * and returned by the global `menu()` helper (`src/helpers.php`).
 */
final readonly class MenuItem
{
    public function __construct(
        public string $label,
        /** Route-generated URL of the dashboard list (never a hardcoded path). */
        public string $url,
        /** `permissions.view` ability name the host menu may re-check. */
        public string $permission,
        public string $icon = 'history',
    ) {}

    /**
     * Plain-array shape for menus that iterate data instead of objects.
     *
     * @return array{label: string, url: string, permission: string, icon: string}
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'url' => $this->url,
            'permission' => $this->permission,
            'icon' => $this->icon,
        ];
    }
}
