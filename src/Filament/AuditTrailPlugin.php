<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Hashox\AuditTrail\Filament\Pages\AuditLogs;
use Hashox\AuditTrail\Filament\Resources\AuditLogResource;

/**
 * Optional Filament panel plugin.
 *
 * OPT-IN: the host application registers this plugin explicitly in its
 * Filament panel provider (`$panel->plugin(AuditTrailPlugin::make())`).
 * Nothing here auto-discovers or self-registers — the Blade dashboard stays
 * fully functional when Filament is absent.
 *
 * Compatible version: filament/filament ^3.0, kept as a constant below.
 *
 * Authorization, tenant isolation, masking and guest defaults all delegate to
 * the same seams the Blade dashboard uses: AuditGate, TenantContext,
 * Audit::displayOldValues()/displayNewValues()/diffView() and the
 * AuditLogPolicy. No future restore, approval or analytics feature is implied.
 *
 * @internal Implementation detail under the Filament directory, replaceable in
 * any release; the public surface is the config keys and the
 * permission and authentication behaviors they enable.
 */
final class AuditTrailPlugin implements Plugin
{
    /** Recorded compatible Filament version constraint. */
    public const COMPATIBLE_FILAMENT_VERSION = '^3.0';

    public static function make(): static
    {
        return new static();
    }

    public function getId(): string
    {
        return 'audit-trail';
    }

    public function register(Panel $panel): void
    {
        $panel->resources([
            AuditLogResource::class,
        ]);

        $panel->pages([
            AuditLogs::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        // No boot-time side effects: authorization, tenant scoping and masking
        // are resolved per-request through the shared package seams.
    }
}
