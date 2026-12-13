<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

/**
 * Immutable, typed snapshot of the `audit-trail.*` config surface.
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release; consumers rely on the config keys themselves,
 * which are public and listed in `config/audit-trail.php`.
 *
 * Exists so the package has one audited read path: package code asks
 * `AuditConfig::fromRuntime()` (or `fromArray()` in tests) instead of
 * sprinkling `config()` calls, and every accessor is documented with its
 * key, type and default.
 */
final class AuditConfig
{
    /**
     * Hard ceiling for `queue.batch.size`: bounds the
     * serialized batch-job payload on the capture side AND the accepted
     * batch on the worker side, so a raised config value can never grow an
     * in-flight job past the documented limit.
     */
    public const MAX_BATCH_SIZE = 500;

    /**
     * Map of every tracked key to its documented default. Used by the
     * config-drift guard test; keys added to config/audit-trail.php must be
     * registered here *and* asserted there.
     *
     * @var array<string, mixed>
     */
    public const SPEC_DEFAULTS = [
        'enabled' => true,
        'table_name' => 'audit_logs',
        'storage.driver' => 'database',
        'queue.enabled' => false,          // flat config alias: queue_logs
        'queue.queue' => null,             // flat config alias: queue_name
        'queue.connection' => null,
        'queue.tries' => 3,
        'queue.backoff' => [10, 60, 300],
        'queue.retry_after' => null,
        'queue.timeout' => null,
        'queue.max_payload_bytes' => 65536,
        // (v1.2, /): opt-in batch logging on the queued path.
        'queue.batch.enabled' => false,
        'queue.batch.size' => 50,
        'queue.batch.max_wait' => 10,
        'default_timezone' => null,
        'date_format' => 'default',
        'failure.mode' => 'report',
        'logging.channel' => null,
        'migrations.load' => true,
        'dashboard.enabled' => true,
        'dashboard.path' => 'audit-trail',
        'dashboard.domain' => null,
        'dashboard.middleware' => ['web', 'auth'],
        'dashboard.requires_login' => true,
        'dashboard.allow_guest' => false,
        'dashboard.guest_access_token' => null,
        'dashboard.guest_ip_allowlist' => [],
        'dashboard.read_only_for_guest' => true,
        'dashboard.items_per_page' => 25,
        'permissions.enabled' => true,
        'permissions.view' => 'audit-trail.view',
        'permissions.view_detail' => 'audit-trail.view-detail',
        'permissions.export' => 'audit-trail.export',
        'permissions.restore' => 'audit-trail.restore',
        'permissions.delete' => 'audit-trail.delete',
        'permissions.settings' => 'audit-trail.manage-settings',
        'permissions.annotate' => 'audit-trail.annotate',
        'user.enabled' => true,
        'user.guards' => ['web'],
        'user.model' => null,
        'user.resolver' => null,
        'user.display_fields' => ['name', 'email'],
        'user.store_user_agent' => true,
        'user.store_ip' => true,
        // additions (carries only the two store_* toggles
        // above; the rest are bounded decisions documented on the keys):
        'user.store_url' => true,
        'user.store_method' => true,
        'user.store_request_id' => true,
        'user.request_id_headers' => ['X-Request-Id', 'X-Trace-Id'],
        'user.store_console_command' => true,
        'user.store_queue_job' => true,
        'user.store_system_user' => false,
        'user.url_redact_query_keys' => [],
        'user.actor_labels.guest' => 'Guest',
        'user.actor_labels.http' => 'Guest',
        'user.actor_labels.console' => 'Console',
        'user.actor_labels.queue' => 'Queue worker',
        'user.actor_labels.system' => 'System',
        'models' => [],
        'events' => ['created', 'updated', 'deleted'],
        // Event-class => recorded audit name map read
        // by the provider at boot; carried here for the drift guard only —
        // no AuditConfig property consumes it (registration reads config).
        'custom_events' => [],
        'include_fields' => [],
        // full default list; non-removable floor merged by
        // SensitiveFieldPolicy — config may only extend it.
        'exclude_fields' => [
            'password',
            'password_hash',
            'remember_token',
            'api_token',
            'access_token',
            'refresh_token',
            'secret',
            'secret_key',
            'credit_card_number',
        ],
        // full default list; display floor, subset of the
        // exclude floor above.
        'hidden_fields' => [
            'password',
            'password_hash',
            'remember_token',
            'api_token',
            'access_token',
            'refresh_token',
            'secret_key',
            'credit_card_number',
        ],
        'masked_fields' => [],
        'store_full_snapshot' => false,
        'track_soft_deletes' => true,
        'track_force_delete' => true,
        'ui.theme' => 'auto',
        'ui.layout' => null,
        'ui.dark_mode' => 'auto',
        'ui.publish_views' => false,
        'ui.custom_view_namespace' => null,
        'ui.assets' => 'auto',
        'retention.enabled' => false,
        'retention.days' => 90,
        'retention.keep_forever_models' => [],
        'retention.schedule' => 'daily',
        // (v1.1): restore/version rollback. Carried here for the
        // ConfigPublishingTest drift guard only — no AuditConfig property
        // consumes it; the route gate reads it at boot and the action re-reads
        // it at request time via config() (custom_events precedent).
        'restore.enabled' => false,
        'restore.confirm_phrase' => 'RESTORE',
        'export.enabled' => true,
        'export.formats' => ['csv', 'json'],
        'export.max_rows' => 5000,
        'export.permission_required' => true,
        // (v1.2, the API-and-tenant decision): multi-tenancy. Carried here
        // for the ConfigPublishingTest drift guard only — no AuditConfig
        // property consumes it; TenantContext re-reads the keys live via
        // config() (the restore.*/custom_events runtime-read precedent).
        'tenant.enabled' => false,
        'tenant.resolver' => null,
        'tenant.column' => 'tenant_id',
        'tenant.include_null' => false,
        'api.enabled' => false,
        'api.prefix' => 'api/audit-trail',
        'api.middleware' => ['auth', 'api'],
        'api.pagination_limit' => 50,
        // (v1.2): queued webhooks and configurable
        // alerts. Carried here for the ConfigPublishingTest drift guard only —
        // no AuditConfig property consumes it; the alert listener, dispatcher
        // and provider registration re-read the keys live via config() (the
        // tenant.*/restore.*/custom_events runtime-read precedent), so a host
        // flip never needs a re-register of the typed snapshot.
        'alerts.enabled' => false,
        'alerts.connection' => null,
        'alerts.queue' => 'audit-alerts',
        'alerts.tries' => 3,
        'alerts.backoff' => [10, 60, 300],
        'alerts.timeout' => null,
        'alerts.http_timeout' => 10,
        'alerts.rules' => [],
        'alerts.channels' => [],
        // (v2.0, /, the integrity decision): optional
        // integrity hash chain and separate-table archive. Carried here for
        // the ConfigPublishingTest drift guard only — no AuditConfig property
        // consumes them; Services\AuditIntegrityService, the storage hook and
        // the archive/verify commands re-read the keys live via config() (the
        // alerts.*/tenant.*/restore.* runtime-read precedent).
        'integrity.enabled' => false,
        'integrity.chain' => true,
        'integrity.key' => null,
        'archive.enabled' => false,
        // (v2.0): optional analytics widgets
        // and explainable anomaly signals. Carried here for the
        // ConfigPublishingTest drift guard only — no AuditConfig property
        // consumes them; Actions\BuildAuditAnalytics and the analytics route
        // gate re-read the keys live via config() (the integrity.*/archive.*/
        // alerts.* runtime-read precedent), so a host flip never needs a
        // re-register of the typed snapshot.
        'analytics.enabled' => false,
        'analytics.default_window_days' => 30,
        'analytics.max_window_days' => 92,
        'analytics.top_n' => 10,
        'analytics.sample_limit' => 5,
        'analytics.failed_event_patterns' => ['failed', '*.failed', '*_failed'],
        'analytics.anomalies.unusual_ip.enabled' => false,
        'analytics.anomalies.unusual_ip.lookback_days' => 30,
        'analytics.anomalies.unusual_time.enabled' => false,
        'analytics.anomalies.unusual_time.from' => '22:00',
        'analytics.anomalies.unusual_time.to' => '06:00',
        'analytics.anomalies.unusual_volume.enabled' => false,
        'analytics.anomalies.unusual_volume.threshold' => 100,
        'analytics.anomalies.unusual_behavior.enabled' => false,
        'analytics.anomalies.unusual_behavior.lookback_days' => 30,
        // (v2.0): optional approval-workflow connection.
        // Carried here for the ConfigPublishingTest drift guard only — no
        // AuditConfig property consumes them; Actions\ApprovalAuditCoordinator,
        // Listeners\ApprovalAuditListener and the provider registration
        // re-read the keys live via config() (the analytics.*/integrity.*/
        // alerts.* runtime-read precedent), so a host flip never needs a
        // re-register of the typed snapshot.
        'approval.enabled' => false,
        'approval.adapter' => null,
        'approval.event_prefix' => 'approval',
        'approval.events' => [],
        // (v2.0): optional authentication audit.
        // Carried here for the ConfigPublishingTest drift guard only — no
        // AuditConfig property consumes them; Actions\AuthAuditRecorder,
        // Listeners\AuthAuditListener and the provider registration re-read the
        // keys live via config() (the approval.*/analytics.*/alerts.*
        // runtime-read precedent), so a host flip never needs a re-register of
        // the typed snapshot.
        'auth.enabled' => false,
        'auth.event_prefix' => 'auth',
        'auth.events' => [
            'login',
            'login-failed',
            'logout',
            'password-reset',
            'password-changed',
            'email-changed',
            'two-factor-changed',
        ],
        // (v2.0): optional audit comments and tags.
        // Carried here for the ConfigPublishingTest drift guard only — no
        // AuditConfig property consumes them; the annotation routes and
        // Http\Controllers\Api\AuditAnnotationController re-read the keys live
        // via config() (the auth.*/approval.*/analytics.* runtime-read
        // precedent), so a host flip never needs a re-register of the snapshot.
        'annotations.enabled' => false,
        'annotations.comments.max_length' => 2000,
        'annotations.tags.allowed' => ['billing', 'security', 'content', 'pricing', 'user-data'],
        'annotations.tags.max_per_audit' => 10,
        'route_prefix' => 'audit-trail',
        'route_domain' => null,
        'route_middleware' => ['web', 'auth'],
        'route_name_prefix' => 'audit-trail',
        'register_routes' => true,
    ];

