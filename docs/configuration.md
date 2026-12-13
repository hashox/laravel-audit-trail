# Configuration Reference — hashox/laravel-audit-trail v1.0

- **Doc ID:** DOC-002
- **Status:** Accepted (with the v1.0 sign-off, `docs/releases/v1.0-sign-off.md`)
- **Date:** 2026-11-26
- **Ticket:** AT-019
- **Source requirements:** src.txt §21.3 (configuration docs), §12.1–§12.9 (canonical keys), §11 (routing keys), SEC-1/2/3/6, PRIV-1/4, DX-2, §22.1–§22.4 (version plan)
- **Authority note:** this document describes the shipped `config/audit-trail.php`. Where the spec's §11 key *names* differ from §12's *nested* names, the nested `dashboard.*` form is canonical and the flat `route_*` keys are read-only aliases (ADR-0003 §8, ADR-0002 §4 item 3). Where §12.1 pre-named flat `queue_logs`/`queue_name`, the nested `queue.*` form wins (ADR-0003 §7/§8).

## 1. How configuration is resolved

- The package ships defaults for **every** documented key and merges them with
  `mergeConfigFrom()`, so a published `config/audit-trail.php` may contain only
  the keys you changed. Drift between the shipped file and the internal default
  map is asserted by `tests/Feature/ConfigPublishingTest.php`
  (`test_config_file_registers_every_documented_key_with_spec_default`,
  `test_published_partial_config_merges_under_package_defaults`,
  `test_shipped_defaults_carry_the_full_sec2_and_fr30_lists`).
- Every value object read is `Hashox\AuditTrail\Support\AuditConfig`; boot-time code
  reads a fresh runtime snapshot, so a config change takes effect on the next
  request **except** for the route group, which is registered at boot — after
  changing `dashboard.path`, `dashboard.domain`, `dashboard.middleware`,
  `route_name_prefix` or `register_routes`, run `php artisan route:clear`.
- **Never put secrets in this file.** Use `env()` placeholders (e.g.
  `env('AUDIT_TRAIL_GUEST_TOKEN')`) for `dashboard.guest_access_token`. The
  package reads config only; it never writes it.

Status legend used below: **active** = consumed by v1.0 code; **inert** = shipped
for forward compatibility and consumed by *no* v1.0 route, listener or writer.

## 2. General (§12.1)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `enabled` | bool | `true` | Master switch. `false` unregisters routes/menu and stops all capture, even for models already booted with the trait. | active |
| `table_name` | string | `'audit_logs'` | Audit table; resolved at runtime by migration, model and storage (never hardcoded). | active |
| `storage.driver` | string | `'database'` | Storage seam bound to `AuditStorage`; only `database` ships in v1.0 (ADR-0002 §3). | active |
| `queue.enabled` | bool | `false` | Queued writing (FR-34, PERF-3). Semantics frozen by ADR-0003 §3; dispatched to `Jobs\StoreAuditLog` (AT-021, `docs/operations/queue-logging.md`). | active |
| `queue.queue` / `queue.connection` | string\|null | `null` | Target queue name / connection when queueing; a sync-driver connection degrades to a synchronous write (AT-021). | active |
| `queue.tries` / `queue.backoff` / `queue.retry_after` / `queue.timeout` | int / array | `3` / `[10,60,300]` / `null` / `null` | Job retry knobs (ADR-0003 §3.4, at-least-once delivery); `retry_after` applies at the connection level. | active |
| `queue.max_payload_bytes` | int | `65536` | Snapshot cap; an oversize payload is truncated, flagged `metadata._truncated` and noticed (ADR-0003 §5 rule 2, AT-021). | active |
| `default_timezone` | string\|null | `null` (= app timezone) | Display timezone for timestamps in the dashboard. | active |
| `date_format` | string | `'default'` | Display format keyword; `'default'` uses the package format. | active |
| `failure.mode` | string | `'report'` | `report` = fail-open (business mutation survives, exactly one reportable failure emitted); `strict` = fail-closed (audit write aborts and rolls the transaction back). Ignored while queueing. | active |
| `logging.channel` | string\|null | `null` | Log channel receiving audit-write failure reports (ADR-0003 §6). | active |
| `migrations.load` | bool | `true` | Load the package-owned migration; `false` transfers full migration ownership to you. | active |

