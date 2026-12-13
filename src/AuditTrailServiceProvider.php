<?php

declare(strict_types=1);

namespace Hashox\AuditTrail;

use Hashox\AuditTrail\Console\AnonymizeAuditUserCommand;
use Hashox\AuditTrail\Console\ArchiveAuditLogsCommand;
use Hashox\AuditTrail\Console\PruneAuditLogsCommand;
use Hashox\AuditTrail\Console\PublishAuditTrailCommand;
use Hashox\AuditTrail\Console\VerifyAuditIntegrityCommand;
use Hashox\AuditTrail\Contracts\AlertDispatcher;
use Hashox\AuditTrail\Contracts\ApprovalWorkflowAdapter;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Http\Controllers\AuditAssetController;
use Hashox\AuditTrail\Http\Middleware\AuthorizeAuditAccess;
use Hashox\AuditTrail\Http\Middleware\ValidateGuestAccess;
use Hashox\AuditTrail\Listeners\ApprovalAuditListener;
use Hashox\AuditTrail\Listeners\AuditAlertListener;
use Hashox\AuditTrail\Listeners\AuthAuditListener;
use Hashox\AuditTrail\Listeners\CustomAuditListener;
use Hashox\AuditTrail\Managers\AuditManagerImpl;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Notifications\WebhookAlertDispatcher;
use Hashox\AuditTrail\Policies\AuditLogPolicy;
use Hashox\AuditTrail\Resolvers\GuardUserResolver;
use Hashox\AuditTrail\Services\AuditIntegrityService;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditableRegistry;
use Hashox\AuditTrail\Support\AuditGate;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Throwable;

/**
 * Package service provider; the class name is part of the public API.
 *
 * Auto-discovered via composer.json `extra.laravel.providers`: a clean
 * `composer require` needs no host-application edits.
 *
 * Merge the central config and register the three publish groups
 * (`audit-trail-config|-migrations|-views`) plus the bounded
 * `audit-trail:publish` wrapper command.
 *
 * Register config-declared models through Support\AuditableRegistry, next
 * to the trait path; both funnel into one deduplicated observer attachment.
 *
 * Bind the `UserResolver` seam here, honoring the
 * `audit-trail.user.resolver` override before the default guard traversal.
 *
 * Wire the access-control seams here — `AuditConfig` and
 * `AuditGate` singletons, the `audit-trail.guest` / `audit-trail.authorize`
 * route middleware aliases and the
 * {@see AuditLogPolicy} registration.
 *
 * Register the package dashboard routes (MVP
 * list/detail/diff) from `routes/web.php` inside one
 * config-driven group — prefix, optional domain, effective middleware and
 * name prefix all come from the keys, and the whole group is
 * skipped unless `enabled`, `dashboard.enabled` and `register_routes` are
 * on. A later change added only switch-bound routes to that file
 * (restore behind `restore.enabled`, export behind `export.enabled`); the
 * model-history/user-activity and API routes still do not exist, while
 * the presenter-side view surface registers its own namespace below — full
 * themed pages remain the published views.
 *
 * Custom audit actions — the `custom_events`
 * config map is registered here as event-class listeners pointing at
 * Listeners\CustomAuditListener (skipped while the package is disabled,
 * mirroring registerConfiguredModels()); the manual path itself needs no
 * provider wiring because it flows through the bound AuditManager seam.
 *
 * Retention and privacy erasure — the `audit-trail:prune` and
 * `audit-trail:anonymize` commands register unconditionally in console,
 * while the automatic prune schedule is registered only while
 * `retention.enabled` is on (see registerRetentionSchedule()).
 *
 * "Better theme publishing" — a fourth publish
 * group `audit-trail-assets` (GROUP_ASSETS) copies the compiled
 * `resources/dist/*` to `public/vendor/audit-trail/`, activating the
 * `ui.assets = published|auto` source the theme layouts already resolve. The
 * theme-selective `--theme` view filter lives in the publish command, not
 * here; this provider only registers the stable tag surface.
 *
 * Opt-in batch queue logging — while
 * `queue.batch.enabled` is on, the provider registers the lifecycle flush
 * hooks that bound the manager's in-process batch buffer in long-running
 * processes (queue-worker JobProcessed/JobFailed, console CommandFinished),
 * so buffered entries can never ride across jobs/commands or stall in an
 * idle worker (see registerBatchFlushHooks()).
 *
 * The optional integrity hash chain and archive storage, per the integrity
 * decision — the `audit-trail:archive` and
 * `audit-trail:verify` commands register unconditionally in console (each
 * fail-closed on its own `archive.enabled` / read-only gate, the same
 * precedent), and the AuditIntegrityService singleton is the one seam the
 * storage write hook, both commands and host code share.
 *
 * The optional approval-workflow connection — the
 * `ApprovalWorkflowAdapter` contract is bound here (an inert no-op unless
 * `approval.adapter` names a usable class, the tenant.resolver precedent) and
 * the `approval.events` callback classes are wired to
 * Listeners\ApprovalAuditListener, both only while `approval.enabled` is on
 * (see registerApprovalListeners). The state machine, ordering,
 * idempotency and tenant-safe metadata live in the internal
 * Actions\ApprovalAuditCoordinator, resolved per dispatch.
 *
 * Optional authentication audit — the four
 * native Laravel auth events (Login/Logout/Failed/PasswordReset) are wired to
 * Listeners\AuthAuditListener ONLY while `auth.enabled` is on (see
 * registerAuthAuditListeners()); with the shipped default (false) nothing
 * registers and the default boot stays byte-identical. The listener
 * translates each event to one type and defers to the internal
 * Actions\AuthAuditRecorder — the single vocabulary, secret-exclusion and
 * enumeration-safe-subject authority — which writes through the SAME
 * recordCustom seam as every other capture, so actor/context,
 * sanitization, tenant scope and queue mode are unchanged
 * The three change types with no native event (password/email/two-factor)
 * are documented extension events over the custom_events/logCustom seam
 *
 */