    public function __construct(
        public readonly bool $enabled,
        public readonly string $tableName,
        public readonly string $storageDriver,
        public readonly bool $queueEnabled,
        public readonly ?string $queueName,
        // queued-write knobs (the queue decision) — consumed by the manager
        // dispatch path and Jobs\StoreAuditLog; defaults live in SPEC_DEFAULTS.
        public readonly ?string $queueConnection,
        public readonly int $queueTries,
        /** @var list<int> */
        public readonly array $queueBackoff,
        public readonly ?int $queueRetryAfter,
        public readonly ?int $queueTimeout,
        public readonly int $queueMaxPayloadBytes,
        // batch knobs ("batch logging") — consumed by the
        // manager's buffer/flush path and Jobs\StoreAuditLogBatch.
        public readonly bool $queueBatchEnabled,
        public readonly int $queueBatchSize,
        public readonly int $queueBatchMaxWait,
        public readonly ?string $timezone,
        public readonly string $dateFormat,
        public readonly string $failureMode,
        public readonly bool $dashboardEnabled,
        public readonly string $path,
        public readonly ?string $domain,
        /** @var list<string> */
        public readonly array $middleware,
        public readonly bool $requiresLogin,
        public readonly bool $allowGuest,
        public readonly ?string $guestToken,
        /** @var list<string> */
        public readonly array $guestIpAllowlist,
        public readonly bool $readOnlyForGuest,
        public readonly int $itemsPerPage,
        public readonly bool $permissionsEnabled,
        /** @var array<string, string> */
        public readonly array $permissions,
        public readonly bool $userEnabled,
        /** @var list<string> */
        public readonly array $userGuards,
        public readonly ?string $userModel,
        /** @var list<string> */
        public readonly array $userDisplayFields,
        public readonly bool $storeUserAgent,
        public readonly bool $storeIp,
        // Context toggles, grouped with the request-context flags (bounded decisions).
        public readonly bool $storeUrl,
        public readonly bool $storeMethod,
        public readonly bool $storeRequestId,
        /** @var list<string> */
        public readonly array $requestIdHeaders,
        public readonly bool $storeConsoleCommand,
        public readonly bool $storeQueueJob,
        public readonly bool $storeSystemUser,
        /** @var list<string> */
        public readonly array $urlRedactQueryKeys,
        /** @var array<string, string|null> source/guest => explicit actor label */
        public readonly array $actorLabels,
        /** @var array<string, mixed> */
        public readonly array $models,
        /** @var list<string> */
        public readonly array $events,
        /** @var list<string> */
        public readonly array $excludeFields,
        // store_full_snapshot — consumed by the capture path;
        // false means "changed fields only", true stores complete raw sets.
        public readonly bool $storeFullSnapshot,
        public readonly string $uiTheme,
        public readonly string $uiDarkMode,
        public readonly bool $registerRoutes,
    ) {}

