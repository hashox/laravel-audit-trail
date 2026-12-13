<?php

declare(strict_types=1);

use Hashox\AuditTrail\Support\SensitiveFieldPolicy;

/**
 * Central audit-trail configuration.
 *
 * Every setting carries its documented type and default. Values here are
 * the shipped package defaults merged at runtime via mergeConfigFrom(), so a
 * published copy stays mergeable and only needs the keys a developer changes.
 *
 * Key reconciliation (bounded decisions, do not "fix" without the ADRs):
 * - flat `queue_logs`/`queue_name` are nested as `queue.enabled`/
 * `queue.queue` per the queue decision (nested `queue.*` wins; semantics and the
 * false/null defaults are unchanged).
 * - `dashboard.*` is canonical for routing (pre-names
 * `route_prefix`/`route_domain`/`route_middleware` — the public-API decision's item 3
 * behavior) and the top-level `route_*` keys below are read-only aliases of
 * the same values (the queue decision's nested-wins precedent).
 * - `register_routes` gates package route registration (routes);
 * `api.enabled` (v1.2) became live — it alone gates the
 * optional JSON API route group, independently of `register_routes` and
 * `dashboard.enabled` (the API-and-tenant decision). `retention.*`
 * became live (prune command + gated schedule), and
 * the v1.1 restore seam (`restore.*`). `export.*`
 * landed in v1.1 and the restore permission gate is
 * enforced there. `alerts.*` (v1.2) became live,
 * and `integrity.*`/`archive.*` (v2.0)
 * (the integrity decision).
 *
 * Never put credentials, tokens or other secrets in this file; use env()
 * placeholders only (a deliberate safeguard). `dashboard.guest_access_token` must come from
 * the host application's environment, never a committed literal.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | General
    |--------------------------------------------------------------------------
    */

    // Type: boolean | Default: true | Enable/disable the entire package.
    'enabled' => true,

    // Type: string | Default: 'audit_logs' | Audit log database table.
    'table_name' => 'audit_logs',

    // Type: string | Default: 'database' | Storage driver seam;
    // only 'database' ships in v1.0 (the public-API decision).
    'storage' => [
        'driver' => 'database',
    ],

    // Queue writing — `queue_logs`/`queue_name` mapped onto the nested
    // shape by the queue decision. The keys below are consumed by the queued-write
    // path (Jobs\StoreAuditLog) and the opt-in batch mode
    // "batch logging", "queue improvements", Jobs\
    // StoreAuditLogBatch) — see docs/operations/queue-logging.md.
    'queue' => [
        // Type: boolean | Default: false (queue_logs) | Write logs using queue.
        'enabled' => false,
        // Type: string|null | Default: null (queue_name) | Custom queue name.
        'queue' => null,
        // Type: string|null | Default: null | Audit-job queue connection; null = app default.
        // Must NOT be a `sync`-driver connection (those degrade to inline writes,
        // the queue decision's rule 3).
        'connection' => null,
        // Type: integer | Default: 3 | Job retries (the queue decision).
        'tries' => 3,
        // Type: integer|array | Default: [10, 60, 300] | Backoff seconds (the queue decision).
        'backoff' => [10, 60, 300],
        // Type: integer|null | Default: null | Job retry_after (the queue decision).
        'retry_after' => null,
        // Type: integer|null | Default: null | Job timeout (the queue decision).
        'timeout' => null,
        // Type: integer | Default: 65536 | Max queued payload bytes (the queue decision's rule 2).
        'max_payload_bytes' => 65536,

        // Batch logging (third option, "queue
        // improvements"). OPT-IN and meaningful only together with
        // `enabled = true` — with queueing off, batch.enabled is ignored
        // (one notice) and the synchronous path stays untouched.
        // While on, captured snapshots are buffered in-process and flushed
        // as ONE Jobs\StoreAuditLogBatch per group when the buffer reaches
        // `size`, when the oldest buffered item passes `max_wait` seconds,
        // and at the latest when the process terminates / the queue worker
        // finishes a job / a console command finishes. Every item keeps its
        // own capture-time event timestamp, actor, request context and
        // entry_uuid idempotency key; the retry/report discipline set by
        // the queue decision applies to every item.
        'batch' => [
            // Type: boolean | Default: false | Opt-in batch dispatch.
            'enabled' => false,
            // Type: integer | Default: 50 | Items per batch job; clamped to
            // 1..500 (hard cap 500 bounds the serialized job payload —
            // known risk "large serialized job payloads"). The same cap
            // guards the worker side: an oversized delivered batch fails
            // whole, before any write.
            'size' => 50,
            // Type: integer | Default: 10 | Max seconds an item may wait in
            // the buffer before the next capture or lifecycle hook flushes
            // it; clamped to 0..3600 (0 = flush on every capture).
            'max_wait' => 10,
        ],
    ],

    // Type: string|null | Default: null (= app timezone) | Timezone for display.
    'default_timezone' => null,

    // Type: string | Default: 'default' | Date/time format keyword; 'default'
    // resolves to the package's built-in display format.
    'date_format' => 'default',

    // Type: string | Default: 'report' | 'report'|'strict' failure mode
    // (the queue decision); strict is ignored while queueing is enabled.
    'failure' => [
        'mode' => 'report',
    ],

    // Type: string|null | Default: null | Logging channel for audit failure
    // reports (the queue decision); null = application default channel.
    'logging' => [
        'channel' => null,
    ],

    // Type: boolean | Default: true | Load package-owned runtime migrations
    // (the public-API decision; wires the runtime-migration directory to the
    // migrator); false = consumer takes full migration ownership.
    'migrations' => [
        'load' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard / routes
    |--------------------------------------------------------------------------
    |
    | `dashboard.*` is canonical; the top-level route_* keys further down are
    | aliases of the same values.
    */

    'dashboard' => [
        // Type: boolean | Default: true | Enable the dashboard.
        'enabled' => true,
        // Type: string | Default: 'audit-trail' | Dashboard URL prefix.
        'path' => 'audit-trail',
        // Type: string|null | Default: null | Optional route domain.
        'domain' => null,
        // Type: array | Default: ['web', 'auth'] | Route middleware.
        'middleware' => ['web', 'auth'],
        // Type: boolean | Default: true | Require login.
        'requires_login' => true,
        // Type: boolean | Default: false | Allow guest access;
        // only relaxes login together with requires_login=false —
        // enforced by Http\Middleware\ValidateGuestAccess.
        'allow_guest' => false,
        // Type: string|null | Default: null | OPTIONAL token gating guest access
        // matched against query `access_token`,
        // X-Audit-Token or Bearer header, constant-time, never echoed.
        // PLACEHOLDER ONLY — resolve from the host environment,
        // e.g. env('AUDIT_TRAIL_GUEST_TOKEN'), never a committed literal.
        'guest_access_token' => null,
        // Type: array | Default: [] | Optional IP allowlist for guest access
        // exact IPs or CIDR ranges, empty = no IPs
        // allowed until configured.
        'guest_ip_allowlist' => [],
        // Type: boolean | Default: true | Guests can only view;
        // non-safe methods are denied to guests while this is on.
        'read_only_for_guest' => true,
        // Type: integer | Default: 25 | Pagination size.
        'items_per_page' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Permissions
    |--------------------------------------------------------------------------
    */

    'permissions' => [
        // Type: boolean | Default: true | Use permission checks.
        'enabled' => true,
        // Type: string | Default: 'audit-trail.view' | Permission to view list.
        'view' => 'audit-trail.view',
        // Type: string | Default: 'audit-trail.view-detail' | Permission to view detail.
        'view_detail' => 'audit-trail.view-detail',
        // Type: string | Default: 'audit-trail.export' | Permission to export (v1.1 feature gate).
        'export' => 'audit-trail.export',
        // Type: string | Default: 'audit-trail.restore' | Permission to restore (v1.1 feature gate).
        'restore' => 'audit-trail.restore',
        // Type: string | Default: 'audit-trail.delete' | Permission to delete logs.
        'delete' => 'audit-trail.delete',
        // Type: string | Default: 'audit-trail.manage-settings' | Permission to manage settings.
        'settings' => 'audit-trail.manage-settings',
        // Type: string | Default: 'audit-trail.annotate' | Permission to write
        // audit annotations — create a comment or attach/detach a tag
        // (v2.0). Reads reuse `view_detail`; only the
        // write operations are gated by this ability.
        'annotate' => 'audit-trail.annotate',
    ],

    /*
    |--------------------------------------------------------------------------
    | User tracking
    |--------------------------------------------------------------------------
    */

    'user' => [
        // Type: boolean | Default: true | Track the acting user.
        'enabled' => true,
        // Type: array | Default: ['web'] | Guards to check
        // singular `user.guard` is drift — nested name wins).
        'guards' => ['web'],
        // Type: string|null | Default: null (= app User model) | Custom user model.
        'model' => null,
        // Type: string|null | Default: null | Custom user resolver class (the public-API decision).
        'resolver' => null,
        // Type: array | Default: ['name', 'email'] | Fields shown in the dashboard.
        'display_fields' => ['name', 'email'],
        // Type: boolean | Default: true | Store browser/device (user_agent column).
        'store_user_agent' => true,
        // Type: boolean | Default: true | Store IP address (ip_address column).
        'store_ip' => true,

        // --- Context toggles beyond pre-named set (bounded decisions,
        // ---; carries only enabled/guards/model/resolver/
        // --- display_fields/store_user_agent/store_ip). Semantics mirror the
        // --- two store_* keys above: false means the value is never captured,
        // --- even when a caller passes it in a log() context.

        // Type: boolean | Default: true | Store request URL (secrets in
        // the query string are always redacted, see url_redact_query_keys).
        'store_url' => true,
        // Type: boolean | Default: true | Store HTTP method.
        'store_method' => true,
        // Type: boolean | Default: true | Store request/trace id when the host
        // application provides one — never generated.
        'store_request_id' => true,
        // Type: array | Default: X-Request-Id, X-Trace-Id | Header names read
        // for the request id, in precedence order (plus a `request.id`
        // attribute set by host middleware).
        'request_id_headers' => ['X-Request-Id', 'X-Trace-Id'],
        // Type: boolean | Default: true | Store command name for console
        // events when it can be derived from the process argv.
        'store_console_command' => true,
        // Type: boolean | Default: true | Store job class for queue events
        // from the worker's own scope.
        'store_queue_job' => true,
        // Type: boolean | Default: false | Store the OS user running a
        // console/queue/system process ("system user, optional");
        // off by default — server-account names are infrastructure detail.
        'store_system_user' => false,
        // Type: array | Default: [] | Extra query-parameter names whose VALUES
        // are replaced by '***' in stored URLs. Extends a NON-REMOVABLE floor
        // (+ token/code/state/signature/password/*_token/*_secret,
        // RequestSource::URL_REDACT_FLOOR); config may add names, never strip
        // the floor. Same exact + whole-name glob matching as exclude_fields.
        'url_redact_query_keys' => [],
        // Type: array | Default: as below | Explicit actor labels for
        // events with no authenticated user, keyed by source ('guest' also
        // accepted for web requests). Stored in metadata.actor_label only —
        // an empty/null label disables labeling for that source and never
        // invents a user record.
        'actor_labels' => [
            'guest' => 'Guest',
            'http' => 'Guest',
            'console' => 'Console',
            'queue' => 'Queue worker',
            'system' => 'System',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Model auditing
    |--------------------------------------------------------------------------
    */

    // Type: array | Default: [] | Models to audit without the trait;
    // shape: [Product::class => ['events' => [...], 'except' => [...]]].
    'models' => [],

    // Type: array | Default: ['created', 'updated', 'deleted'] | Events to audit.
    'events' => ['created', 'updated', 'deleted'],

    // Type: array | Default: [] | When non-empty, only these fields are
    // audited. Precedence: exclude always wins over
    // include, and entries here can never re-admit a floored field —
    // the exclusion floor is non-removable.
    'include_fields' => [],

    // Type: array | Default: the shipped sensitive-field set | Globally excluded
    // fields; values of these names are never stored, at any nesting depth.
    // Shipped defaults are the whole sensitive set and form a non-removable
    // floor — configuration may extend it, never shrink it (the policy
    // merges this list over its DEFAULT_EXCLUDED floor). Entries without a
    // wildcard match names exactly (case-insensitive); `*`/`?` patterns
    // match the whole name (`*token` catches api_token, token_prefix).
    'exclude_fields' => SensitiveFieldPolicy::DEFAULT_EXCLUDED,

    // Type: array | Default: | Hidden in the dashboard;
    // absent from list/detail/diff/raw JSON presentation. Shipped defaults
    // are the full (minus the generic `secret` token) and
    // also form a non-removable display floor; explicit override rendering
    // goes through the documented masking step, never raw values.
    'hidden_fields' => SensitiveFieldPolicy::DEFAULT_HIDDEN,

    // Type: array | Default: [] | Fields shown masked.
    // List shape: plain names plus optional per-name strategy entries
    // (`'phone' => 'phone'`, strategies: email|phone|card|default;
    // auto-selected from the field-name shape otherwise). Masking is
    // PRESENTATION-ONLY — stored columns keep the original value for the
    // authorized restore path (v1.1), and generic masks use a fixed width
    // so short values never leak and length is not disclosed. Masking
    // never re-admits an excluded or hidden name (precedence:
    // exclude/hidden win); the shapes live in Support\ValueMasker and
    // apply to list, detail, diff, raw JSON and actor display fields.
    'masked_fields' => [],

    // Type: boolean | Default: false | Store full model snapshot instead of changes only.
    'store_full_snapshot' => false,

    // Type: boolean | Default: true | Track soft delete/restore (restored-event
    // handling rides along with the soft-delete path).
    'track_soft_deletes' => true,

    // Type: boolean | Default: true | Track force delete.
    'track_force_delete' => true,

    // Type: array | Default: [] | Registered custom audit events
    // V1.1): map of application event class => recorded
    // audit event name, e.g. [App\Events\InvoiceExported::class =>
    // 'billing.invoice-exported']. Each listed class gets the package
    // listener attached at boot (skipped while `enabled` is false); events
    // implementing ProvidesAuditPayload record their declared
    // subject/old/new/metadata, others are recorded name-only — event
    // property values are never reflected into. Recorded names must pass
    // the RecordCustomAudit validation rules (docs/custom-events.md); a
    // missing class or empty name fails boot (fail-fast, the established precedent).
    'custom_events' => [],

    /*
    |--------------------------------------------------------------------------
    | Theme / UI (the theming decision)
    |--------------------------------------------------------------------------
    */

    'ui' => [
        // Type: string | Default: 'auto' | 'auto'|'tailwind'|'bootstrap'|'custom' (the theming decision).
        'theme' => 'auto',
        // Type: string|null | Default: null | Custom layout view (the theming decision).
        // DEPRECATED for the Tailwind theme (owner decision 2026-12-12): its
        // dashboard always renders as a standalone prototype-parity document
        // and ignores this key; the Bootstrap theme still honors it.
        'layout' => null,
        // Type: string | Default: 'auto' | 'auto'|'on'|'off' dark mode (the theming decision).
        'dark_mode' => 'auto',
        // Type: boolean | Default: false | Whether views are published
        // (informational flag; the `audit-trail-views` publish tag and the
        // `audit-trail:publish --tag=views [--theme=…]` wrapper always work).
        'publish_views' => false,
        // Type: string|null | Default: null | Custom view namespace.
        'custom_view_namespace' => null,
        // Type: string | Default: 'auto' | 'auto'|'package'|'published' asset
        // source (added key, the theming decision). Live since: publishing the
        // `audit-trail-assets` tag copies resources/dist/* to
        // public/vendor/audit-trail/, which `published` (and `auto` once that
        // copy exists) serves through the host pipeline; `package`/`auto`
        // otherwise stream the file from the package `audit-trail.asset` route.
        'assets' => 'auto',
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention — landed in v1.1. The behavior, the prune
    | command and the application-owner privacy responsibility are documented in
    | docs/retention-and-privacy.md.
    |--------------------------------------------------------------------------
    */

    'retention' => [
        // Type: boolean | Default: false | Enable pruning. Gates ONLY the
        // automatic schedule below; `audit-trail:prune` stays runnable
        // manually while this is off.
        'enabled' => false,
        // Type: integer | Default: 90 | Delete logs older than X days.
        'days' => 90,
        // Type: array | Default: [] | Models whose logs never prune. Exact
        // stored auditable_type values (FQCN or morph alias).
        'keep_forever_models' => [],
        // Type: string|null | Default: 'daily' | Prune schedule keyword:
        // hourly|daily|weekly|monthly; null/unknown = no schedule (manual
        // runs only).
        'schedule' => 'daily',
    ],

    /*
    |--------------------------------------------------------------------------
    | Restore / version rollback (v1.1)
    |--------------------------------------------------------------------------
    |
    | The public-API decision reserved this seam as `restore.enabled` +
    | `permissions.restore` gate; the keys below are that reservation becoming
    | live. Nothing here grants access on its own: `enabled` only makes the
    | POST `audit-trail.restore` route registrable at boot, and the restore
    | action re-checks it at request time, so a stale route cache cannot keep
    | a disabled restore reachable.
    */

    'restore' => [
        // Type: boolean | Default: false | Opt-in feature switch.
        // false = no restore route is registered and the action refuses to run.
        'enabled' => false,
        // Type: string | Default: 'RESTORE' | confirmation phrase. The
        // POST body must carry `confirm` with exactly this value, so a restore
        // can never be triggered by a stray click or a pre-filled form. It is a
        // friction word, not a secret — never put a credential here (a deliberate safeguard).
        'confirm_phrase' => 'RESTORE',
    ],

    /*
    |--------------------------------------------------------------------------
    | Export — landed in v1.1; inert in v1.0 installs.
    | Route: GET /audit-trail/export (CSV/JSON of the current dashboard query).
    | Behavior, the frozen safe row cap and the privacy floor: docs/export.md.
    |--------------------------------------------------------------------------
    */

    'export' => [
        // Type: boolean | Default: true | Enable export.
        'enabled' => true,
        // Type: array | Default: ['csv', 'json'] | Allowed formats.
        'formats' => ['csv', 'json'],
        // Type: integer | Default: 5000 | Max rows per export.
        'max_rows' => 5000,
        // Type: boolean | Default: true | Require export permission.
        'permission_required' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-tenancy (`tenant_id`) — the API-and-tenant decision
    |--------------------------------------------------------------------------
    |
    | Tenancy is OPTIONAL and OFF by default. While `enabled` is false the
    | `tenant_id` column stays a plain nullable column: an explicit
    | `context['tenant_id']` passed to log()/logCustom() is still stored (the
    | shipped v1.1 passthrough), but no resolver runs and no read is scoped.
    |
    | Turning it on activates BOTH sides together (the API-and-tenant decision): capture
    | resolves a tenant via the precedence chain context > resolver > subject
    | model attribute > null, and every package read composes the isolation
    | predicate `tenant_id = :current [OR tenant_id IS NULL if include_null]`
    | on the shared query seam. Isolation is NOT an Eloquent global scope, so
    | the tenant-agnostic privacy commands (prune/anonymize) keep their
    | documented cross-cutting behavior.
    */

    'tenant' => [
        // Type: boolean | Default: false | Master switch (the API-and-tenant decision).
        // false = tenant_id is caller-driven only, no read scoping, no resolver.
        'enabled' => false,
        // Type: string|null | Default: null | FQCN implementing
        // Contracts\TenantResolver, container-bound by the provider (the
        // user.resolver precedent). It MUST be read-only: resolving a tenant
        // never authenticates, writes, or triggers side effects. null = no
        // host resolver, so capture falls through to the subject attribute and
        // an isolated read has no scope (fails closed).
        'resolver' => null,
        // Type: string | Default: 'tenant_id' | The tenant column name.
        // Configurable only for hosts that renamed its semantics; validated to
        // a bare SQL identifier before it reaches a builder, so a malformed
        // value degrades to the shipped default rather than injecting.
        'column' => 'tenant_id',
        // Type: boolean | Default: false | Whether null-tenant rows are
        // re-admitted to a tenant-scoped reader (the API-and-tenant decision). Default hidden:
        // a pre-tenancy row is not silently shown inside a tenant's history.
        'include_null' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | API — v1.2 feature, live (the API-and-tenant decision)
    |--------------------------------------------------------------------------
    |
    | Disabled by default: while `enabled` is false no API route registers at
    | all and the default route inventory is unchanged. Turning it on mounts
    | five read-only GET operations (list, detail, model history, user
    | activity, export) under `prefix`, guarded by `middleware` plus the same
    |  abilities the dashboard uses. The group is independent of
    | `dashboard.enabled`/`register_routes` and carries no `web` middleware (no
    | session, no CSRF); `pagination_limit` caps the page size and can never be
    | raised above the frozen query-seam ceiling (100).
    */

    'api' => [
        // Type: boolean | Default: false | Enable API endpoints.
        'enabled' => false,
        // Type: string | Default: 'api/audit-trail' | API route prefix.
        'prefix' => 'api/audit-trail',
        // Type: array | Default: ['auth', 'api'] | API middleware.
        'middleware' => ['auth', 'api'],
        // Type: integer | Default: 50 | Max items per page.
        'pagination_limit' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts (webhook notifications, email/Slack/Discord) — v1.2 feature, live
    |--------------------------------------------------------------------------
    |
    | DISABLED by default and inert on three independent levels: the
    | master `enabled` switch, at least one `rules` entry matching the
    | captured event, and at least one named `channels` entry the matched
    | rules point at. With the shipped defaults no listener is even
    | registered at boot, so a default install pays nothing.
    |
    | Delivery is ALWAYS queued: the capture-side listener runs
    | in-process, builds a masked payload and hands a queued notification to
    | the worker, so a slow or dead endpoint can never block, slow down or
    | roll back the audited business action. Alert failures are reported once
    | per lost alert, following the queue decision — they are never
    | audit-write failures and never affect the stored entry.
    |
    | Payloads reuse the SAME presentation seam the dashboard and the JSON API
    | render through: `Audit::displayOldValues()/displayNewValues()/
    | diffView()/changedFieldsView()`. Hidden and excluded names are
    | therefore absent and `masked_fields` render masked, byte-for-byte like
    | the views. Alerts also never re-query the database, so a payload can
    | only ever carry the one record it was triggered by — never another
    | tenant's history (the API-and-tenant decision).
    |
    | SAFEGUARD: never put a URL, token or header value in a committed config.
    | Webhook/Slack/Discord endpoints are read from the host environment at
    | DELIVERY time by channel name, so no credential is ever serialized into
    | a queue payload or written to `failed_jobs`.
    */

    'alerts' => [
        // Type: boolean | Default: false | Master switch.
        // false = no listener registration at boot and no alert ever fires.
        'enabled' => false,

        // Type: string|null | Default: null | Queue connection for alert
        // delivery; null = the application default connection. Must NOT be a
        // `sync`-driver connection in production — sync degrades delivery into
        // the business request, which forbids.
        'connection' => null,

        // Type: string | Default: 'audit-alerts' | Queue name for alert jobs.
        // Kept separate from `queue.queue` so a saturated audit-write queue
        // cannot delay alerts (and vice versa).
        'queue' => 'audit-alerts',

        // Type: integer | Default: 3 | Delivery attempts before the terminal
        // report, using the retry budget the queue decision sets.
        'tries' => 3,

        // Type: integer|array | Default: [10, 60, 300] | Per-attempt backoff
        // seconds; the last entry repeats for attempts beyond the list.
        'backoff' => [10, 60, 300],

        // Type: integer|null | Default: null | Per-attempt job timeout in
        // seconds; null = the queue connection default.
        'timeout' => null,

        // Type: integer | Default: 10 | Outbound HTTP timeout (seconds) for
        // the webhook/Slack/Discord drivers. Bounded so one unresponsive
        // endpoint cannot hold a worker slot open indefinitely.
        'http_timeout' => 10,

        // Type: array | Default: [] | Which captured events alert, and where
        // Every rule is an associative array; ALL present keys must
        // match (intersection), and absent keys mean "any":
        //
        // 'event'    => string|list<string>  audit event name(s)
        // ('created'|'updated'|'deleted'|a custom name)
        // 'model'    => string|list<string>  auditable_type value(s) — the
        // stored FQCN or morph alias, compared as stored
        // 'fields'   => list<string>         only when at least one of these
        // is in the record's changed-field names
        // 'tenant'   => string|int|list      only for these tenant_id values;
        // a null-tenant record matches no tenant-restricted rule
        // 'channels' => list<string>         REQUIRED — names of entries in
        // `alerts.channels`. A rule with no usable channel
        // delivers nothing (fail-closed, never "all channels").
        //
        // Example:
        // ['event' => 'updated', 'model' => Product::class,
        // 'fields' => ['price'], 'channels' => ['pricing-webhook']],
        'rules' => [],

        // Type: array | Default: [] | Named delivery endpoints keyed by the
        // name a rule references. `driver` selects the transport:
        //
        // 'webhook' => POST the masked alert JSON to `url`
        // 'slack'   => POST a Slack incoming-webhook block to `url`
        // 'discord' => POST a Discord webhook message to `url`
        // 'mail'    => Laravel `mail` notification channel to `to`
        //
        // Recognized keys: `driver`, `url`, `headers` (map of name => value,
        // for webhook auth), `to` (list of addresses, mail), `subject` (mail),
        // `channel` (slack), `username` (discord), `timeout` (per-channel
        // override of `alerts.http_timeout`). Unrecognized drivers, and HTTP
        // drivers with a missing/blank/non-http(s) `url`, are skipped
        // (fail-closed) rather than guessed at.
        //
        // PLACEHOLDER-ONLY shape — resolve endpoints from the host environment:
        // 'pricing-webhook' => [
        // 'driver' => 'webhook',
        // 'url' => env('AUDIT_ALERT_PRICING_URL'),
        // 'headers' => ['Authorization' => 'Bearer ' . env('AUDIT_ALERT_PRICING_TOKEN')],
        // ],
        // 'ops-mail' => ['driver' => 'mail', 'to' => ['ops@example.test']],
        'channels' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrity / archive — v2.0 features,
    | live; the integrity decision fixes canonicalization, algorithm, key
    | handling, ordering, concurrency and archive semantics.
    |--------------------------------------------------------------------------
    |
    | Both blocks are DISABLED by default and independent of each other:
    | archiving works on unhashed rows and chaining works without archiving.
    | Checksums are OPTIONAL TAMPER EVIDENCE, NOT LEGAL CERTIFICATION
    | (the integrity decision): an HMAC-SHA256 digest over the frozen canonical
    | serialization (version `at1`, AuditIntegrityService::CANON_VERSION), stored
    | in the `checksum` column and
    | chained through the previous row's digest in ascending-id order while
    | `integrity.enabled` is on. Never put secrets in this file —
    | `integrity.key` must come from the host environment.
    */

    'integrity' => [
        // Type: boolean | Default: false | Compute a chained checksum for every
        // audit entry at write time. While false the write path
        // is byte-for-byte unchanged and `checksum` stays NULL.
        'enabled' => false,
        // Type: boolean | Default: true | Link each digest to the previous row's
        // checksum (tamper-proof chain); false degrades to standalone
        // per-row checksums (unchained option).
        'chain' => true,
        // Type: string|null | Default: null | OPTIONAL dedicated HMAC key from the
        // host environment, e.g. env('AUDIT_TRAIL_INTEGRITY_KEY') — PLACEHOLDER
        // ONLY, never a committed literal (a deliberate safeguard). null = a key derived
        // from app.key (the integrity decision). Changing or losing the key invalidates
        // every stored digest until an administrative rechain() run.
        'key' => null,
    ],

    'archive' => [
        // Type: boolean | Default: false | Enable the separate-table archive path
        // (the JSON-file/CSV/S3 targets are unclaimed extension points,
        // the integrity decision). While false `audit-trail:archive` refuses to run
        // (fail-closed). Archiving is an idempotent COPY into
        // `{table_name}_archive` that never deletes source rows —
        // removal stays `audit-trail:prune`'s confirmed job — and eligibility
        // is exactly the retention window (`--days` else `retention.days`,
        // `retention.keep_forever_models` excluded).
        'enabled' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Analytics / anomaly signals (widgets, bulk change detection,
    |  anomaly rules) — v2.0 features, live
    |--------------------------------------------------------------------------
    |
    | DISABLED by default: while `enabled` is false no analytics route
    | registers at all, the default-boot route inventory is unchanged, and the
    | action refuses to run at request time (stale-route-cache guard, the
    | export/restore precedent). When on, ONE dashboard page (`/analytics`,
    | `audit-trail.analytics`) renders bounded aggregate widgets — most active
    | users, most changed models, changes per day, failed events, top IP
    | addresses — plus the four opt-in, threshold-based anomaly signals below.
    |
    | The signals are EXPLAINABLE COUNTERS, NOT DETECTION INTELLIGENCE: each
    | one reports how many stored rows matched a configured threshold within
    | the bounded window, with the matching rule parameters in its
    | explanation. This feature is NOT a SIEM, NOT real-time streaming and NOT
    | machine learning (out-of-scope list) — every rule is a plain GROUP BY
    | / bounded predicate on the audit table, evaluated on page load.
    |
    | Access reuses the dashboard seams: login + the `permissions.view`
    | ability through `audit-trail.authorize:view`, the tenant isolation
    | predicate composed server-side on every aggregate (the API-and-tenant decision), and a
    | hard-bounded date window so an aggregate can never scan unbounded
    | history (known risk "unbounded aggregate queries degrade performance").
    */

    'analytics' => [
        // Type: boolean | Default: false | Opt-in feature switch.
        // false = no route registration at boot and the action refuses to run.
        'enabled' => false,
        // Type: integer | Default: 30 | Window (days) applied when the request
        // carries no date_from/date_to. Clamped to 1..`max_window_days`.
        'default_window_days' => 30,
        // Type: integer | Default: 92 | Hard ceiling for any requested or
        // defaulted window (bounded date ranges). Clamped to 1.366 —
        // raising this past one year is refused by the action, not by config.
        'max_window_days' => 92,
        // Type: integer | Default: 10 | Rows per top-N widget and per signal
        // breakdown; clamped to 1..50 so a widget can never grow unbounded.
        'top_n' => 10,
        // Type: integer | Default: 5 | Sample rows attached to one anomaly
        // signal; clamped to 1..20.
        'sample_limit' => 5,
        // Type: array | Default: ['failed', '*.failed', '*_failed'] | Event
        // names counted by the "failed events" widget. Bounded decision
        // (owner-confirmed): the package has no native failed-event vocabulary
        // (audit-write failures go to the app log per the queue decision, never into
        // rows), so "failed" is a host-tunable NAME pattern set with the same
        // exact + whole-name `*`/`?` glob, case-insensitive matching as
        // `exclude_fields` — no implicit substring. `[]` counts nothing.
        'failed_event_patterns' => ['failed', '*.failed', '*_failed'],

        // Type: array | Default: as below | The four rules plus
        // the bulk-change counter (folded into `unusual_volume`, a bounded decision).
        // Every rule is OFF unless `enabled` is true AND `analytics.enabled`
        // is on; each one only ever counts rows inside the bounded window and
        // explains itself with its own threshold parameters.
        'anomalies' => [
            // "unusual IP": an authenticated actor's entry from an IP
            // that actor has NOT been seen using during the preceding
            // `lookback_days` (first-seen-in-lookback, per actor + IP).
            'unusual_ip' => [
                // Type: boolean | Default: false | Rule switch.
                'enabled' => false,
                // Type: integer | Default: 30 | Prior-activity lookback days;
                // clamped to 1..366.
                'lookback_days' => 30,
            ],
            // "unusual time": an entry whose local hour falls inside
            // the configured quiet-hours range (wrap-around aware, e.g.
            // 22:00–06:00 counts 23:xx and 05:xx but not 12:xx).
            'unusual_time' => [
                // Type: boolean | Default: false | Rule switch.
                'enabled' => false,
                // Type: string | Default: '22:00' | Quiet-hours start (HH:MM,
                // 24h; malformed values disable the rule, fail-toward-off).
                'from' => '22:00',
                // Type: string | Default: '06:00' | Quiet-hours end (HH:MM).
                'to' => '06:00',
            ],
            // "unusual number of changes" + bulk change
            // detection: one actor with at least `threshold` entries inside
            // the window (the window IS the measurement period, so
            // "500 in 1 minute" is a 1-day-window, threshold-500 reading).
            'unusual_volume' => [
                // Type: boolean | Default: false | Rule switch.
                'enabled' => false,
                // Type: integer | Default: 100 | Entries per actor per window;
                // clamped to 1..1000000.
                'threshold' => 100,
            ],
            // "unusual user behavior": an actor performing an event on
            // a model they have NOT been seen performing it on during the
            // preceding `lookback_days` (first-seen actor + event + model).
            'unusual_behavior' => [
                // Type: boolean | Default: false | Rule switch.
                'enabled' => false,
                // Type: integer | Default: 30 | Prior-activity lookback days;
                // clamped to 1..366.
                'lookback_days' => 30,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Approval workflow connection — v2.0 feature
    |--------------------------------------------------------------------------
    |
    | OPTIONAL and DISABLED by default. The brief asks only that the audit
    | trail "can connect with approval plugin" and names the chain
    | `Change requested -> Pending approval -> Approved -> Applied`; the
    | package ships NO approval product and assumes NO third-party package
    | (out-of-scope items 6 and 7). This block is the narrow opt-in seam:
    | a host maps its own workflow callback events onto the package listener,
    | and each recorded transition becomes one tenant-safe audit entry whose
    | event name is `{event_prefix}.{state}` (default `approval.requested`,
    | `approval.pending`, `approval.approved`, `approval.applied`, plus the
    | bounded-decision terminal `approval.rejected`).
    |
    | The state machine, the "applied only after approved" ordering rule,
    | the duplicate/replay idempotency and the tenant-safe metadata
    | all live in the internal Actions\ApprovalAuditCoordinator — an adapter
    | or a host event can never widen them. With the shipped defaults nothing
    | registers at boot and no adapter is resolved, so a default install pays
    | nothing.
    |
    | SAFEGUARD: never put a URL, token or credential in a committed config —
    | `adapter` names a CLASS the container builds, and that class reads its
    | own external-workflow credentials from the host environment at call time.
    */

    'approval' => [
        // Type: boolean | Default: false | Master switch. false =
        // no listener registration at boot, the coordinator records nothing
        // (fail-closed) and no adapter is resolved.
        'enabled' => false,
        // Type: string|null | Default: null | FQCN implementing
        // Contracts\ApprovalWorkflowAdapter, container-bound by the provider
        // (the user.resolver/tenant.resolver precedent). Notified AFTER a
        // transition is recorded; a throwing adapter is caught and reported as
        // one log warning, never an audit-write failure. null = record
        // the audit metadata only, with no external sync.
        'adapter' => null,
        // Type: string | Default: 'approval' | Event-name prefix; the recorded
        // name is `{event_prefix}.{state}` (docs/custom-events.md namespacing).
        // A malformed/blank value degrades to the shipped default rather than
        // producing an unrecordable name.
        'event_prefix' => 'approval',
        // Type: array | Default: [] | Application event classes the package
        // listener attaches to at boot (the custom_events registration
        // precedent). Each listed class gets ApprovalAuditListener@handle
        // attached (skipped while `enabled` is false); only events implementing
        // Contracts\ProvidesApprovalTransition are recorded, others are skipped
        // — the package never reflects into host event properties. A missing
        // class fails boot (fail-fast, the established precedent).
        'events' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication audit — v2.0 feature
    |--------------------------------------------------------------------------
    |
    | OPTIONAL and DISABLED by default. While `enabled` is false no
    | listener registers at boot and no authentication event is recorded, so a
    | default install pays nothing. Turning it on attaches the package listener
    | to Laravel's NATIVE auth events — login success (Login), failed login
    | (Failed), logout (Logout) and password reset (PasswordReset) — and each
    | becomes one tenant-safe audit entry named `{event_prefix}.{type}` that
    | reuses the SAME single write seam as every other capture, so actor /
    | request context, sensitive-field masking, the
    | queued-write mode, tenant scope and the queue decision's failure
    | semantics all apply unchanged.
    |
    | SECRET SAFETY: the listener reads ONLY the guard name and the
    | (nullable) user off each event — it NEVER touches `Failed::$credentials`
    | (a #[\SensitiveParameter]), and auth entries carry NO old/new value
    | snapshots at all, so a password, token, reset code or the attempted
    | login identifier can never enter a payload.
    |
    | ENUMERATION SAFETY (a bounded decision): a failed login is
    | recorded against the targeted account ONLY when one resolves; an attempt
    | for a NONEXISTENT account has no persisted subject to anchor to
    | (auditable_type/auditable_id are NOT NULL and the package never fabricates
    | a subject), so it writes no row. Neither path stores the attempted
    | identifier, so the log cannot be used to enumerate accounts.
    |
    | ACTOR TIMING (a bounded decision): Laravel fires `Login` BEFORE the
    | session guard holds the user, so a login entry resolves no actor from the
    | guard (it matches normal capture at that instant); the targeted/authentic
    | user is always preserved through the SUBJECT columns instead. `Logout`
    | fires while the guard still holds the user, so its actor resolves.
    |
    | EXTENSION EVENTS: password-changed, email-changed and
    | two-factor-changed have NO native Laravel event. They are covered as
    | DOCUMENTED extension events — a host dispatches its own event and maps it
    | onto the `{event_prefix}.{type}` name through the existing `custom_events`
    | seam (or records it via AuditManager::logCustom() with a persisted user
    | subject). The recorder accepts all seven types directly.
    */

    'auth' => [
        // Type: boolean | Default: false | Master switch. false =
        // no listener registration at boot and no auth event is ever recorded.
        'enabled' => false,
        // Type: string | Default: 'auth' | Event-name prefix; the recorded name
        // is `{event_prefix}.{type}` (docs/custom-events.md namespacing). A
        // malformed/blank value degrades to the shipped default rather than
        // producing an unrecordable name.
        'event_prefix' => 'auth',
        // Type: array | Default: all seven types | Which auth event types
        // are recorded while the module is on; a host may drop entries (e.g.
        // 'login-failed') to stop recording that type. An explicit empty list
        // records nothing. Unknown names are refused by the recorder's type
        // validation, never silently stored.
        'events' => [
            'login',
            'login-failed',
            'logout',
            'password-reset',
            'password-changed',
            'email-changed',
            'two-factor-changed',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Annotations — comments & tags — v2.0 feature,
    | live
    |--------------------------------------------------------------------------
    |
    | OPTIONAL and DISABLED by default ("outside all earlier releases"):
    | while `enabled` is false no annotation route registers at all, the
    | default-boot route inventory is unchanged, and every action refuses to
    | run at request time (the export/restore/analytics stale-route-cache
    | guard). Annotations are API operations only — they mount INSIDE the
    |  API group, so they require BOTH `api.enabled` AND
    | `annotations.enabled`, carry the api.middleware stack (default
    | ['auth', 'api'], no session/CSRF) and are named `audit-trail.api.*`.
    |
    | Authorization reuses the AuditGate seam: listing comments/tags
    | requires `permissions.view_detail`, writing (create comment, attach or
    | detach a tag) requires `permissions.annotate`. Tenant isolation reuses
    | the TenantContext verdict — the parent audit record is resolved
    | inside assertReadableScope()/assertRecordVisible() first, so a
    | cross-tenant annotation attempt is one generic 404 (never a 403
    | existence oracle) and annotation rows inherit the record's tenant_id.
    |
    | Comment bodies and tag values are stored RAW and escaped only on output
    | the JSON responses encode them and the shared
    | `<x-audit-trail::audit.annotations>` component prints every value
    | through {{ }}, so submitted HTML/script is never rendered as markup.
    |
    | SAFEGUARD: never put a credential or secret in a comment or tag; the
    | length bound and the tag taxonomy below are the only content controls.
    */

    'annotations' => [
        // Type: boolean | Default: false | Master switch.
        // false = no annotation route registration at boot and every action
        // refuses to run (fail-closed, the analytics/restore precedent).
        'enabled' => false,

        // Type: array | Default: as below | Audit-comment controls.
        'comments' => [
            // Type: integer | Default: 2000 | Hard ceiling (characters) for one
            // comment body. Bounds unmoderated content growth (a known risk);
            // a longer submission is refused with a 422, never truncated
            // silently. Clamped to 1..65535 at read time.
            'max_length' => 2000,
        ],

        // Type: array | Default: as below | Audit-tag controls.
        'tags' => [
            // Type: array | Default: list | The CONFIGURABLE tag
            // taxonomy: only a value present here may be attached, so the
            // vocabulary is host-owned and closed — an unknown tag is refused
            // with a 422 rather than stored. `[]` disables attaching entirely.
            'allowed' => ['billing', 'security', 'content', 'pricing', 'user-data'],
            // Type: integer | Default: 10 | Max distinct tags on one audit
            // record. Bounds per-record taxonomy growth (a known risk); a further
            // attach past the cap is refused with a 422. Clamped to 1..100.
            'max_per_audit' => 10,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Route aliases
    |--------------------------------------------------------------------------
    |
    | Read-only aliases of dashboard.* kept for the pre-named contract;
    | prefer the canonical dashboard.* keys in new code.
    */

    // Type: string | Default: 'audit-trail' | Alias of dashboard.path.
    'route_prefix' => 'audit-trail',
    // Type: string|null | Default: null | Alias of dashboard.domain.
    'route_domain' => null,
    // Type: array | Default: ['web', 'auth'] | Alias of dashboard.middleware.
    'route_middleware' => ['web', 'auth'],
    // Type: string | Default: 'audit-trail' | Route name prefix.
    'route_name_prefix' => 'audit-trail',
    // Type: boolean | Default: true | Register package routes at all.
    'register_routes' => true,

];