class AuditTrailServiceProvider extends ServiceProvider
{
    /**
     * Publish group names (tag aliases handled by the publish command).
     */
    public const GROUP_CONFIG = 'audit-trail-config';

    public const GROUP_MIGRATIONS = 'audit-trail-migrations';

    public const GROUP_VIEWS = 'audit-trail-views';

    /**
     * Compiled static assets (the theming decision, theming.md). Copies
     * `resources/dist/*` to `public/vendor/audit-trail/` so a host can serve
     * the stylesheet through its own pipeline (versioning/CDN/SRI) and point
     * `ui.assets = 'published'` at it. Registered by the asset-publishing feature;
     * the tag itself was named early but deferred out of v1.0.
     */
    public const GROUP_ASSETS = 'audit-trail-assets';

    /**
     * Bind the public contracts into the container.
     *
     * The interface is the documented resolution key: resolving
     * `AuditManager::class` — or type-hinting the interface — yields the
     * shared manager implementation.
     */
    public function register(): void
    {
        $this->app->singleton(AuditManager::class, AuditManagerImpl::class);

        // V1.0 registers exactly one storage driver — `database`
        // (audit-trail.storage.driver). The StorageManager registry seam for
        // other drivers lands post-v1.0 without changing this binding key.
        $this->app->singleton(AuditStorage::class, DatabaseStorage::class);

        // One shared registration seam, so the trait path and the
        // config path dedupe against the same per-event state.
        $this->app->singleton(AuditableRegistry::class);

        // The actor resolver seam. A configured
        // `user.resolver` class takes full precedence over guard traversal —
        // precedence is owned here, at the binding, so every consumer of the
        // contract sees the same resolver. An unusable configured class
        // degrades to the default resolver with no boot-time crash (fail-open
        // for capture *inputs*; the misconfiguration surfaces in the audit
        // context as plain default behavior).
        $this->app->singleton(UserResolver::class, function ($app): UserResolver {
            $resolver = $app['config']->get('audit-trail.user.resolver');

            if (is_string($resolver) && $resolver !== '' && class_exists($resolver)) {
                try {
                    $instance = $app->make($resolver);

                    if ($instance instanceof UserResolver) {
                        return $instance;
                    }
                } catch (Throwable) {
                    // fall through to the default resolver
                }
            }

            return $app->make(GuardUserResolver::class);
        });

        // (the API-and-tenant decision): the tenant resolver seam, bound the
        // same way as `user.resolver` so precedence lives at the binding and
        // every consumer (capture + scoped reads) sees one resolver. The config
        // is read at resolution time, so a host flip or `instance()` override in
        // tests takes effect without a re-register. An absent/unusable resolver
        // degrades to a null-resolver — `app(TenantResolver::class)` always
        // resolves, and a null tenant is the API-and-tenant decision "no scope" answer,
        // never a boot-time crash. While `tenant.enabled` is false TenantContext
        // never consults this binding.
        $this->app->singleton(TenantResolver::class, function ($app): TenantResolver {
            $resolver = $app['config']->get('audit-trail.tenant.resolver');

            if (is_string($resolver) && $resolver !== '' && class_exists($resolver)) {
                try {
                    $instance = $app->make($resolver);

                    if ($instance instanceof TenantResolver) {
                        return $instance;
                    }
                } catch (Throwable) {
                    // fall through to the null resolver
                }
            }

            return new class implements TenantResolver
            {
                public function resolve(): int|string|null
                {
                    return null;
                }
            };
        });

        // The alert delivery seam, bound as the custom
        // notification channel Laravel's channel manager resolves for
        // `AuditAlertNotification::via()`. One swap of this binding replaces
        // every webhook/Slack/Discord transport (the public-API decision), and it is a
        // singleton only for identity — the dispatcher is stateless.
        $this->app->singleton(AlertDispatcher::class, WebhookAlertDispatcher::class);

        // The integrity/archive seam, under the integrity decision.
        // Stateless (every rule re-reads config live, the alerts.* precedent);
        // the singleton is for identity — the storage write hook, both console
        // commands and host code must share ONE canonicalization/key authority.
        $this->app->singleton(AuditIntegrityService::class);

        // The optional approval-workflow sync seam,
        // bound so `app(ApprovalWorkflowAdapter::class)` always resolves — the
        // coordinator notifies it AFTER a transition is recorded. A configured
        // `approval.adapter` class implementing the contract takes precedence,
        // read at resolution time so a host re-bind or config flip needs no
        // re-register (the tenant.resolver/user.resolver precedent). An
        // absent/unusable/throwing adapter degrades to an inert no-op, so the
        // seam records audit metadata with no external sync rather than
        // crashing (fail-safe). The closure runs only once the coordinator's
        // enabled gates pass, so a disabled feature never instantiates it.
        $this->app->singleton(ApprovalWorkflowAdapter::class, function ($app): ApprovalWorkflowAdapter {
            $adapter = $app['config']->get('audit-trail.approval.adapter');

            if (is_string($adapter) && $adapter !== '' && class_exists($adapter)) {
                try {
                    $instance = $app->make($adapter);

                    if ($instance instanceof ApprovalWorkflowAdapter) {
                        return $instance;
                    }
                } catch (Throwable) {
                    // fall through to the inert no-op adapter
                }
            }

            return new class implements ApprovalWorkflowAdapter
            {
                public function onTransition(Audit $audit, string $state, string $reference): void
                {
                    // Inert default: a record-only install syncs nothing
                    // externally (is optional).
                }
            };
        });

        // Published config stays mergeable — package defaults are
        // merged under the published copy, so consumers only need the keys
        // they change (additive upstream keys survive `config:cache`).
        $this->mergeConfigFrom($this->configPath(), 'audit-trail');

        // Auto-loading migrations: with `migrations.load` true the
        // package loads BOTH migration sets so a fresh install creates the
        // schema with a plain `php artisan migrate` and no publish step
        // (see installation.md): the base `audit_logs` stub from
        // database/migrations plus the package-owned additive runtime
        // migrations (for example the `entry_uuid` idempotency column added by
        // the queue decision) from database/migrations-runtime. The base stub stays
        // publishable/consumer-owned: the migrator keys files by name and
        // the host's database/migrations path is appended last, so a
        // published (edited) copy still wins over the package copy.
        // Guarded inside each migration, so `migrate` is idempotent against
        // tables created by either copy. `migrations.load = false` transfers
        // full schema ownership to the consumer.
        if ((bool) $this->app['config']->get('audit-trail.migrations.load', true)) {
            $this->loadMigrationsFrom([
                $this->packagePath('database/migrations'),
                $this->packagePath('database/migrations-runtime'),
            ]);
        }

        // One audited config snapshot per request for the access-
        // control seams (middleware resolves it through the container).
        $this->app->singleton(AuditConfig::class, static fn (): AuditConfig => AuditConfig::fromRuntime());
        $this->app->singleton(AuditGate::class, static fn ($app): AuditGate => new AuditGate($app->make(AuditConfig::class)));
    }