    /**
     * Snapshot from the live container config (`audit-trail.*`).
     */
    public static function fromRuntime(): self
    {
        return self::fromArray(config('audit-trail', []));
    }

    /**
     * Build from a raw config array (missing keys fall back to documented
     * defaults, mirroring mergeConfigFrom() semantics for partial published
     * files merged under older package defaults).
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $get = static fn (string $key): mixed => data_get($config, $key, self::SPEC_DEFAULTS[$key] ?? null);

        // Non-scalar (e.g. nested-array) labels normalize to "no label".
        $rawActorLabels = (array) $get('user.actor_labels');
        $actorLabels = [];

        foreach ($rawActorLabels as $labelKey => $labelValue) {
            $actorLabels[(string) $labelKey] = is_scalar($labelValue) && (string) $labelValue !== ''
                ? (string) $labelValue
                : null;
        }

        return new self(
            enabled: (bool) $get('enabled'),
            tableName: (string) $get('table_name'),
            storageDriver: (string) $get('storage.driver'),
            queueEnabled: (bool) $get('queue.enabled'),
            queueName: $get('queue.queue') !== null ? (string) $get('queue.queue') : null,
            queueConnection: $get('queue.connection') !== null ? (string) $get('queue.connection') : null,
            queueTries: max(1, (int) $get('queue.tries')),
            queueBackoff: self::normalizeBackoff($get('queue.backoff')),
            queueRetryAfter: $get('queue.retry_after') !== null ? (int) $get('queue.retry_after') : null,
            queueTimeout: $get('queue.timeout') !== null ? (int) $get('queue.timeout') : null,
            queueMaxPayloadBytes: max(1024, (int) $get('queue.max_payload_bytes')),
            queueBatchEnabled: (bool) $get('queue.batch.enabled'),
            // Bounded against a known risk ("large serialized job payloads"): the
            // hard caps are shared with Actions\BuildAuditLogBatch so capture
            // and worker enforce the same ceiling.
            queueBatchSize: min(self::MAX_BATCH_SIZE, max(1, (int) $get('queue.batch.size'))),
            queueBatchMaxWait: min(3600, max(0, (int) $get('queue.batch.max_wait'))),
            timezone: $get('default_timezone') !== null ? (string) $get('default_timezone') : null,
            dateFormat: (string) $get('date_format'),
            failureMode: (string) $get('failure.mode'),
            dashboardEnabled: (bool) $get('dashboard.enabled'),
            path: (string) $get('dashboard.path'),
            domain: $get('dashboard.domain') !== null ? (string) $get('dashboard.domain') : null,
            middleware: array_values(array_map('strval', (array) $get('dashboard.middleware'))),
            requiresLogin: (bool) $get('dashboard.requires_login'),
            allowGuest: (bool) $get('dashboard.allow_guest'),
            // The configured guest token. Read-only here; consumers
            // must treat it as a secret — never log, echo, or compare it
            // except via hash_equals (ValidateGuestAccess).
            guestToken: ($t = $get('dashboard.guest_access_token')) !== null && (string) $t !== '' ? (string) $t : null,
            guestIpAllowlist: array_values(array_map('strval', (array) $get('dashboard.guest_ip_allowlist'))),
            readOnlyForGuest: (bool) $get('dashboard.read_only_for_guest'),
            itemsPerPage: (int) $get('dashboard.items_per_page'),
            permissionsEnabled: (bool) $get('permissions.enabled'),
            permissions: [
                'view' => (string) $get('permissions.view'),
                'view_detail' => (string) $get('permissions.view_detail'),
                'export' => (string) $get('permissions.export'),
                'restore' => (string) $get('permissions.restore'),
                'delete' => (string) $get('permissions.delete'),
                'settings' => (string) $get('permissions.settings'),
                'annotate' => (string) $get('permissions.annotate'),
            ],
            userEnabled: (bool) $get('user.enabled'),
            userGuards: array_values(array_map('strval', (array) $get('user.guards'))),
            userModel: $get('user.model') !== null ? (string) $get('user.model') : null,
            userDisplayFields: array_values(array_filter(
                array_map('strval', (array) $get('user.display_fields')),
                static fn (string $f): bool => $f !== '',
            )),
            storeUserAgent: (bool) $get('user.store_user_agent'),
            storeIp: (bool) $get('user.store_ip'),
            storeUrl: (bool) $get('user.store_url'),
            storeMethod: (bool) $get('user.store_method'),
            storeRequestId: (bool) $get('user.store_request_id'),
            requestIdHeaders: array_values(array_filter(
                array_map('strval', (array) $get('user.request_id_headers')),
                static fn (string $h): bool => $h !== '',
            )),
            storeConsoleCommand: (bool) $get('user.store_console_command'),
            storeQueueJob: (bool) $get('user.store_queue_job'),
            storeSystemUser: (bool) $get('user.store_system_user'),
            urlRedactQueryKeys: array_values(array_filter(
                array_map('strval', (array) $get('user.url_redact_query_keys')),
                static fn (string $k): bool => $k !== '',
            )),
            actorLabels: $actorLabels,
            models: (array) $get('models'),
            events: array_values(array_map('strval', (array) $get('events'))),
            excludeFields: array_values(array_map('strval', (array) $get('exclude_fields'))),
            storeFullSnapshot: (bool) $get('store_full_snapshot'),
            uiTheme: (string) $get('ui.theme'),
            uiDarkMode: (string) $get('ui.dark_mode'),
            registerRoutes: (bool) $get('register_routes'),
        );
    }

    /**
     * `queue.backoff` accepts one int or a per-attempt list (the queue decision);
     * junk entries are dropped and an empty result falls back to the shipped
     * default so a misconfiguration never produces a zero-delay retry storm.
     *
     * @return list<int>
     */
    private static function normalizeBackoff(mixed $backoff): array
    {
        $values = array_values(array_filter(
            array_map(
                static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0,
                is_array($backoff) ? $backoff : [$backoff],
            ),
            static fn (int $seconds): bool => $seconds > 0,
        ));

        return $values !== [] ? $values : (array) self::SPEC_DEFAULTS['queue.backoff'];
    }

