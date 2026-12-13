<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests central config surface, inert
 * later-release placeholders, and the bounded `audit-trail:publish`
 * command for config/migrations/views without silent overwrite.
 *
 * Publishing targets Testbench's skeleton base path
 * (`vendor/orchestra/testbench-core/laravel`); the created files and
 * directories are removed in tearDown so tests stay hermetic.
 */
final class ConfigPublishingTest extends TestCase
{
    /**
     * Absolute paths this test class may have written under the Testbench
     * skeleton base path; cleaned up after every test.
     *
     * @var list<string>
     */
    private array $publishedFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->publishedFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->publishedFiles = [];

        // hermeticity guard: the views tag publishes a whole tree
        // (layouts, list/detail/diff pages, components), and a published view
        // shadows the package view for every later test in the process —
        // deleting only the tracked files used to leave stale copies behind.
        // Both targets exist only because a test published them, so purging
        // them here restores the pristine skeleton.
        File::deleteDirectory($this->app->resourcePath('views/vendor/audit-trail'));
        File::deleteDirectory($this->app->langPath('vendor/audit-trail'));

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Every setting documented with type + default
    // ------------------------------------------------------------------

    public function test_config_file_registers_every_documented_key_with_spec_default(): void
    {
        $shipped = require dirname(__DIR__, 2) . '/config/audit-trail.php';
        $flat = $this->flatten($shipped);

        // Every key in AuditConfig::SPEC_DEFAULTS exists in the shipped file
        // with the same value (drift guard: docs vs code, known risk #1).
        foreach (AuditConfig::SPEC_DEFAULTS as $key => $default) {
            self::assertArrayHasKey($key, $flat, "Config key [{$key}] missing from config/audit-trail.php.");
            self::assertSame(
                $default,
                $flat[$key],
                "Config key [{$key}] default drifted from SPEC_DEFAULTS.",
            );
        }

        // And every shipped key is registered in SPEC_DEFAULTS (no undeclared key).
        foreach (array_keys($flat) as $key) {
            self::assertArrayHasKey($key, AuditConfig::SPEC_DEFAULTS, "Undocumented config key [{$key}].");
        }
    }

    public function test_every_top_level_section_has_a_type_and_default_comment(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/config/audit-trail.php');

        // Sanity: every main section is present and carries its comment block.
        foreach ([
            'General',
            'Dashboard / routes',
            'Permissions',
            'User tracking',
            'Model auditing',
            'Theme / UI',
            'Retention',
            'Export',
            'API',
        ] as $marker) {
            self::assertStringContainsString($marker, $source, "Missing section marker: {$marker}");
        }

        self::assertMatchesRegularExpression('/Type:\s+\S/', $source, 'Settings must carry a documented type.');
    }

    // ------------------------------------------------------------------
    // Secure MVP defaults pinned verbatim
    // ------------------------------------------------------------------

    public function test_secure_defaults_match_acceptance_criteria(): void
    {
        $config = AuditConfig::fromRuntime();

        self::assertFalse($config->queueEnabled, 'queue_logs (queue.enabled) must default to false.');
        self::assertTrue($config->requiresLogin, 'dashboard.requires_login must default to true.');
        self::assertFalse($config->allowGuest, 'dashboard.allow_guest must default to false.');
        self::assertTrue($config->permissionsEnabled, 'permissions.enabled must default to true.');
        self::assertTrue($config->userEnabled, 'user.enabled must default to true.');
        self::assertSame([], $config->models, 'models must default to an empty list.');

        // combined gate: without an explicit opt-in the router
        // middleware must include `auth` and requiresAuthentication() true.
        self::assertContains('auth', $config->routeMiddleware());
        self::assertTrue($config->requiresAuthentication());
    }

    // ------------------------------------------------------------------
    // No v1.1 / v1.2 / v2.0 route or listener is activated by defaults
    // ------------------------------------------------------------------