## 3. Dashboard and routing (§12.2, §11.2–§11.6)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `dashboard.enabled` | bool | `true` | Register dashboard routes and menu entry. | active |
| `dashboard.path` | string | `'audit-trail'` | URL prefix (§11.2). | active |
| `dashboard.domain` | string\|null | `null` | Optional route domain (§11.3). | active |
| `dashboard.middleware` | array | `['web','auth']` | Effective route middleware stack (§11.4); the package appends its own `audit-trail.guest` and per-route `audit-trail.authorize:<action>` seams. | active |
| `dashboard.requires_login` | bool | `true` | Login wall (SEC-1, AUTH-1). | active |
| `dashboard.allow_guest` | bool | `false` | Guest access (**off by default**). Only relaxes login when combined with `requires_login = false` — the conservative pair. | active |
| `dashboard.guest_access_token` | string\|null | `null` | Optional shared secret for guest access (AUTH-4, SEC-6); compare is constant-time, the value is never echoed. | active |
| `dashboard.guest_ip_allowlist` | array | `[]` | Optional IP/CIDR allowlist (AUTH-5, SEC-6). **Empty = no guest IP is admitted.** | active |
| `dashboard.read_only_for_guest` | bool | `true` | Non-safe methods denied to guests; a floor a registered ability cannot unlock. | active |
| `dashboard.items_per_page` | int | `25` | Default page size (PERF-1); caller override is capped at `AuditLogQuery::MAX_PER_PAGE` = 100. | active |
| `route_prefix` / `route_domain` / `route_middleware` | as above | as above | Read-only aliases of `dashboard.path/domain/middleware` (§11.2–§11.4 pre-named contract). | active (alias) |
| `route_name_prefix` | string | `'audit-trail'` | Named-route prefix (§11.5): `<prefix>.index/.show/.diff/.asset`. | active |
| `register_routes` | bool | `true` | Register package routes at all (§11.6). `false` = mount the controller on your own routes. | active |

## 4. Permissions (§12.3)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `permissions.enabled` | bool | `true` | Consult the Gate at all. `false` still requires login (SEC-1) — it only skips the ability check. | active |
| `permissions.view` | string | `'audit-trail.view'` | Ability for the list page and the menu entry. | active |
| `permissions.view_detail` | string | `'audit-trail.view-detail'` | Ability for the detail **and** diff pages, enforced independently of `view`. | active |
| `permissions.delete` | string | `'audit-trail.delete'` | Ability the `AuditLogPolicy` routes destructive actions through; no v1.0 UI performs them. | active (policy seam) |
| `permissions.export` | string | `'audit-trail.export'` | Ability for the CSV/JSON export (AT-025, v1.1). | active |
| `permissions.restore` | string | `'audit-trail.restore'` | Ability for the version restore / deletion rollback (AT-023, v1.1) while `restore.enabled` is on. | active (flag-bound) |
| `permissions.settings` | string | `'audit-trail.manage-settings'` | Feature gate name for a future settings surface (SEC-4 "manage settings"). | inert |

Permission **names are configurable** (§23.3): the strings above are the only
place they are defined, and `Hashox\AuditTrail\Support\AuditGate` maps each action
to its configured name. The package defines no abilities of its own — it calls
yours, and only when you have defined them (see `docs/security.md` §5).

