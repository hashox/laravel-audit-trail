<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests theme-selective publishing, the compiled-assets
 * publish tag, override resolution and safe upgrade behaviour for better theme
 * publishing.
 *
 * `audit-trail:publish --tag=views --theme=…` publishes one theme's view
 * subtree (plus the theme-agnostic components/ and lang/), and the new
 * `assets` tag copies resources/dist/* into the public tree.
 * A `custom` theme resolves through its own `ui.custom_view_namespace`
 * hint and renders real data (regression for the probe fix: the
 * cascade probes `<ns>::index`, the same name it renders), and the
 * published assets are what the layout links under `ui.assets = auto`.
 * An existing published file is never silently overwritten: republish
 * reports SKIPPED and preserves the host copy unless `--force` is given.
 * Published view overrides render against the real list/detail/diff data
 * the controller passes (paginator rows, the bound Audit, its diff).
 * `--force` re-syncs a customized file to the package default, which is
 * the documented upgrade path that keeps the rest of the tree intact.
 *
 * Publishing targets Testbench's skeleton base path; every created file and
 * directory (views, lang, public assets, config, migration stub) is removed in
 * tearDown so the suite stays hermetic and no published view shadows the
 * package view for a later test in the same process.
 *
 * The browser scenarios named in the QA note (publish into a genuine
 * temporary consumer, edit one view + one CSS token, republish) are reproduced
 * here against the Testbench skeleton, which is the same base path a real
 * `vendor:publish` writes to; a separate OS-level consumer app is not spun up.
 */
final class EnhancedPublishingTest extends TestCase
{
    private static ?object $baseMigration = null;

    /**
     * Absolute file paths this test may have written (config, migration stub);
     * removed in tearDown alongside the published directories.
     *
     * @var list<string>
     */
    private array $publishedFiles = [];