    /**
     * Register publishable assets and commands, then the
     * config-declared audited models.
     *
     * Migration and view sources land with their own features (stub,
     * views); the groups are registered unconditionally so the tag
     * surface is stable, and the publish command degrades gracefully with a
     * "nothing to publish yet" notice while a source directory is absent.
     */
    public function boot(): void
    {
        // (theming.md): the package view + lang namespaces.
        // `loadViewsFrom` is what makes `<x-audit-trail::diff>` resolve to
        // resources/views/components/diff.blade.php (theming.md —
        // component names/props are the stable contract across themes), and
        // `loadTranslationsFrom` freezes the `audit-trail::messages.*`
        // namespace the presenter and every theme view translate through.
        // Both are registration-only: no route, middleware or publish group
        // changes, and a host-published copy under
        // resources/views/vendor/audit-trail/ wins automatically.
        $this->loadViewsFrom($this->packagePath('resources/views'), 'audit-trail');
        $this->loadTranslationsFrom($this->packagePath('lang'), 'audit-trail');

        // Stable route-middleware aliases
        // so the dashboard routes (and host routes) reference the access-
        // control seam without importing Internal classes, and the Audit
        // policy so `Gate::allows('view', $audit)`-style checks resolve.
        // Registering these activates no route of its own (AC guard).
        $router = $this->app['router'];
        $router->aliasMiddleware('audit-trail.guest', ValidateGuestAccess::class);
        $router->aliasMiddleware('audit-trail.authorize', AuthorizeAuditAccess::class);

        Gate::policy(Audit::class, AuditLogPolicy::class);

        // The dashboard route group. Registered before
        // the console branch so `route:list`/`route:cache` see the same
        // routes a web request would.
        $this->registerPackageRoutes($router);

        // (the API-and-tenant decision): the optional JSON API group.
        // Gated ONLY by `enabled` AND `api.enabled` — independent of
        // dashboard.enabled / register_routes — so while api.enabled is false
        // (the shipped default) no API route registers at all and the
        // default-boot route inventory stays byte-identical.
        $this->registerApiRoutes($router);

        if ($this->app->runningInConsole()) {
            $this->commands([
                PublishAuditTrailCommand::class,
                // Retention and
                // privacy-erasure commands. Registration is unconditional so
                // manual/scheduled runs stay available even while
                // `retention.enabled` is false — the switch owns the automatic
                // schedule only.
                PruneAuditLogsCommand::class,
                AnonymizeAuditUserCommand::class,
                // Per the integrity decision: archive copy + read-only integrity
                // verification. Registration is unconditional like prune's —
                // each command owns its own gate: archive refuses while
                // `archive.enabled` is false (fail-closed), verify is a
                // read-only diagnostic that runs even while `integrity.enabled`
                // is off (legacy/key-rotation installs are the point).
                ArchiveAuditLogsCommand::class,
                VerifyAuditIntegrityCommand::class,
            ]);

            $this->publishes(
                [$this->configPath() => config_path('audit-trail.php')],
                self::GROUP_CONFIG,
            );

            $this->publishes(
                [$this->packagePath('database/migrations') => database_path('migrations')],
                self::GROUP_MIGRATIONS,
            );

            $this->publishes(
                [$this->packagePath('resources/views') => $this->app->resourcePath('views/vendor/audit-trail')],
                self::GROUP_VIEWS,
            );

            // Lang ships with the views group — theming.md
            // states strings are "publishable with the views tag", and a
            // host overriding one label always does so alongside its views.
            $this->publishes(
                [$this->packagePath('lang') => $this->app->langPath('vendor/audit-trail')],
                self::GROUP_VIEWS,
            );

            // (the theming decision, theming.md): the compiled
            // static assets. Copies resources/dist/* into the host's public
            // tree so `ui.assets = 'published'` (or `auto` once the copy
            // exists) resolves the <link> to a host-served file instead of the
            // package `audit-trail.asset` route — the layouts already branch on
            // exactly this path (see the $assetUrl closure in each theme's
            // layouts/app.blade.php). Theme-agnostic on purpose: only the
            // shared audit-trail-base.css ships in v1.x, so there
            // is no per-theme asset to select.
            $this->publishes(
                [$this->packagePath('resources/dist') => $this->app->publicPath('vendor/audit-trail')],
                self::GROUP_ASSETS,
            );
        }

        // Deferred until the application has finished booting,
        // because Eloquent's event dispatcher is installed by
        // DatabaseServiceProvider::boot() and provider boot order must not be
        // a precondition for audit registration. Runs on every request, not
        // only in console: model mutations happen in web contexts too.
        $this->app->booted(fn () => $this->registerConfiguredModels());

        // Application events listed in `custom_events`
        // start listening for the package capture listener.
        $this->app->booted(fn () => $this->registerCustomEventListeners());

        // The alert listener for the write seam's
        // `audit-trail.recorded` event — registered only while alerting is
        // enabled. Deferred to booted with the other listeners.
        $this->app->booted(fn () => $this->registerAlertListeners());

        // The automatic prune schedule —
        // registered only while retention is enabled. Deferred to
        // booted() so the console kernel's Schedule singleton exists.
        $this->app->booted(fn () => $this->registerRetentionSchedule());

        // (batch option): the batch-buffer lifecycle
        // flush hooks — registered only while batch logging is enabled.
        $this->app->booted(fn () => $this->registerBatchFlushHooks());

        // The approval-workflow callback listener for
        // every event class in `approval.events` — registered only while the
        // seam is enabled. Deferred to booted with the other listeners.
        $this->app->booted(fn () => $this->registerApprovalListeners());

        // The authentication-audit listener for the
        // four native Laravel auth events — registered only while the module is
        // enabled. Deferred to booted with the other listeners.
        $this->app->booted(fn () => $this->registerAuthAuditListeners());
    }

