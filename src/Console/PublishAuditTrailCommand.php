<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Console;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Finder\Finder;

/**
 * Bounded publishing wrapper for the audit-trail publish groups: config,
 * migrations, views and assets.
 *
 * @internal Command name `audit-trail:publish` and the config|migrations|views|
 * assets tags are public; the implementation (including the
 * `--theme` filter) may change freely.
 *
 * Guarantees:
 * - Accepts short tag aliases (`config`, `migrations`, `views`, `assets`) as
 * well as the full `audit-trail-*` group names, in any combination, plus
 * `--all`.
 * - Never silently overwrites: existing destination files are reported as
 * SKIPPED and left untouched unless `--force` is given.
 * - Theme-selective views ("better theme publishing"): `--theme=
 * tailwind|bootstrap` narrows the `views` group to one theme's subtree plus
 * the theme-agnostic shared files (`components/`, `lang/`), so a Bootstrap
 * host never receives the Tailwind tree and vice versa. Omitting `--theme`
 * publishes every theme, exactly as `vendor:publish --tag=audit-trail-views`
 * does. Assets are theme-agnostic (only the shared base CSS ships), so
 * `--theme` never filters the `assets` group.
 * - Degrades gracefully: a group whose package source path does not exist yet
 * prints a notice instead of failing, so publishing never implies unfinished
 * features exist.
 * - Unknown tags or an unknown `--theme` fail with the valid list (no
 * accidental wildcard publish).
 */
class PublishAuditTrailCommand extends Command
{
    /**
     * Laravel-populated console view components (declared so subclasses of
     * undeclared dynamic properties stay legal under strict typing).
     *
     * @var Factory
     */
    protected $components;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit-trail:publish
                    {--tag=* : One or many of config, migrations, views, assets (or full audit-trail-* group names)}
                    {--all : Publish every audit-trail group}
                    {--theme= : Publish only this theme\'s views (tailwind|bootstrap); views group only}
                    {--force : Overwrite any existing published files}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Publish the audit-trail config, migrations, views and assets (never overwrites without --force)';

    /**
     * Short tag alias => registered publish group.
     *
     * @var array<string, string>
     */
    private const TAG_ALIASES = [
        'config' => AuditTrailServiceProvider::GROUP_CONFIG,
        'migrations' => AuditTrailServiceProvider::GROUP_MIGRATIONS,
        'views' => AuditTrailServiceProvider::GROUP_VIEWS,
        'assets' => AuditTrailServiceProvider::GROUP_ASSETS,
    ];

    /**
     * Theme subdirectories shipped under `resources/views` (mirrors
     * RendersThemedAuditViews::THEMES). A `--theme` filter keeps the selected
     * theme's subtree and drops the others; files not under any of these
     * directories (`components/`, `lang/…`) are theme-agnostic and always
     * publish.
     *
     * @var list<string>
     */
    private const VIEW_THEMES = ['tailwind', 'bootstrap'];

    /**
     * Validated `--theme` filter for this run, or null when every theme is
     * published. Resolved once in handle() and read while walking a directory.
     */
    private ?string $themeFilter = null;

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $groups = $this->resolveGroups();

        if ($groups === []) {
            return self::FAILURE;
        }

        if (! $this->resolveThemeFilter()) {
            return self::FAILURE;
        }

        $anythingPublished = false;

        foreach ($groups as $group) {
            foreach ($this->groupPaths($group) as $source => $destination) {
                $anythingPublished |= $this->publishPair($source, $destination, $group);
            }
        }

        if (! $anythingPublished) {
            $this->components->info('No files were published (nothing new or --force not given).');
        }

        return self::SUCCESS;
    }

    /**
     * Validate `--theme` into {@see self::$themeFilter}. Returns false (after
     * emitting the valid list) on an unknown theme so the run aborts before any
     * file is copied — a typo must never silently publish every theme.
     */
    protected function resolveThemeFilter(): bool
    {
        $requested = $this->option('theme');

        if (! is_string($requested) || trim($requested) === '') {
            $this->themeFilter = null;

            return true;
        }

        $theme = strtolower(trim($requested));

        if (! in_array($theme, self::VIEW_THEMES, true)) {
            $this->components->error(
                "Unknown theme [{$requested}]. Valid themes: " . implode(', ', self::VIEW_THEMES) . '.',
            );

            return false;
        }

        $this->themeFilter = $theme;

        return true;
    }

    /**
     * Whether a views-tree relative path survives the active `--theme` filter.
     *
     * A path under a *known* theme directory is kept only when it is the
     * selected theme; a path under no theme directory (`components/…`,
     * `en/messages.php`) is theme-agnostic and always kept. With no filter
     * active everything is kept.
     */
    protected function passesThemeFilter(string $relativePath): bool
    {
        if ($this->themeFilter === null) {
            return true;
        }

        foreach (self::VIEW_THEMES as $theme) {
            if (str_starts_with($relativePath, $theme . '/')) {
                return $theme === $this->themeFilter;
            }
        }

        return true;
    }