    /**
     * Temporary directory holding a runtime-registered custom theme namespace.
     */
    private ?string $customDir = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The override-render tests read the real table, so the publishable
        // consumer stub runs exactly as `migrate` would after publishing.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function tearDown(): void
    {
        foreach ($this->publishedFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->publishedFiles = [];

        File::deleteDirectory($this->app->resourcePath('views/vendor/audit-trail'));
        File::deleteDirectory($this->app->langPath('vendor/audit-trail'));
        File::deleteDirectory($this->app->publicPath('vendor/audit-trail'));

        if ($this->customDir !== null) {
            File::deleteDirectory($this->customDir);
            $this->customDir = null;
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Theme-selective view publishing + the assets tag
    // ------------------------------------------------------------------

    public function test_theme_filter_publishes_only_the_selected_theme_tree(): void
    {
        $dest = $this->app->resourcePath('views/vendor/audit-trail');

        $run = $this->runPublish(['--tag' => 'views', '--theme' => 'tailwind']);

        self::assertSame(0, $run['status']);
        self::assertFileExists($dest . '/tailwind/index.blade.php');
        self::assertFileExists($dest . '/tailwind/show.blade.php');
        self::assertFileExists($dest . '/tailwind/diff.blade.php');
        self::assertFileExists($dest . '/tailwind/layouts/app.blade.php');

        // A Tailwind host never receives the Bootstrap tree.
        self::assertDirectoryDoesNotExist($dest . '/bootstrap', 'The unselected theme must not be published.');

        // Theme-agnostic shared surface still ships with the views tag.
        self::assertFileExists($dest . '/components/diff.blade.php');
        self::assertFileExists($this->app->langPath('vendor/audit-trail/en/messages.php'));
    }

    public function test_bootstrap_theme_selection_is_symmetric(): void
    {
        $dest = $this->app->resourcePath('views/vendor/audit-trail');

        $run = $this->runPublish(['--tag' => 'views', '--theme' => 'bootstrap']);

        self::assertSame(0, $run['status']);
        self::assertFileExists($dest . '/bootstrap/index.blade.php');
        self::assertFileExists($dest . '/bootstrap/layouts/app.blade.php');
        self::assertDirectoryDoesNotExist($dest . '/tailwind', 'The unselected theme must not be published.');
        self::assertFileExists($dest . '/components/export-form.blade.php', 'Shared components publish for either theme.');
    }

    public function test_views_without_theme_publish_every_theme(): void
    {
        $dest = $this->app->resourcePath('views/vendor/audit-trail');

        self::assertSame(0, $this->runPublish(['--tag' => 'views'])['status']);

        self::assertFileExists($dest . '/tailwind/index.blade.php');
        self::assertFileExists($dest . '/bootstrap/index.blade.php');
    }

    public function test_assets_tag_copies_the_compiled_css_into_the_public_tree(): void
    {
        $css = $this->app->publicPath('vendor/audit-trail/audit-trail-base.css');

        $run = $this->runPublish(['--tag' => 'assets']);

        self::assertSame(0, $run['status']);
        self::assertStringNotContainsString('Nothing to publish yet', $run['text']);
        self::assertFileExists($css);
        self::assertStringContainsString('--at-accent: #FF9601', (string) File::get($css), 'The shipped palette token travels with the asset.');
    }

    public function test_all_publishes_config_migrations_views_and_assets(): void
    {
        $config = config_path('audit-trail.php');
        $migration = database_path('migrations/0001_01_01_000000_create_audit_logs_table.php');
        $this->publishedFiles[] = $config;
        $this->publishedFiles[] = $migration;

        $run = $this->runPublish(['--all' => true]);

        self::assertSame(0, $run['status']);
        self::assertFileExists($config);
        self::assertFileExists($migration);
        self::assertFileExists($this->app->resourcePath('views/vendor/audit-trail/tailwind/index.blade.php'));
        self::assertFileExists($this->app->resourcePath('views/vendor/audit-trail/bootstrap/index.blade.php'));
        self::assertFileExists($this->app->publicPath('vendor/audit-trail/audit-trail-base.css'));
    }

    public function test_unknown_theme_aborts_before_copying_any_view(): void
    {
        $dest = $this->app->resourcePath('views/vendor/audit-trail');

        $run = $this->runPublish(['--tag' => 'views', '--theme' => 'neon']);

        self::assertNotSame(0, $run['status']);
        self::assertStringContainsString('Unknown theme', $run['text']);
        // A typo must never silently publish every theme (or the shared lang).
        self::assertDirectoryDoesNotExist($dest);
        self::assertDirectoryDoesNotExist($this->app->langPath('vendor/audit-trail'));
    }

    // ------------------------------------------------------------------
    // No silent overwrite; --force is the upgrade path
    // ------------------------------------------------------------------

    public function test_republish_without_force_preserves_a_customized_view(): void
    {
        $dest = $this->app->resourcePath('views/vendor/audit-trail');
        self::assertSame(0, $this->runPublish(['--tag' => 'views', '--theme' => 'tailwind'])['status']);

        $file = $dest . '/tailwind/index.blade.php';
        $custom = "{{-- host customization --}}\nHOST-MARKER-AT030";
        File::put($file, $custom);

        $second = $this->runPublish(['--tag' => 'views', '--theme' => 'tailwind']);
        self::assertSame(0, $second['status']);
        self::assertStringContainsString('SKIPPED', $second['text']);
        self::assertSame($custom, (string) File::get($file), 'A host-customized published view must survive a republish.');

        // --force re-syncs to the package default — the documented upgrade path
        // that restores one file without touching the rest of the tree.
        $third = $this->runPublish(['--tag' => 'views', '--theme' => 'tailwind', '--force' => true]);
        self::assertSame(0, $third['status']);
        self::assertStringNotContainsString('HOST-MARKER-AT030', (string) File::get($file));
        self::assertStringContainsString('@extends', (string) File::get($file), 'Force restores the shipped template.');
    }

    public function test_republish_without_force_preserves_a_customized_asset(): void
    {
        self::assertSame(0, $this->runPublish(['--tag' => 'assets'])['status']);

        $css = $this->app->publicPath('vendor/audit-trail/audit-trail-base.css');
        File::append($css, "\n/* HOST-TOKEN-AT030 */\n");
        $before = (string) File::get($css);

        $second = $this->runPublish(['--tag' => 'assets']);
        self::assertStringContainsString('SKIPPED', $second['text']);
        self::assertSame($before, (string) File::get($css), 'A host CSS token must survive an asset republish.');
    }

    // ------------------------------------------------------------------
    // Custom namespace resolution + published assets drive the render
    // ------------------------------------------------------------------

    public function test_custom_namespace_views_resolve_and_render_real_data(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_name' => 'Custom Actor',
            'auditable_id' => 'article-custom-1',
            'old_values' => ['title' => 'before'],
            'new_values' => ['title' => 'after'],
            'changed_fields' => ['title'],
        ]);

        // A host's own theme namespace, registered exactly as theming.md
        // documents (no package file edited).
        $dir = $this->customDir = sys_get_temp_dir() . '/at030-custom-' . uniqid();
        File::ensureDirectoryExists($dir);
        File::put($dir . '/index.blade.php', "CUSTOM-INDEX\n@foreach (\$paginator->items() as \$row)\nROW:{{ \$row->user_name }}|{{ \$row->auditable_id }}|{{ \$row->new_values['title'] }}\n@endforeach");
        File::put($dir . '/show.blade.php', 'CUSTOM-SHOW {{ $audit->user_name }}|{{ $audit->auditable_id }}');
        File::put($dir . '/diff.blade.php', "CUSTOM-DIFF {{ \$audit->old_values['title'] }}=>{{ \$audit->new_values['title'] }}");

        $this->app['view']->addNamespace('my-audit-ui', $dir);
        config([
            'audit-trail.ui.theme' => 'custom',
            'audit-trail.ui.custom_view_namespace' => 'my-audit-ui',
        ]);

        // probe-fix regression: `custom` now resolves to the host views
        // (previously the dot-path probe degraded every custom theme to
        // Tailwind) and the pages render against the real controller data.
        $index = $this->get(route('audit-trail.index'))->assertOk()->getContent();
        self::assertStringContainsString('CUSTOM-INDEX', $index);
        self::assertStringContainsString('ROW:Custom Actor|article-custom-1|after', $index);

        $show = $this->get(route('audit-trail.show', ['audit' => $audit->id]))->assertOk()->getContent();
        self::assertStringContainsString('CUSTOM-SHOW Custom Actor|article-custom-1', $show);

        $diff = $this->get(route('audit-trail.diff', ['audit' => $audit->id]))->assertOk()->getContent();
        self::assertStringContainsString('CUSTOM-DIFF before=>after', $diff);
    }

    public function test_published_assets_are_linked_by_the_layout_under_auto(): void
    {
        $this->actingAsUser();

        // ui.assets defaults to `auto`: before publishing, the layout streams
        // through the package route; after publishing the assets tag, the same
        // `auto` resolves the host-served copy (theming.md).
        self::assertSame(0, $this->runPublish(['--tag' => 'assets'])['status']);
        self::assertFileExists($this->app->publicPath('vendor/audit-trail/audit-trail-base.css'));

        $html = $this->get(route('audit-trail.index'))->assertOk()->getContent();

        self::assertStringContainsString('http://localhost/vendor/audit-trail/audit-trail-base.css', $html);
        self::assertStringNotContainsString('/audit-trail/assets/', $html, 'The published file wins over the package asset route.');
    }

    // ------------------------------------------------------------------
    // Published view overrides render the real list/detail/diff data
    // ------------------------------------------------------------------

    public function test_published_view_overrides_render_real_list_detail_diff_data(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_name' => 'Override Actor',
            'auditable_id' => 'article-override-1',
            'old_values' => ['title' => 'old-headline'],
            'new_values' => ['title' => 'new-headline'],
            'changed_fields' => ['title'],
        ]);