    /**
     * Register the package dashboard routes.
     *
     * All-or-nothing gates: `enabled` (master switch),
     * `dashboard.enabled` and `register_routes` must all be
     * on — with `register_routes = false` the host owns routing entirely and
     * reuses the public controller/actions itself.
     *
     * The group carries every configured attribute so routes/web.php stays
     * declarative: prefix from `dashboard.path`, optional domain
     * from `dashboard.domain`, middleware = the configured
     * list (auth relaxation per AuditConfig::routeMiddleware()) with the
     * guest seam appended FIRST-in-order semantics — ValidateGuest
     * only acts on unauthenticated requests and AuthorizeAuditAccess is
     * applied per route with its action — and the name prefix from
     * `route_name_prefix`, independent of the URL prefix.
     *
     * Config is read once here at registration time from a fresh
     * `AuditConfig::fromRuntime()` snapshot — NOT the container singleton,
     * which must stay lazily resolved so the access-control seams
     * (middleware, AuditGate) capture config at first request, not at boot.
     * Route registration is boot-time only, so a changed value needs
     * `route:clear`/`route:cache` to take effect (known risk note).
     *
     * additionally registers `audit-trail.asset` (the theming decision):
     * one static package stylesheet streamed from `resources/dist`, in its
     * OWN group outside the dashboard stack — the file carries no user data,
     * so it must not inherit `auth`/`audit-trail.guest` (a guest dashboard
     * request has no `access_token` on a `<link>` URL and would 403 its own
     * CSS). Registration is gated by the same three switches.
     */
    protected function registerPackageRoutes(Router $router): void
    {
        $config = AuditConfig::fromRuntime();

        if (! $config->enabled || ! $config->dashboardEnabled || ! $config->registerRoutes) {
            return;
        }

        $namePrefix = trim((string) $this->app['config']->get('audit-trail.route_name_prefix', 'audit-trail'));
        $namePrefix = $namePrefix === '' ? 'audit-trail' : $namePrefix;
        $path = trim($config->path, '/');

        $attributes = [
            'as' => $namePrefix . '.',
            'prefix' => $path,
            'middleware' => [...$config->routeMiddleware(), 'audit-trail.guest'],
        ];

        if ($config->domain !== null && $config->domain !== '') {
            $attributes['domain'] = $config->domain;
        }

        $router->group($attributes, function (): void {
            require $this->packagePath('routes/web.php');
        });

        $assetAttributes = ['as' => $namePrefix . '.', 'prefix' => $path];

        if (isset($attributes['domain'])) {
            $assetAttributes['domain'] = $attributes['domain'];
        }

        $router->group($assetAttributes, static function (Router $router): void {
            $router->get('assets/{file}', [AuditAssetController::class, 'css'])
                ->where('file', '[A-Za-z0-9][A-Za-z0-9._-]{0,63}\.(css|png)')
                ->name('asset');
        });
    }

