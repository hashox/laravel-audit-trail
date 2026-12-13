<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Models\Audit;
use Orchestra\Testbench\TestCase;

/**
 * Tests optional Filament edition.
 *
 * Filament is a SUGGEST dependency, not installed in the test environment.
 * All Filament-class assertions use source-code inspection (file_get_contents)
 * rather than class loading, because extending a non-existent parent would
 * fatal. Runtime seam-delegation tests (tenant isolation, authorization)
 * exercise the shared package seams directly and verify the Resource source
 * delegates to them — the same pattern AuditApiTest uses for contract parity.
 */
final class FilamentEditionTest extends TestCase
{
    private const SRC = __DIR__ . '/../../src/Filament';

    protected function getPackageProviders($app): array
    {
        return [AuditTrailServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        $migration = require dirname(__DIR__, 2) . '/database/migrations/0001_01_01_000000_create_audit_logs_table.php';
        $migration->up();
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    private function pluginSource(): string
    {
        return (string) file_get_contents(self::SRC . '/AuditTrailPlugin.php');
    }

    private function resourceSource(): string
    {
        return (string) file_get_contents(self::SRC . '/Resources/AuditLogResource.php');
    }

    private function pagesSource(): string
    {
        return (string) file_get_contents(self::SRC . '/Pages/AuditLogs.php');
    }

    // ------------------------------------------------------------------
    // Opt-in, supported version recorded
    // ------------------------------------------------------------------

    public function test_plugin_file_exists(): void
    {
        self::assertFileExists(self::SRC . '/AuditTrailPlugin.php');
    }

    public function test_plugin_records_compatible_filament_version(): void
    {
        $source = $this->pluginSource();

        self::assertStringContainsString("COMPATIBLE_FILAMENT_VERSION = '^3.0'", $source);
    }

    public function test_plugin_implements_filament_plugin_interface(): void
    {
        $source = $this->pluginSource();

        self::assertStringContainsString('implements Plugin', $source);
        self::assertStringContainsString('use Filament\Contracts\Plugin', $source);
    }

    public function test_plugin_id_is_audit_trail(): void
    {
        $source = $this->pluginSource();

        self::assertStringContainsString("return 'audit-trail'", $source);
    }

    public function test_plugin_registers_resource_and_page(): void
    {
        $source = $this->pluginSource();

        self::assertStringContainsString('AuditLogResource::class', $source);
        self::assertStringContainsString('AuditLogs::class', $source);
    }

    public function test_filament_is_not_a_required_dependency(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        // Filament must NOT be in require or require-dev.
        self::assertArrayNotHasKey('filament/filament', $composer['require'] ?? []);
        self::assertArrayNotHasKey('filament/filament', $composer['require-dev'] ?? []);

        // Must be in suggest with the recorded version.
        self::assertArrayHasKey('suggest', $composer);
        self::assertArrayHasKey('filament/filament', $composer['suggest']);
        self::assertStringContainsString('^3.0', $composer['suggest']['filament/filament']);
    }

    // ------------------------------------------------------------------
    // List, detail, diff views exist
    // ------------------------------------------------------------------

    public function test_resource_file_exists(): void
    {
        self::assertFileExists(self::SRC . '/Resources/AuditLogResource.php');
    }

    public function test_pages_file_exists(): void
    {
        self::assertFileExists(self::SRC . '/Pages/AuditLogs.php');
    }

    public function test_resource_extends_filament_resource(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('extends Resource', $source);
        self::assertStringContainsString('use Filament\Resources\Resource', $source);
    }

    public function test_resource_declares_table_method(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('public static function table(Table $table): Table', $source);
    }

    public function test_resource_declares_infolist_method(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('public static function infolist(Infolist $infolist): Infolist', $source);
    }

    public function test_resource_pages_include_index_and_view(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString("'index' => AuditLogs::route", $source);
        self::assertStringContainsString("'view' => ViewAuditLog::route", $source);
    }

    public function test_list_page_extends_list_records(): void
    {
        $source = $this->pagesSource();

        self::assertStringContainsString('class AuditLogs extends ListRecords', $source);
        self::assertStringContainsString('use Filament\Resources\Pages\ListRecords', $source);
    }

    public function test_view_page_extends_view_record(): void
    {
        $source = $this->pagesSource();

        self::assertStringContainsString('class ViewAuditLog extends ViewRecord', $source);
        self::assertStringContainsString('use Filament\Resources\Pages\ViewRecord', $source);
    }

    public function test_resource_model_is_audit(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('$model = Audit::class', $source);
    }

    public function test_table_has_event_model_user_and_timestamp_columns(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString("TextColumn::make('event')", $source);
        self::assertStringContainsString("TextColumn::make('auditable_type')", $source);
        self::assertStringContainsString("TextColumn::make('user_name')", $source);
        self::assertStringContainsString("TextColumn::make('created_at')", $source);
    }

    public function test_infolist_has_diff_section(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString("Section::make(__('audit-trail::messages.diff'))", $source);
        self::assertStringContainsString('diffView()', $source);
    }

    // ------------------------------------------------------------------
    // Policies, tenant scope, masking, guest defaults match Blade
    // ------------------------------------------------------------------

    public function test_resource_delegates_authorization_to_audit_gate(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('use Hashox\AuditTrail\Support\AuditGate', $source);
        self::assertStringContainsString("permits('view'", $source);
        self::assertStringContainsString("permits('view_detail'", $source);
    }

    public function test_resource_delegates_tenant_isolation_to_tenant_context(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('use Hashox\AuditTrail\Support\TenantContext', $source);
        self::assertStringContainsString('recordVisible', $source);
        self::assertStringContainsString('->enabled()', $source);
        self::assertStringContainsString('resolveCurrent', $source);
        self::assertStringContainsString('includeNull', $source);
    }

    public function test_resource_uses_audit_model_display_methods_for_masking(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('diffView()', $source);
        self::assertStringContainsString('displayOldValues()', $source);
        self::assertStringContainsString('displayNewValues()', $source);
        self::assertStringContainsString('displayMetadata()', $source);
    }

    public function test_resource_uses_audit_presenter_for_formatting(): void
    {
        $source = $this->resourceSource();

        self::assertStringContainsString('use Hashox\AuditTrail\Support\AuditPresenter', $source);
        self::assertStringContainsString('AuditPresenter::format', $source);
        self::assertStringContainsString('AuditPresenter::classify', $source);
    }

    public function test_tenant_isolation_query_pattern_matches_blade_seam(): void
    {
        // Runtime proof: the TenantContext seam the Resource delegates to
        // produces the same isolation the Blade dashboard uses.
        $this->app['config']->set('audit-trail.tenant.enabled', true);
        $this->app['config']->set('audit-trail.tenant.column', 'tenant_id');

        $this->app->instance(
            \Hashox\AuditTrail\Contracts\TenantResolver::class,
            new class implements \Hashox\AuditTrail\Contracts\TenantResolver
            {
                public function resolve(): int|string|null
                {
                    return 'acme';
                }
            },
        );

        Audit::newFromEvent([
            'auditable_type' => 'App\Models\Post',
            'auditable_id' => '1',
            'event' => 'created',
            'tenant_id' => 'acme',
            'created_at' => now(),
        ])->save();

        Audit::newFromEvent([
            'auditable_type' => 'App\Models\Post',
            'auditable_id' => '2',
            'event' => 'updated',
            'tenant_id' => 'globex',
            'created_at' => now(),
        ])->save();

        $tenants = $this->app->make(\Hashox\AuditTrail\Support\TenantContext::class);
        $query = new \Hashox\AuditTrail\Queries\AuditLogQuery();
        $tenants->scope($query);

        $results = $query->toBase()->get();

        self::assertCount(1, $results);
        self::assertSame('acme', $results->first()->tenant_id);
    }

    public function test_null_scope_caller_sees_nothing_while_tenant_enabled(): void
    {
        $this->app['config']->set('audit-trail.tenant.enabled', true);

        $this->app->instance(
            \Hashox\AuditTrail\Contracts\TenantResolver::class,
            new class implements \Hashox\AuditTrail\Contracts\TenantResolver
            {
                public function resolve(): int|string|null
                {
                    return null;
                }
            },
        );

        Audit::newFromEvent([
            'auditable_type' => 'App\Models\Post',
            'auditable_id' => '1',
            'event' => 'created',
            'tenant_id' => 'acme',
            'created_at' => now(),
        ])->save();

        $tenants = $this->app->make(\Hashox\AuditTrail\Support\TenantContext::class);

        self::assertFalse($tenants->hasReadableScope());
    }

    public function test_authorization_gate_denies_unauthorized_for_view(): void
    {
        $this->app['config']->set('audit-trail.permissions.enabled', true);

        \Illuminate\Support\Facades\Gate::define('audit-trail.view', fn () => false);

        $gate = $this->app->make(\Hashox\AuditTrail\Support\AuditGate::class);

        self::assertFalse($gate->permits('view'));
    }

    public function test_authorization_gate_permits_authorized_for_view(): void
    {
        $this->app['config']->set('audit-trail.permissions.enabled', true);

        \Illuminate\Support\Facades\Gate::define('audit-trail.view', fn () => true);

        $user = new \Illuminate\Foundation\Auth\User();
        $this->actingAs($user);

        $gate = $this->app->make(\Hashox\AuditTrail\Support\AuditGate::class);

        self::assertTrue($gate->permits('view', $user));
    }

    // ------------------------------------------------------------------
    // Core package works without Filament
    // ------------------------------------------------------------------

    public function test_core_package_boots_without_filament_installed(): void
    {
        self::assertArrayHasKey(AuditTrailServiceProvider::class, $this->app->getLoadedProviders());
    }

    public function test_blade_dashboard_routes_register_without_filament(): void
    {
        $names = array_keys($this->app['router']->getRoutes()->getRoutesByName());

        self::assertContains('audit-trail.index', $names);
        self::assertContains('audit-trail.show', $names);
        self::assertContains('audit-trail.diff', $names);
    }

    public function test_filament_classes_are_not_autoloaded_at_boot(): void
    {
        // The Filament source files exist but their classes are NOT loaded
        // (no Filament parent classes available), proving opt-in isolation.
        self::assertFalse(class_exists('Filament\Resources\Resource', false));
        self::assertFalse(class_exists('Filament\Contracts\Plugin', false));
    }

    public function test_audit_model_functions_without_filament(): void
    {
        $audit = Audit::newFromEvent([
            'auditable_type' => 'App\Models\Post',
            'auditable_id' => '1',
            'event' => 'created',
            'new_values' => ['title' => 'Hello'],
            'changed_fields' => ['title'],
            'created_at' => now(),
        ]);
        $audit->save();

        self::assertSame(['title' => 'Hello'], $audit->displayNewValues());
        self::assertSame(['title'], $audit->changedFieldsView());
    }

    // ------------------------------------------------------------------
    // No restore, approval, or analytics implied
    // ------------------------------------------------------------------

    public function test_resource_denies_create_edit_delete(): void
    {
        $source = $this->resourceSource();

        // canCreate, canEdit, canDelete, canDeleteAny all return false.
        self::assertStringContainsString('public static function canCreate(): bool', $source);
        self::assertStringContainsString('public static function canEdit(Model $record): bool', $source);
        self::assertStringContainsString('public static function canDelete(Model $record): bool', $source);
        self::assertStringContainsString('public static function canDeleteAny(): bool', $source);

        // Each write-denial method body contains only `return false`.
        foreach (['canCreate', 'canEdit', 'canDelete', 'canDeleteAny'] as $method) {
            $pattern = '/public static function ' . $method . '\([^)]*\): bool\s*\{\s*return false;\s*\}/';
            self::assertMatchesRegularExpression($pattern, $source, "{$method} must return false.");
        }
    }

    public function test_no_restore_or_approval_actions_in_resource_source(): void
    {
        $source = $this->resourceSource();

        // No Filament action class or route implying restore/approval/analytics.
        self::assertStringNotContainsString('RestoreAction', $source);
        self::assertStringNotContainsString('ApprovalAction', $source);
        self::assertStringNotContainsString('AnalyticsAction', $source);
        self::assertStringNotContainsString('DeleteAction', $source);
        self::assertStringNotContainsString('BulkActionGroup', $source);
    }

    public function test_plugin_does_not_register_restore_or_analytics_pages(): void
    {
        $source = $this->pluginSource();

        // No page/resource class implying restore, approval or analytics.
        self::assertStringNotContainsString('RestoreAudit', $source);
        self::assertStringNotContainsString('ApprovalWorkflow', $source);
        self::assertStringNotContainsString('AnalyticsPage', $source);
        self::assertStringNotContainsString('Analytics', $source);
    }

    public function test_no_form_method_in_resource(): void
    {
        // A read-only resource has no create/edit form (write-once).
        $source = $this->resourceSource();

        self::assertStringNotContainsString('public static function form(', $source);
    }
}