    /**
     * Capture-time context keys whose toggles are **off** (+
     * additions). The capture paths must strip these keys from any resolved
     * or caller-supplied context before writing (one authoritative gate, so
     * `log()` context cannot smuggle data a consumer disabled).
     *
     * @return list<string> keys of the context array
     */
    public function disabledContextKeys(): array
    {
        $disabled = [];

        if (! $this->storeIp) {
            $disabled[] = 'ip';
        }

        if (! $this->storeUserAgent) {
            $disabled[] = 'user_agent';
        }

        if (! $this->storeUrl) {
            $disabled[] = 'url';
        }

        if (! $this->storeMethod) {
            $disabled[] = 'method';
        }

        if (! $this->storeRequestId) {
            $disabled[] = 'request_id';
        }

        if (! $this->userEnabled) {
            // No identity at all — actor columns and guard attribution.
            $disabled[] = 'user';
            $disabled[] = 'guard';
        }

        return $disabled;
    }

    /**
     * Effective auth gate for dashboard routes: login is
     * required unless explicitly relaxed *and* guest access is allowed.
     * The relaxation check is intentionally conservative — both flags must
     * agree before `auth` may be dropped.
     */
    public function requiresAuthentication(): bool
    {
        return $this->enabled && $this->dashboardEnabled && ($this->requiresLogin || ! $this->allowGuest);
    }

    /**
     * Dashboard middleware with the auth gate applied (consumption of
     * custom middleware values; used by the routes).
     *
     * @return list<string>
     */
    public function routeMiddleware(): array
    {
        if (! $this->requiresAuthentication()) {
            return array_values(array_filter(
                $this->middleware,
                static fn (string $m): bool => $m !== 'auth',
            ));
        }

        return $this->middleware;
    }
}