    /**
     * Register the optional JSON API routes (the API-and-tenant decision).
     *
     * Gated ONLY by the master `enabled` switch and `api.enabled`
     * Deliberately NOT by `dashboard.enabled` or `register_routes`,
     * which own the HTML surface (the API-and-tenant decision). While `api.enabled` is false
     * (the shipped default) this returns before any route is added, so the
     * default-boot route inventory stays byte-identical and the four frozen
     * route-inventory guard tests are untouched (the API-and-tenant decision). Registration
     * is boot-time only; flipping the switch needs `route:clear`/`route:cache`,
     * and every action re-checks `api.enabled` at request time so a stale cache
     * cannot keep a disabled API reachable.
     *
     * The group carries the configured attributes so routes/api.php stays
     * declarative: prefix from `api.prefix` (default `api/audit-trail`),
     * middleware from `api.middleware` (default `['auth', 'api']` — NO `web`
     * group, so no session and no CSRF; every operation is a safe GET) and the
     * name prefix `route_name_prefix` + `.api.` (names `audit-trail.api.*`,
     * The API-and-tenant decision). The dashboard guest seam is never applied here: an API
     * caller is always an authenticated principal of the host's auth stack.
     *
     * Config is read live from the container (the registerRetentionSchedule
     * precedent), NOT the AuditConfig singleton, so the API switch is evaluated
     * independently of the dashboard access-control snapshot.
     */
    protected function registerApiRoutes(Router $router): void
    {
        $config = $this->app['config'];

        if (! (bool) $config->get('audit-trail.enabled', true)
            || ! (bool) $config->get('audit-trail.api.enabled', false)) {
            return;
        }

        $namePrefix = trim((string) $config->get('audit-trail.route_name_prefix', 'audit-trail'));
        $namePrefix = $namePrefix === '' ? 'audit-trail' : $namePrefix;

        $prefix = trim((string) $config->get('audit-trail.api.prefix', 'api/audit-trail'), '/');
        $prefix = $prefix === '' ? 'api/audit-trail' : $prefix;

        // Drop empty entries so a malformed config value can never register a
        // blank middleware name (which the router would fail to resolve).
        $middleware = array_values(array_filter(
            array_map('strval', (array) $config->get('audit-trail.api.middleware', ['auth', 'api'])),
            static fn (string $m): bool => $m !== '',
        ));

        $router->group([
            'as' => $namePrefix . '.api.',
            'prefix' => $prefix,
            'middleware' => $middleware,
        ], function (): void {
            require $this->packagePath('routes/api.php');
        });
    }