## 5. User and request context (§12.4, §9)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `user.enabled` | bool | `true` | Capture an actor at all (`false` also strips a caller-supplied actor override). | active |
| `user.guards` | array | `['web']` | Guards consulted, in deterministic first-match order; same numeric id under two guards stays distinguishable via `user_type`/`guard`. | active |
| `user.model` | string\|null | `null` (= app `User`) | Restricts which actor classes are accepted. | active |
| `user.resolver` | string\|null | `null` | Custom `UserResolver` implementation (FR-15, ADR-0002 §3); an unusable class falls back to the default guard resolver. | active |
| `user.display_fields` | array | `['name','email']` | Which user attributes may be copied into `user_name`/`user_email`. | active |
| `user.store_user_agent` | bool | `true` | `user_agent` column (FR-20). | active |
| `user.store_ip` | bool | `true` | `ip_address` column, IPv4 and IPv6 (FR-19). | active |
| `user.store_url` / `user.store_method` / `user.store_request_id` | bool | `true` | `url`, `method`, `request_id` columns (FR-21/22/23). | active |
| `user.request_id_headers` | array | `['X-Request-Id','X-Trace-Id']` | Header names (plus a `request.id` attribute) read for the id — never generated. | active |
| `user.store_console_command` | bool | `true` | Command name for console events, derived from argv only (FR-24). | active |
| `user.store_queue_job` | bool | `true` | Job class for queue events from the worker scope (FR-25). | active |
| `user.store_system_user` | bool | `false` | OS account of a console/queue process (**off by default** — infrastructure detail). | active |
| `user.url_redact_query_keys` | array | `[]` | Extra query-parameter names whose **values** become `***` in stored URLs, on top of a non-removable floor. | active |
| `user.actor_labels` | array | `guest/http → Guest`, `console → Console`, `queue → Queue worker`, `system → System` | Labels stored in `metadata.actor_label` when there is no authenticated user; an empty label disables labeling and never invents a user (FR-16). | active |

## 6. Models and fields (§12.5)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `models` | array | `[]` | Models audited without the trait; `[Class => ['events' => [...], 'except' => [...], 'only' => [...]]]` or a plain list. Unknown/non-model classes fail fast. | active |
| `events` | array | `['created','updated','deleted']` | Global event list (v1.0 MVP set, §22.1). The observer only implements these plus the soft-delete/force-delete paths. | active |
| `include_fields` | array | `[]` | FR-28 allowlist (top-level attribute names). Can never re-admit an excluded floor name. | active |
| `exclude_fields` | array | `SensitiveFieldPolicy::DEFAULT_EXCLUDED` (the full SEC-2 set) | Never stored, at any nesting depth. Config **extends** a non-removable floor; it cannot shrink it. | active |
| `hidden_fields` | array | `SensitiveFieldPolicy::DEFAULT_HIDDEN` (FR-30 set) | Absent from list/detail/diff/raw JSON. Also a non-removable display floor. | active |
| `masked_fields` | array | `[]` | Rendered masked in the dashboard (`email`, `phone`, `card`, `default` strategies; auto-selected from the value shape when no strategy is given). Never re-admits an excluded/hidden name. | active |
| `store_full_snapshot` | bool | `false` | Store the whole attribute set instead of only changed fields (`changed_fields` still lists only real changes). | active |
| `track_soft_deletes` | bool | `true` | Carried from §12.5; a soft delete is captured as an ordinary `deleted` entry whose `old_values` carry the trash timestamp, but there is still no `trashed`/`restored` lifecycle listener. | inert for capture — a `restored` entry exists only as the record the deletion rollback writes (§8) |
| `track_force_delete` | bool | `true` | Carried from §12.5; force-delete capture is part of the delete path. | active |

Matching rules for the four field lists (SEC-2/3, FR-28–FR-31, AT-010 decision):
exact match, case-insensitive, **or** a `*`/`?` glob matched against the whole
name. There is deliberately no implicit substring matching — `secret` must not
silently swallow `secretary_name`. Precedence: `exclude` > `include` > `hidden` >
`masked`.

## 7. Theme and UI (§12.6, ADR-0004)

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `ui.theme` | string | `'auto'` | `auto` \| `tailwind` \| `bootstrap` \| `custom`. An invalid value throws at boot; `auto` resolves by the documented cascade and falls back to Tailwind. | active |
| `ui.layout` | string\|null | `null` | `null` = standalone page; a view name = embedded in your layout. | active |
| `ui.dark_mode` | string | `'auto'` | `auto` \| `on` \| `off`, scoped to the package wrapper. | active |
| `ui.publish_views` | bool | `false` | Informational flag documenting that you took view ownership. | active (metadata) |
| `ui.custom_view_namespace` | string\|null | `null` | Namespace resolved by the cascade before project markers. | active |
| `ui.assets` | string | `'auto'` | `auto` \| `package` \| `published` — where the standalone layout loads `audit-trail-base.css` from. | active |

