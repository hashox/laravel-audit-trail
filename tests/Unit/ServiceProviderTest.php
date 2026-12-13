<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Managers\AuditManagerImpl;
use LogicException;
use Orchestra\Testbench\TestCase;

/**
 * Tests composer metadata + auto-discovery,
 * container resolution of the public manager, and absence of demo data
 * or claimed dashboard functionality.
 */
final class ServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AuditTrailServiceProvider::class];
    }

    public function test_composer_metadata_matches_signed_support_matrix(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame('hashox/laravel-audit-trail', $composer['name']);
        self::assertSame('MIT', $composer['license']);
        self::assertSame('library', $composer['type']);
        // The support matrix, verbatim constraints.
        self::assertSame('^8.3', $composer['require']['php']);
        self::assertSame('^12.0 || ^13.0', $composer['require']['laravel/framework']);
        // PSR-4 contract, per the public-API decision.
        self::assertSame('src/', $composer['autoload']['psr-4']['Hashox\\AuditTrail\\']);
    }

    public function test_provider_is_declared_for_laravel_auto_discovery(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertContains(
            AuditTrailServiceProvider::class,
            $composer['extra']['laravel']['providers'] ?? [],
            'Provider must be auto-discovered without host application edits.'
        );
        self::assertTrue(class_exists(AuditTrailServiceProvider::class));
    }

    public function test_provider_is_registered_by_testbench_without_host_edits(): void
    {
        self::assertArrayHasKey(AuditTrailServiceProvider::class, $this->app->getLoadedProviders());
    }

    public function test_public_manager_resolves_through_documented_container_contract(): void
    {
        $manager = $this->app->make(AuditManager::class);

        self::assertInstanceOf(AuditManager::class, $manager);
        self::assertInstanceOf(AuditManagerImpl::class, $manager);
    }

    public function test_manager_contract_resolves_identically_when_type_hinted(): void
    {
        $resolved = $this->app->call(fn (AuditManager $auditManager): AuditManager => $auditManager);

        self::assertSame($this->app->make(AuditManager::class), $resolved);
    }

    public function test_manager_binding_is_shared_singleton(): void
    {
        self::assertSame(
            $this->app->make(AuditManager::class),
            $this->app->make(AuditManager::class),
        );
    }

    /**
     * Guard, narrowed by: the lifecycle capture seam is implemented
     * (evidenced by tests/Feature/AuditCaptureTest), so the seams this feature
     * did not land — custom-event logging and suspension — must still
     * fail loudly instead of silently no-oping.
     */
    public function test_unlanded_custom_logging_seam_still_fails_fast(): void
    {
        $manager = $this->app->make(AuditManager::class);

        $this->expectException(LogicException::class);
        $manager->logCustom('user.login');
    }

    public function test_unlanded_disable_suspension_seam_still_fails_fast(): void
    {
        $manager = $this->app->make(AuditManager::class);

        $this->expectException(LogicException::class);
        $manager->disabled(static fn (): bool => true);
    }

    /**
     * Guard, updated, and: the
     * v1.0 MVP dashboard routes (list/detail/diff) plus the single
     * package-static CSS delivery route register by default, together with the
     * v1.1 export route that `export.enabled` turns on by default, the
     * v1.1 model-history route, the v1.1 user-activity route and the
     * filter-apply route (`audit-trail.filters`, owner decision 2026-12-12:
     * filter forms POST + session PRG so parameters stay out of the URL),
     * which register unconditionally like index/show/diff as `view`-gated reads. The
     * guard stays "only the claimed routes exist" — no not-yet-landed surface
     * (api, and restore while `restore.enabled` is off) may be routable.
     * Full route/config/permission behavior is evidenced in
     * tests/Feature/AuditDashboardRoutesTest, export in
     * tests/Feature/AuditExportTest, model history in
     * tests/Feature/ModelHistoryTest, user activity in
     * tests/Feature/UserActivityTest, asset behavior in
     * tests/Feature/TailwindDashboardTest.
     */
    public function test_clean_scaffold_registers_only_the_mvp_dashboard_routes(): void
    {
        // Scope to the package's own routes: Laravel registers extra named routes
        // that vary by version (e.g. storage.local on Laravel 12), outside this guard.
        $names = array_values(array_filter(
            array_keys($this->app['router']->getRoutes()->getRoutesByName()),
            static fn (string $name): bool => str_starts_with($name, 'audit-trail.'),
        ));
        sort($names);

        self::assertSame(
            ['audit-trail.asset', 'audit-trail.diff', 'audit-trail.export', 'audit-trail.filters', 'audit-trail.index', 'audit-trail.model-history', 'audit-trail.show', 'audit-trail.user-activity'],
            $names,
            'Only the MVP dashboard routes, the asset route, the export route, the filter-apply route, the model-history route and the user-activity route may register by default.',
        );
    }

    public function test_package_contains_no_demo_data_or_unclassified_source(): void
    {
        $root = dirname(__DIR__, 2);

        // Guard: no demo/seed directories ship with the package skeleton.
        foreach (['demo', 'example', 'stubs-demo'] as $dir) {
            self::assertDirectoryDoesNotExist($root . '/' . $dir);
        }

        // Database/ exists only as the publishable migration-stub
        // source — no seeders, no extra migration files there.
        // Package-owned runtime migrations live in the separate,
        // never-published database/migrations-runtime group.
        self::assertDirectoryExists($root . '/database/migrations');
        self::assertSame(
            ['0001_01_01_000000_create_audit_logs_table.php'],
            array_values(array_filter(
                scandir($root . '/database/migrations') ?: [],
                static fn (string $f): bool => str_ends_with($f, '.php'),
            )),
            'Only the base publishable stub may ship in the consumer-owned group.',
        );
        self::assertSame(
            [
                '2026_11_26_000001_add_entry_uuid_to_audit_logs_table.php',
                '2026_11_30_000001_add_tenant_index_to_audit_logs_table.php',
                '2026_12_10_000001_add_integrity_and_archive_tables.php',
                '2026_12_11_000001_create_audit_comments_and_tags.php',
            ],
            array_values(array_filter(
                scandir($root . '/database/migrations-runtime') ?: [],
                static fn (string $f): bool => str_ends_with($f, '.php'),
            )),
            'The package-owned runtime group holds exactly the entry_uuid, tenant_index, integrity/archive and comments/tags migrations.',
        );
        self::assertDirectoryDoesNotExist($root . '/database/seeders');

        // The public-API decision: every src/ file must be on the surface map.
        $allowed = [
            'Actions/ApprovalAuditCoordinator.php',
            'Actions/AuditContext.php',
            'Actions/AuthAuditRecorder.php',
            'Actions/BuildAuditAnalytics.php',
            'Actions/BuildAuditLogBatch.php',
            'Actions/BuildAuditPayload.php',
            'Actions/ExportAuditLogs.php',
            'Actions/PersistAuditEvent.php',
            'Actions/RecordCustomAudit.php',
            'Actions/ResolveAuditContext.php',
            'Actions/RestoreAuditVersion.php',
            'AuditTrailServiceProvider.php',
            'Concerns/Auditable.php',
            'Console/AnonymizeAuditUserCommand.php',
            'Console/ArchiveAuditLogsCommand.php',
            'Console/PruneAuditLogsCommand.php',
            'Console/PublishAuditTrailCommand.php',
            'Console/VerifyAuditIntegrityCommand.php',
            'Contracts/AlertDispatcher.php',
            'Contracts/ApprovalWorkflowAdapter.php',
            'Contracts/AuditManager.php',
            'Contracts/AuditStorage.php',
            'Contracts/ProvidesAuditPayload.php',
            'Contracts/TenantResolver.php',
            'Contracts/UserResolver.php',
            'Data/AuditUser.php',
            'Data/MenuItem.php',
            'Exceptions/AuditWriteException.php',
            'Filament/AuditTrailPlugin.php',
            'Filament/Pages/AuditLogs.php',
            'Filament/Resources/AuditLogResource.php',
            'Http/Controllers/AnalyticsController.php',
            'Http/Controllers/Api/AuditAnnotationController.php',
            'Http/Controllers/Api/AuditLogController.php',
            'Http/Controllers/AuditAssetController.php',
            'Http/Controllers/AuditLogController.php',
            'Http/Controllers/ExportAuditController.php',
            'Http/Controllers/ModelHistoryController.php',
            'Http/Controllers/RendersThemedAuditViews.php',
            'Http/Controllers/RestoreAuditController.php',
            'Http/Controllers/UserActivityController.php',
            'Http/Middleware/AuthorizeAuditAccess.php',
            'Http/Middleware/ValidateGuestAccess.php',
            'Http/Requests/Api/AuditListRequest.php',
            'Http/Requests/AuditListRequest.php',
            'Http/Resources/AuditResource.php',
            'Jobs/StoreAuditLog.php',
            'Jobs/StoreAuditLogBatch.php',
            'Listeners/ApprovalAuditListener.php',
            'Listeners/AuditAlertListener.php',
            'Listeners/AuthAuditListener.php',
            'Listeners/CustomAuditListener.php',
            'Managers/AuditManagerImpl.php',
            'Models/Audit.php',
            'Notifications/AuditAlertNotification.php',
            'Notifications/WebhookAlertDispatcher.php',
            'Observers/AuditObserver.php',
            'Policies/AuditLogPolicy.php',
            'Queries/AuditLogQuery.php',
            'Resolvers/GuardUserResolver.php',
            'Services/AuditIntegrityService.php',
            'Storage/DatabaseStorage.php',
            'Support/AuditConfig.php',
            'Support/AuditGate.php',
            'Support/AuditPresenter.php',
            'Support/AuditTypeResolver.php',
            'Support/AuditValueSanitizer.php',
            'Support/AuditableRegistry.php',
            'Support/DashboardIntegration.php',
            'Support/RequestSource.php',
            'Support/SensitiveFieldPolicy.php',
            'Support/TenantContext.php',
            'Support/ValueMasker.php',
            'helpers.php',
        ];
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src/')));
            }
        }
        sort($found);
        self::assertSame($allowed, $found, 'src/ contains files not classified.');
    }
}