    /**
     * Attach auditing to every model listed in `audit-trail.models`.
     *
     * Skipped entirely while the package is disabled (no listener
     * registration), and idempotent, so a model that also uses the Auditable
     * trait never gets a second listener or a second audit entry.
     */
    protected function registerConfiguredModels(): void
    {
        if (! AuditConfig::fromRuntime()->enabled) {
            return;
        }

        $this->app->make(AuditableRegistry::class)->registerConfigured();
    }

    /**
     * Attach the custom-audit listener to every event class listed in
     * `audit-trail.custom_events`.
     *
     * Shape: `[App\Events\SomeEvent::class => 'some.action', ...]` — event
     * class as key, recorded audit event name as value. Like the model
     * registration it is skipped entirely while the package is
     * disabled ("no listener registration"), and a mapping naming a missing
     * class or a non-string name throws InvalidArgumentException instead of
     * silently leaving the event unaudited (same fail-fast precedent).
     *
     * Listeners register as `CustomAuditListener@handle` strings, so Laravel
     * resolves the listener from the container per dispatch — swappable per
     * The public-API decision. Registration is boot-time only; a changed map needs a
     * fresh boot (or `config:clear`-style redeploy) to take effect.
     */
    protected function registerCustomEventListeners(): void
    {
        if (! AuditConfig::fromRuntime()->enabled) {
            return;
        }

        /** @var array<array-key, mixed> $map */
        $map = $this->app['config']->get('audit-trail.custom_events', []);

        if (! is_array($map) || $map === []) {
            return;
        }

        $events = $this->app->make(EventsDispatcher::class);

        foreach ($map as $eventClass => $auditName) {
            $eventClass = is_string($eventClass) ? $eventClass : '';

            if ($eventClass === '' || ! is_string($auditName) || trim($auditName) === '') {
                throw new InvalidArgumentException(
                    'Each audit-trail.custom_events entry must map an event class name to a non-empty audit event name.'
                );
            }

            if (! class_exists($eventClass)) {
                throw new InvalidArgumentException(
                    "Custom-audit event class [{$eventClass}] does not exist; check audit-trail.custom_events."
                );
            }

            $events->listen($eventClass, CustomAuditListener::class . '@handle');
        }
    }