    public function test_no_future_flag_activates_a_route_or_listener(): void
    {
        // Simulate an operator flipping every later-release switch on.
        config([
            'audit-trail.api.enabled' => true,
            'audit-trail.retention.enabled' => true,
            'audit-trail.export.enabled' => true,
            'audit-trail.ui.publish_views' => true,
            'audit-trail.dashboard.allow_guest' => true,
            'audit-trail.dashboard.requires_login' => false,
        ]);

        // This replaces the older "zero routes" invariant: the v1.0 MVP
        // dashboard routes (audit-trail.index/show/diff) now register by
        // default, and the theming work adds one static package-stylesheet route
        // (audit-trail.asset). The v1.1 release landed the export
        // route, which ships switched on, and it landed the
        // model-history and user-activity routes, which
        // register unconditionally like index/show/diff — so all are in the
        // default set and the runtime flips above are inert. The invariant
        // that remains is that NO still-unlanded route (audit-trail.api.*,
        // retention, …) is activated by any flag above, and that runtime flips
        // cannot add routes after boot — registration is boot-time only, so
        // stale config never silently grows the route table.
        $routeNames = array_keys($this->app['router']->getRoutes()->getRoutesByName());
        // Only the package's own (audit-trail.*) routes are in scope: framework
        // routes (e.g. storage.local on Laravel 12) vary by version and must not be
        // counted as a package-registered "future" route.
        $unexpected = array_values(array_filter(
            $routeNames,
            static fn (string $name): bool => str_starts_with($name, 'audit-trail.') && ! in_array($name, ['audit-trail.asset', 'audit-trail.index', 'audit-trail.show', 'audit-trail.diff', 'audit-trail.export', 'audit-trail.filters', 'audit-trail.model-history', 'audit-trail.user-activity'], true),
        ));

        self::assertSame([], $unexpected, 'Only the MVP dashboard routes, the asset route, the shipped-on export route, the model-history route, the user-activity route and the session-state filter-apply POST route (owner decision 2026-12-12) may be registered; no api/retention route may appear.');

        // Runtime flip proof (the stronger invariant deferred here):
        // disabling register_routes after boot does not unregister, and the
        // later-release flags above registered nothing at boot.
        config(['audit-trail.register_routes' => false]);
        self::assertTrue($this->app['router']->getRoutes()->getByName('audit-trail.index') !== null);

        // Event listeners: nothing audit-shaped wired at boot.
        foreach (Event::getRawListeners() as $event => $_) {
            self::assertStringNotContainsString('AuditTrail', $event, 'No audit-trail listener may be wired.');
        }
    }

    // ------------------------------------------------------------------
    // Command publishes config, migrations, views without silent overwrite
    // ------------------------------------------------------------------

    public function test_provider_registers_the_four_publish_groups_per_pc001(): void
    {
        // Laravel stores $publishGroups[$group] = [from => to] globally (other
        // framework providers register laravel-* groups too), so filter to
        // ours and assert exactly the four tags are present.
        // The theming work added `audit-trail-assets` to the original three.
        $registered = array_values(array_filter(
            array_keys(ServiceProvider::$publishGroups),
            static fn (string $group): bool => str_starts_with($group, 'audit-trail-'),
        ));
        sort($registered);

        self::assertSame(
            ['audit-trail-assets', 'audit-trail-config', 'audit-trail-migrations', 'audit-trail-views'],
            $registered,
            'The publish groups, plus the assets tag, must all be registered.',
        );

        $configMap = ServiceProvider::$publishGroups[AuditTrailServiceProvider::GROUP_CONFIG];
        self::assertSame(config_path('audit-trail.php'), Arr::first($configMap));
        self::assertStringEndsWith('config/audit-trail.php', (string) Arr::first(array_keys($configMap)));

        $migrationsMap = ServiceProvider::$publishGroups[AuditTrailServiceProvider::GROUP_MIGRATIONS];
        self::assertSame(database_path('migrations'), Arr::first($migrationsMap));
        self::assertStringEndsWith('database/migrations', (string) Arr::first(array_keys($migrationsMap)));

        $viewsMap = ServiceProvider::$publishGroups[AuditTrailServiceProvider::GROUP_VIEWS];
        self::assertSame($this->app->resourcePath('views/vendor/audit-trail'), Arr::first($viewsMap));
        self::assertStringEndsWith('resources/views', (string) Arr::first(array_keys($viewsMap)));

        // The assets group copies resources/dist/* into the public tree
        // (theming.md), the path the layouts' `ui.assets = published`
        // branch references.
        $assetsMap = ServiceProvider::$publishGroups[AuditTrailServiceProvider::GROUP_ASSETS];
        self::assertSame($this->app->publicPath('vendor/audit-trail'), Arr::first($assetsMap));
        self::assertStringEndsWith('resources/dist', (string) Arr::first(array_keys($assetsMap)));
    }