See `docs/dashboard-and-theming.md` §3–§6 for behavior, and §6 of that document
for the asset-publish caveat (the `audit-trail-assets` tag is **not** registered
in v1.0).

## 8. Retention, export, API (§12.7–§12.9)

These blocks ship with their §12 defaults so your published config stays
forward-compatible. `api.*` activates **no** route, command, listener or writer
(`ConfigPublishingTest::test_no_future_flag_activates_a_route_or_listener`
asserts exactly that, and that a runtime flag flip cannot add a route after
boot). `export.*` landed in v1.1 (AT-025) and `restore.enabled` in AT-023, both
switch-bound at boot and re-checked at request time. While `restore.enabled` is on,
the package registers `POST <prefix>/{audit}/restore` and the dashboard reveals its
restore panel plus the list's row-level Rollback control; since the owner decision of
2026-12-12 that seam covers two shapes — **undoing** the change an `updated` entry
captured (reverting the AT-036 selection, or every restorable field, back to the
entry's `old_values` while the row still holds the captured baseline) and
*un-deleting* the subject of a `deleted` entry **when that model uses `SoftDeletes`**.
A `created` entry and a hard-deleted row are refused, and no new config key was
added: the same switch, the same `permissions.restore` ability and the same
`restore.confirm_phrase` govern both (`docs/security.md` §5,
`docs/dashboard-and-theming.md` §1). `retention.*` became live
in v1.1 (AT-029): it registers the `audit-trail:prune` /
`audit-trail:anonymize` **commands** unconditionally and a **schedule** only
while `retention.enabled` is on — it adds no route and no event listener, so the
guard above still holds. See `docs/retention-and-privacy.md`.

| Key | Default | Reality |
| --- | --- | --- |
| `retention.enabled` / `days` / `keep_forever_models` / `schedule` | `false` / `90` / `[]` / `'daily'` | **Landed (AT-029, v1.1):** `audit-trail:prune` deletes rows strictly older than *now − days*, honoring `keep_forever_models`, in id-ordered chunks; `audit-trail:anonymize {user} {--delete}` erases one actor's rows (anonymize or hard-delete) through the `AuditStorage` seam. `enabled` gates **only** the automatic boot-time schedule (`schedule` = hourly\|daily\|weekly\|monthly; null/unknown = manual-only); a manual prune always runs. Retention stays **off** by default and privacy compliance remains the application owner's responsibility. See `docs/retention-and-privacy.md`. |
| `export.enabled` / `formats` / `max_rows` / `permission_required` | `true` / `['csv','json']` / `5000` / `true` | **Landed (AT-025, v1.1):** `GET /audit-trail/export` streams CSV or JSON of the current dashboard query. `formats` accepts only formats that exist (`xlsx` stays rejected), `max_rows` is clamped to the frozen `ExportAuditLogs::HARD_MAX_ROWS` = 50000 ceiling, and `permission_required = false` falls back to the `view` ability rather than turning the export into an open door. See `docs/export.md`. |
| `api.enabled` / `prefix` / `middleware` / `pagination_limit` | `false` / `'api/audit-trail'` / `['auth','api']` / `50` | No API routes. `AuditLogController::json()` exists for §11.7 method-3 host reuse but is not routed. |

## 9. Multi-tenancy (§13.1 `tenant_id`, §18.11, §22.3 — AT-032, v1.2)

Optional tenant identity and read isolation, **off by default** (ADR-0005 §2).
While `tenant.enabled` is `false` the `tenant_id` column stays a plain nullable
column: an explicit `context['tenant_id']` passed to `log()`/`logCustom()` is
still stored (the shipped v1.1 passthrough), but no resolver runs and no read is
scoped. Turning it on activates **capture resolution and read scoping together**.

| Key | Type | Default | Effect | Status |
| --- | --- | --- | --- | --- |
| `tenant.enabled` | bool | `false` | Master switch (ADR-0005 §2.1). `false` = `tenant_id` is caller-driven only, no read scoping, no resolver. | active |
| `tenant.resolver` | string\|null | `null` | FQCN implementing `Hashox\AuditTrail\Contracts\TenantResolver`, container-bound by the provider (the `user.resolver` precedent). It **must be read-only** — resolving a tenant never authenticates, writes, or triggers side effects. An absent/unusable class degrades to a null-resolver. | active |
| `tenant.column` | string | `'tenant_id'` | The §13.1 tenant column. Configurable only for hosts that renamed its *semantics*; identifier-validated before it reaches a builder or the schema, so a malformed value degrades to the default rather than injecting. | active |
| `tenant.include_null` | bool | `false` | Whether null-tenant (pre-tenancy/legacy) rows are re-admitted to a tenant-scoped reader (ADR-0005 §2.5). Default hidden. | active |

**Capture precedence (write, ADR-0005 §2.2):** `context['tenant_id']` →
`tenant.resolver` → the subject model's own `tenant.column` attribute → `null`.
The explicit caller context is honored even while tenancy is off; steps 2–4 run
only while enabled. A resolver that throws degrades to "no tenant" (`null`)
rather than mis-attributing history — the same fail-safe posture as the AT-011
actor resolver, surfaced through the ADR-0003 failure semantics.

**Read isolation (ADR-0005 §2.3):** the one predicate `tenant_id = :current
[OR tenant_id IS NULL if include_null]` composes on the shared
`AuditLogQuery::forTenant()` seam via `Support\TenantContext`, applied by
`AuditListRequest` — so the list, model-history, user-activity (including its
cached actor label), export and the future API all inherit it structurally. It
is deliberately **not** an Eloquent global scope, which keeps the tenant-agnostic
privacy commands (`audit-trail:prune` / `audit-trail:anonymize`, ADR-0005 §2.7)
cross-cutting.

**Denial shape (ADR-0005 §2.4):** a record outside the caller's tenant is a
**404, never a 403** (no existence oracle) on `show`/`diff`/`restore`; a
**null-scope caller** (isolation on, resolver yields no tenant) is denied **403**
(fail-closed) rather than silently shown null-tenant rows. There is **no
client-supplied tenant filter parameter** on any surface — isolation is composed
server-side only, so a smuggled `?tenant_id=` is ignored.

**Schema (ADR-0005 §2.6):** `tenant_id` is already in the frozen §13.1 base stub,
so there is **no column migration**. One additive, guarded, idempotent
package-owned *runtime* migration (`…_add_tenant_index_to_audit_logs_table.php`,
slug `tenant_index`) adds the optional §13.2 index; it never reassigns an
existing row. **Backfill of pre-existing null rows is the application owner's
responsibility** (PRIV-2 ownership posture) — the package cannot know which
tenant a legacy row belonged to.

```php
'tenant' => [
    'enabled' => true,
    'resolver' => App\Audit\CurrentTenantResolver::class, // implements TenantResolver
    'column' => 'tenant_id',
    'include_null' => false,
],
```

## 10. Recipes

**Audit two models, keep secrets out, mask emails:**

```php
'models' => [
    App\Models\Order::class => ['except' => ['internal_note']],
    App\Models\Customer::class => ['only' => ['name', 'email', 'status']],
],
'exclude_fields' => array_merge(
    Hashox\AuditTrail\Support\SensitiveFieldPolicy::DEFAULT_EXCLUDED,
    ['stripe_secret', '*_api_key'],   // extends the floor; cannot remove it
),
'masked_fields' => ['email' => 'email', 'phone' => 'phone'],
```

**Read-only auditor role, separate from admins:**

```php
'permissions' => ['view' => 'audit.view', 'view_detail' => 'audit.view-detail'],
// and in a service provider:
Gate::define('audit.view', fn ($u) => $u->role === 'auditor' || $u->is_admin);
Gate::define('audit.view-detail', fn ($u, $audit) => $u->role === 'auditor' || $u->is_admin);
```

**Restrict to a subdomain behind your own SSO middleware:**

```php
'dashboard' => [
    'domain' => 'audit.example.test',
    'middleware' => ['web', 'auth', 'signed'],
],
```

**Turn the dashboard off without uninstalling:**

```php
'enabled' => false,                       // or 'dashboard' => ['enabled' => false]
```