    /**
     * Register the alert listener for the write seam's recorded event
     * (webhook notifications, email/Slack/Discord alerts).
     *
     * Gated on BOTH master switches: with the shipped defaults
     * (`alerts.enabled` = false) no listener is registered at all, so a
     * default install never evaluates a rule, never touches the notification
     * bus and adds no measurable cost to the write path. The gate is
     * deliberately boot-time only — like every other registration here —
     * while the listener re-checks `alerts.enabled` on every call, so a
     * runtime flip to false silences alerting immediately and a flip to true
     * needs no listener to exist (fail-closed, never fail-loud).
     *
     * Registered as the string listener `AuditAlertListener@handle`, the same
     * container-resolved shape {@see registerCustomEventListeners()} and the
     * observer use, so the class is resolved per dispatch and a host
     * may decorate it through the container.
     *
     * The channel manager also learns the {@see AlertDispatcher} name here:
     * `via()` returns the CONTRACT, and `ChannelManager::createDriver()` only
     * falls back to the container when `class_exists()` is true — which it is
     * not for an interface. An explicit custom creator is what keeps the
     * interface (not a concrete class) the resolution key, so swapping the
     * binding still replaces every HTTP transport (the public-API decision).
     */
    protected function registerAlertListeners(): void
    {
        if (! AuditConfig::fromRuntime()->enabled
            || ! (bool) $this->app['config']->get('audit-trail.alerts.enabled', false)) {
            return;
        }

        $this->app->make(EventsDispatcher::class)
            ->listen(AuditAlertListener::EVENT, AuditAlertListener::class . '@handle');

        // Resolved lazily through the container, so a host's re-bind of the
        // contract takes effect without re-registering the channel.
        Notification::extend(AlertDispatcher::class, static fn ($app): AlertDispatcher => $app->make(AlertDispatcher::class));
    }

    /**
     * Register the automatic retention prune schedule
     *
     *
     * Gated on `retention.enabled`: with the shipped default (false)
     * no scheduled event exists at all, and the manual `audit-trail:prune`
     * invocation stays the only pruning path. `retention.schedule` maps the
     * keyword (hourly|daily|weekly|monthly) onto the matching Schedule
     * frequency; `null`, `''` or an unknown keyword registers nothing —
     * manual-only operation, never a guessed cadence (fail-safe for an
     * irreversible job). The scheduled run passes `--force` because the
     * scheduler is non-interactive; the enabling config IS the confirmation.
     *
     * Boot-time only, like every other registration here: flipping
     * `retention.*` at runtime does not add or remove scheduled events.
     */
    protected function registerRetentionSchedule(): void
    {
        if (! (bool) $this->app['config']->get('audit-trail.enabled', true)
            || ! (bool) $this->app['config']->get('audit-trail.retention.enabled', false)) {
            return;
        }

        $keyword = $this->app['config']->get('audit-trail.retention.schedule', 'daily');

        if (! is_string($keyword) || ! in_array(strtolower(trim($keyword)), ['hourly', 'daily', 'weekly', 'monthly'], true)) {
            return;
        }

        if (! $this->app->bound(Schedule::class)) {
            return;
        }

        $event = $this->app->make(Schedule::class)
            ->command('audit-trail:prune --force')
            ->name('audit-trail:prune')
            ->withoutOverlapping();

        match (strtolower(trim($keyword))) {
            'hourly' => $event->hourly(),
            'weekly' => $event->weekly(),
            'monthly' => $event->monthly(),
            default => $event->daily(),
        };
    }

    /**
     * Register the batch-buffer lifecycle flush hooks (batch
     * option, "queue improvements").
     *
     * Gated on all three switches (`enabled`, `queue.enabled`,
     * `queue.batch.enabled`): with the shipped defaults nothing registers and
     * the default boot is untouched. The manager owns the size/age
     * triggers and the before-terminating backstop; these hooks cover the
     * long-running processes where "termination" is far away — a queue
     * worker between jobs and the console between commands — so a buffered
     * entry can never leak across unrelated jobs/commands or stall until an
     * idle worker shuts down.
     *
     * The flush is a no-op while the buffer is empty, and every hook swallows
     * its own errors: a lifecycle hook must never fail the host job or
     * command it rides on (the announceRecorded additivity precedent).
     * Boot-time registration only, like every other registration here —
     * flipping `queue.batch.*` at runtime needs a fresh boot (the manager
     * still flushes any buffered items through its own triggers regardless).
     */
    protected function registerBatchFlushHooks(): void
    {
        $config = $this->app['config'];

        if (! (bool) $config->get('audit-trail.enabled', true)
            || ! (bool) $config->get('audit-trail.queue.enabled', false)
            || ! (bool) $config->get('audit-trail.queue.batch.enabled', false)) {
            return;
        }

        $flush = function (): void {
            try {
                $manager = $this->app->make(AuditManager::class);

                if ($manager instanceof AuditManagerImpl) {
                    $manager->flushBatchBuffer();
                }
            } catch (Throwable) {
                // Best-effort: the termination/next-capture flushes remain,
                // and a lifecycle hook never breaks its host process.
            }
        };

        $events = $this->app->make(EventsDispatcher::class);
        $events->listen(JobProcessed::class, $flush);
        $events->listen(JobFailed::class, $flush);
        $events->listen(CommandFinished::class, $flush);
    }