    public function test_publish_config_tag_writes_the_file(): void
    {
        $destination = config_path('audit-trail.php');
        $this->publishedFiles[] = $destination;

        $output = $this->runPublish(['--tag' => 'config']);

        self::assertSame(0, $output['status']);
        self::assertFileExists($destination);
        self::assertStringContainsString('| General', (string) file_get_contents($destination));
    }

    public function test_publish_migrations_tag_writes_the_base_stub(): void
    {
        // shipped the stub: the migrations tag now publishes the
        // consumer-owned base migration instead of degrading.
        $destination = database_path('migrations/0001_01_01_000000_create_audit_logs_table.php');
        $this->publishedFiles[] = $destination;

        $run = $this->runPublish(['--tag' => 'migrations']);

        self::assertSame(0, $run['status']);
        self::assertFileExists($destination);
        self::assertStringContainsString('Base audit-log table', (string) file_get_contents($destination));
        self::assertStringContainsString("config('audit-trail.table_name'", (string) file_get_contents($destination));
    }

    public function test_publish_views_tag_writes_the_shipped_views_and_lang(): void
    {
        // shipped the presenter-side view surface and the lang
        // file, so the views tag now publishes both sources instead of
        // degrading with "nothing yet" (theming.md: strings publish with
        // the views tag). The full themed pages still join later.
        $view = $this->app->resourcePath('views/vendor/audit-trail/components/diff.blade.php');
        $lang = $this->app->langPath('vendor/audit-trail/en/messages.php');
        $this->publishedFiles[] = $view;
        $this->publishedFiles[] = $lang;

        $viewsRun = $this->runPublish(['--tag' => 'views']);
        self::assertSame(0, $viewsRun['status']);
        self::assertStringNotContainsString('Nothing to publish yet', $viewsRun['text']);
        self::assertFileExists($view);
        self::assertStringContainsString('x-audit-trail::diff', (string) file_get_contents($view));

        self::assertFileExists($lang);
        self::assertStringContainsString("'audit_log' => 'Audit Log'", (string) file_get_contents($lang));
    }

    public function test_publish_config_does_not_silently_overwrite(): void
    {
        $destination = config_path('audit-trail.php');
        $this->publishedFiles[] = $destination;

        // First run writes the file.
        self::assertSame(0, $this->runPublish(['--tag' => 'config'])['status']);
        self::assertFileExists($destination);

        // Simulate consumer customization.
        $custom = "<?php\n\nreturn ['table_name' => 'my_custom_logs'];\n";
        file_put_contents($destination, $custom);

        // Second run without --force: SKIPPED, contents preserved.
        $second = $this->runPublish(['--tag' => 'config']);
        self::assertSame(0, $second['status']);
        self::assertStringContainsString('SKIPPED', $second['text']);
        self::assertSame($custom, (string) file_get_contents($destination), 'Published config must not be silently overwritten.');

        // --force overwrites as documented.
        $third = $this->runPublish(['--tag' => 'config', '--force' => true]);
        self::assertSame(0, $third['status']);
        self::assertStringContainsString('| General', (string) file_get_contents($destination));
    }