        // Publish the theme tree, then customize only the published copies —
        // the package core under resources/views is never touched.
        $dest = $this->app->resourcePath('views/vendor/audit-trail');
        self::assertSame(0, $this->runPublish(['--tag' => 'views', '--theme' => 'tailwind'])['status']);
        self::assertFileExists($dest . '/tailwind/index.blade.php');

        File::put($dest . '/tailwind/index.blade.php', "HOST-INDEX\n@foreach (\$paginator->items() as \$row)\n{{ \$row->user_name }}|{{ \$row->auditable_id }}\n@endforeach");
        File::put($dest . '/tailwind/show.blade.php', 'HOST-SHOW {{ $audit->user_name }}|{{ $audit->auditable_id }}');
        File::put($dest . '/tailwind/diff.blade.php', "HOST-DIFF {{ \$audit->old_values['title'] }}=>{{ \$audit->new_values['title'] }}");

        // loadViewsFrom() only registers the published hint when the directory
        // already existed at boot; publishing happened after boot, so mirror
        // the real ordering (published ahead of the package path).
        $this->app['view']->getFinder()->prependNamespace('audit-trail', $dest);

        $index = $this->get(route('audit-trail.index'))->assertOk()->getContent();
        self::assertStringContainsString('HOST-INDEX', $index);
        self::assertStringContainsString('Override Actor|article-override-1', $index);

        $show = $this->get(route('audit-trail.show', ['audit' => $audit->id]))->assertOk()->getContent();
        self::assertStringContainsString('HOST-SHOW Override Actor|article-override-1', $show);

        $diff = $this->get(route('audit-trail.diff', ['audit' => $audit->id]))->assertOk()->getContent();
        self::assertStringContainsString('HOST-DIFF old-headline=>new-headline', $diff);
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
     * @param  array<string, mixed>  $attributes
     */
    private function seedAudit(array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Article',
            'auditable_id' => 'article-' . $sequence,
            'old_values' => ['title' => 'old-title'],
            'new_values' => ['title' => 'Alpha'],
            'changed_fields' => ['title'],
            'user_name' => 'Harness Actor',
            'user_email' => 'actor@example.test',
            'ip_address' => '203.0.113.1',
            'url' => '/articles/' . $sequence,
            'method' => 'POST',
            'source' => 'http',
            'guard' => 'web',
            'created_at' => '2026-11-25 09:00:00',
        ], $attributes));

        $audit->save();

        return $audit;
    }
}