    /**
     * Normalize --tag/--all input into registered group names. On an unknown
     * tag, emits the error listing valid values and returns [].
     *
     * @return list<string>
     */
    protected function resolveGroups(): array
    {
        if ($this->option('all')) {
            return array_values(self::TAG_ALIASES);
        }

        $requested = array_values(array_filter(
            (array) $this->option('tag'),
            static fn (mixed $tag): bool => is_string($tag) && $tag !== '',
        ));

        if ($requested === []) {
            $this->components->error('Specify at least one --tag=config|migrations|views (or --all).');

            return [];
        }

        $groups = [];

        foreach ($requested as $tag) {
            if (isset(self::TAG_ALIASES[$tag])) {
                $groups[] = self::TAG_ALIASES[$tag];

                continue;
            }

            if (in_array($tag, self::TAG_ALIASES, true)) {
                $groups[] = $tag;

                continue;
            }

            $this->components->error(
                "Unknown tag [{$tag}]. Valid tags: " . implode(', ', array_keys(self::TAG_ALIASES))
                . ' (or full group names: ' . implode(', ', self::TAG_ALIASES) . ').',
            );

            return [];
        }

        return array_values(array_unique($groups));
    }

    /**
     * Registered from=>to paths for one publish group (resolves every
     * provider registered under that group name).
     *
     * @return array<string, string>
     */
    protected function groupPaths(string $group): array
    {
        return ServiceProvider::pathsToPublish(null, $group);
    }

    /**
     * Publish one registered source (file or directory) to its destination.
     *
     * @return bool Whether at least one file was actually written.
     */
    protected function publishPair(string $source, string $destination, string $group): bool
    {
        $files = $this->laravel->make(Filesystem::class);

        if (is_dir($source)) {
            return $this->publishDirectory($files, $source, $destination, $group);
        }

        if (! file_exists($source)) {
            $this->components->warn(
                "Nothing to publish yet for [{$group}]: package source [{$source}] is not shipped in this release.",
            );

            return false;
        }

        if ($files->exists($destination) && ! $this->option('force')) {
            $this->components->twoColumnDetail(
                sprintf('File [%s] already exists', $this->relativeDestination($destination)),
                '<fg=yellow;options=bold>SKIPPED</>',
            );

            return false;
        }

        $this->createParentDirectory($files, dirname($destination));
        $files->copy($source, $destination);
        $this->status($source, $destination, 'file');

        return true;
    }

    /**
     * Recursively publish a package source directory, skipping (never
     * silently overwriting) existing destination files unless --force.
     */
    protected function publishDirectory(Filesystem $files, string $source, string $destination, string $group): bool
    {
        $finder = (new Finder())->files()->in($source);

        if (! $finder->hasResults()) {
            $this->components->warn(
                "Nothing to publish yet for [{$group}]: package source directory [{$this->relativeDestination($source)}] is empty.",
            );

            return false;
        }

        $written = false;

        foreach ($finder as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            // Theme-selective publishing. A non-selected theme's
            // subtree is dropped silently (it is not a "skip existing" case —
            // the file is simply out of scope for this run). Shared files
            // (components/, lang/) always pass.
            if (! $this->passesThemeFilter($relative)) {
                continue;
            }

            $target = rtrim($destination, '\\/') . DIRECTORY_SEPARATOR . $relative;

            if ($files->exists($target) && ! $this->option('force')) {
                $this->components->twoColumnDetail(
                    sprintf('File [%s] already exists', $this->relativeDestination($target)),
                    '<fg=yellow;options=bold>SKIPPED</>',
                );

                continue;
            }

            $this->createParentDirectory($files, dirname($target));
            $files->copy($file->getPathname(), $target);
            $written = true;
        }

        if ($written) {
            $this->status($source, $destination, 'directory');
        }

        return $written;
    }

    /**
     * Create the destination parent directory when missing.
     */
    protected function createParentDirectory(Filesystem $files, string $directory): void
    {
        if (! $files->isDirectory($directory)) {
            $files->ensureDirectoryExists($directory);
        }
    }

    /**
     * Human-friendly path relative to the application base.
     */
    protected function relativeDestination(string $path): string
    {
        $base = $this->laravel->basePath() . DIRECTORY_SEPARATOR;
        $normalized = str_replace('\\', '/', $path);
        $baseNormalized = str_replace('\\', '/', $base);

        return str_starts_with($normalized, $baseNormalized)
            ? substr($normalized, strlen($baseNormalized))
            : $normalized;
    }

    /**
     * Write a copy status line matching the framework publisher's format.
     */
    protected function status(string $from, string $to, string $type): void
    {
        $this->components->task(sprintf(
            'Copying %s [%s] to [%s]',
            $type,
            $this->relativeDestination($from),
            $this->relativeDestination($to),
        ));
    }
}