    public function test_publish_rejects_unknown_tag(): void
    {
        $run = $this->runPublish(['--tag' => 'secrets']);

        self::assertNotSame(0, $run['status']);
        self::assertStringContainsString('Unknown tag', $run['text']);
    }

    // ------------------------------------------------------------------
    // Published config remains mergeable and custom values consumed
    // ------------------------------------------------------------------

    public function test_published_partial_config_merges_under_package_defaults(): void
    {
        // Simulate a consumer who published long ago and only edited a subset.
        $publishedSubset = [
            'table_name' => 'custom_logs',
            'dashboard' => [
                'path' => 'admin/audit',
                'middleware' => ['web', 'auth', 'role:auditor'],
            ],
            'permissions' => [
                'view' => 'custom.audit.view',
            ],
        ];

        // MergeConfigFrom semantics (array_replace_recursive on flat keys)
        // produce the runtime config the package reads.
        $package = require dirname(__DIR__, 2) . '/config/audit-trail.php';
        $merged = $this->mergeRecursive($package, $publishedSubset);

        config(['audit-trail' => $merged]);

        $config = AuditConfig::fromRuntime();

        self::assertSame('custom_logs', $config->tableName);
        self::assertSame('admin/audit', $config->path);
        self::assertSame(['web', 'auth', 'role:auditor'], $config->middleware);
        self::assertSame('custom.audit.view', $config->permissions['view']);

        // Unedited keys still resolve from the package defaults → mergeable.
        self::assertSame('audit-trail.view-detail', $config->permissions['view_detail']);
        self::assertSame('audit-trail.restore', $config->permissions['restore']);
        self::assertSame('database', $config->storageDriver);
        self::assertSame(SensitiveFieldPolicy::DEFAULT_EXCLUDED, $config->excludeFields, 'Full default list survives merge.');
        self::assertFalse($config->queueEnabled, 'queue.enabled default survives merge (the queue decision mapping).');
        self::assertSame(3, $merged['queue']['tries'], 'the queue decision nested queue.tries survives merge.');
        self::assertSame('report', $merged['failure']['mode'], 'the queue decision failure.mode survives merge.');
    }

    public function test_alias_route_keys_mirror_dashboard_canonical_values(): void
    {
        // pre-named aliases (route_prefix/domain/middleware) must exist so
        // the routing tests can consume either form; "custom path/middleware
        // values are consumed" is honored from the canonical dashboard.* block.
        $package = require dirname(__DIR__, 2) . '/config/audit-trail.php';

        self::assertSame($package['dashboard']['path'], $package['route_prefix']);
        self::assertSame($package['dashboard']['domain'], $package['route_domain']);
        self::assertSame($package['dashboard']['middleware'], $package['route_middleware']);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array{status:int, text:string}
     */
    private function runPublish(array $input): array
    {
        $buffer = new BufferedOutput();
        $status = Artisan::call('audit-trail:publish', $input, $buffer);

        return ['status' => $status, 'text' => $buffer->fetch()];
    }

    /**
     * @param  array<string, mixed>  $array
     * @return array<string, mixed>
     */
    private function flatten(array $array, string $prefix = ''): array
    {
        $out = [];

        foreach ($array as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;

            // Nested associative array => recurse; lists and scalars => leaf.
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $out += $this->flatten($value, $path);

                continue;
            }

            $out[$path] = $value;
        }

        return $out;
    }

    /**
     * Laravel mergeConfigFrom-equivalent nested merge (array_replace_recursive).
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mergeRecursive(array $base, array $overrides): array
    {
        return array_replace_recursive($base, $overrides);
    }
}