    /**
     * Attach the approval-workflow listener to every event class listed in
     * `audit-trail.approval.events`.
     *
     * Gated on BOTH master switches: with the shipped defaults
     * (`approval.enabled` = false) nothing registers and the default boot is
     * untouched. The list is a plain LIST of event classes — the recorded audit
     * name is derived from the transition state + `approval.event_prefix`, not
     * from a per-event value (unlike `custom_events`), so a host configures
     * nothing per event beyond the class. A listed class that does not exist
     * throws InvalidArgumentException instead of silently leaving the callback
     * unaudited (the custom_events fail-fast precedent).
     *
     * Listeners register as `ApprovalAuditListener@handle` strings, so Laravel
     * resolves the listener (and its coordinator) from the container per
     * dispatch — swappable per the public-API decision. Boot-time registration only; a
     * changed list needs a fresh boot to take effect.
     */
    protected function registerApprovalListeners(): void
    {
        if (! AuditConfig::fromRuntime()->enabled
            || ! (bool) $this->app['config']->get('audit-trail.approval.enabled', false)) {
            return;
        }

        /** @var array<array-key, mixed> $eventClasses */
        $eventClasses = $this->app['config']->get('audit-trail.approval.events', []);

        if (! is_array($eventClasses) || $eventClasses === []) {
            return;
        }

        $events = $this->app->make(EventsDispatcher::class);

        foreach ($eventClasses as $eventClass) {
            $eventClass = is_string($eventClass) ? trim($eventClass) : '';

            if ($eventClass === '') {
                throw new InvalidArgumentException(
                    'Each audit-trail.approval.events entry must be a non-empty event class name.'
                );
            }

            if (! class_exists($eventClass)) {
                throw new InvalidArgumentException(
                    "Approval-workflow event class [{$eventClass}] does not exist; check audit-trail.approval.events."
                );
            }

            $events->listen($eventClass, ApprovalAuditListener::class . '@handle');
        }
    }

    /**
     * Attach the authentication-audit listener to the four native Laravel auth
     * events.
     *
     * Gated on BOTH master switches: with the shipped defaults
     * (`auth.enabled` = false) nothing registers and the default boot is
     * untouched — a default install pays no cost and records no auth event.
     * Unlike `approval.events`/`custom_events` (host-supplied class lists), the
     * event set here is FIXED to the framework's own Login/Logout/Failed/
     * PasswordReset classes ({@see AuthAuditListener::EVENT_MAP}), so there is
     * no class-exists validation and no host-named class can widen it. Per-type
     * opt-out (`auth.events`) and the three extension types with no native event
     * are owned by the recorder, not here.
     *
     * Listeners register as `AuthAuditListener@handle` strings, so Laravel
     * resolves the listener (and its recorder) from the container per dispatch —
     * swappable per the public-API decision. Boot-time registration only; a runtime flip is
     * re-checked inside the listener and the recorder (fail-closed).
     */
    protected function registerAuthAuditListeners(): void
    {
        if (! AuditConfig::fromRuntime()->enabled
            || ! (bool) $this->app['config']->get('audit-trail.auth.enabled', false)) {
            return;
        }

        $events = $this->app->make(EventsDispatcher::class);

        foreach (array_keys(AuthAuditListener::EVENT_MAP) as $eventClass) {
            $events->listen($eventClass, AuthAuditListener::class . '@handle');
        }
    }

    /**
     * Absolute path to the package's central config file.
     */
    public function configPath(): string
    {
        return $this->packagePath('config/audit-trail.php');
    }

    /**
     * Resolve an absolute package path from a relative one.
     *
     * `dirname(__DIR__)` is used instead of `$this->app->basePath()` because
     * the provider file lives at the package root one level above `src/`.
     */
    protected function packagePath(string $path = ''): string
    {
        return dirname(__DIR__) . ($path !== '' ? DIRECTORY_SEPARATOR . $path : '');
    }
}
