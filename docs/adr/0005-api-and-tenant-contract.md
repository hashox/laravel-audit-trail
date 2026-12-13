# ADR 0005 — JSON API and Tenant-Isolation Contract

- **ID:** ADR-0005
- **Status:** Proposed
- **Date:** 2026-11-30
- **Ticket:** AT-031 (Release v1.2, Priority P1)
- **Prerequisites:** AT-002/ADR-0002 (public API & migration rules — binding here),
  AT-013 (query/filter/sort/pagination seam), AT-014 (permissions & guest access),
  AT-019 (v1.0 sign-off), AT-025 (filtered CSV/JSON export)
- **Source requirements:** src.txt §12.9 (API settings), §18.8 (API mode),
  §18.11 (multi-tenant support), §22.3 (v1.2 scope), §13.1 (`tenant_id` column),
  §13.2 (optional `tenant_id` index)
- **Companion document:** `docs/api/audit-trail.openapi.yaml` (authoritative
  request/response schemas for every operation decided here)
- **Blocks:** the v1.2 API implementation ticket and the tenant capture/isolation
  ticket; every later read path inherits the single isolation rule decided in §2

## Context

§22.3 puts "API endpoints" and "`tenant_id` support" in v1.2. The schema column
already exists (the frozen §13.1 base stub ships `tenant_id` nullable string),
the write path already accepts a caller-supplied `tenant_id` context key
(PC-001 §2.1, `AuditManagerImpl` passthrough), and the read path deliberately
does not: `ExportAuditLogs::COLUMNS` omits `tenant_id` as an "unwritten seam",
`AuditLogQuery` has no tenant predicate, and `api.*` config keys are inert
placeholders. Until this ADR, three facts were undefined and blocking:

1. **The wire contract.** §18.8 names five JSON endpoints (list, view, model
   history, user history, export) but no envelope, error shape, pagination
   shape, versioning rule, or authorization mapping. Building them without a
   frozen contract guarantees drift from the web dashboard (ticket risk 1).
2. **Tenant resolver precedence.** §18.11 says only "optional tenant tracking…
   dashboard can filter by tenant". Three tenant sources already coexist
   (caller context, a future resolver, the subject model's own attribute) with
   no ordering rule.
3. **Null-tenant behavior.** Legacy rows, console/queue/system events and
   hosts without tenancy all produce `tenant_id = NULL`. Undefined null
   semantics is the ticket's named risk "ambiguous null-tenant exposure".

ADR-0002 §3 already froze the outer API frame this ADR fills in: routes under
`api.prefix`, disabled by default (`api.enabled = false`, §12.9), names
`audit-trail.api.*`, response shape = `Audit` resource fields, endpoints added
as minors. ADR-0002 §5/§6 bind the migration and semver rules used below.

Owner-confirmed decisions (this ticket, before writing): docs-only scope (two
files); null-tenant rows hidden under isolation with an opt-in config key;
no separate diff operation; capture-time precedence context > resolver > model.

## Decision

### 1. JSON API contract (§12.9, §18.8)

#### 1.1 Operations

Exactly five read operations — the §18.8 list, no more. A separate diff
operation is **not** part of the contract (owner-confirmed): the detail
payload carries sanitized `old_values`, `new_values` and `changed_fields`, so a
custom dashboard can render its own diff; the web `audit-trail.diff` view is a
presentation of the same three fields via `Audit::diffView()`, so no data is
API-exclusive. Restore and delete are **never** API operations in v1.2: SEC-5
write-once rows plus CSRF-protected web POST is the shipped restore design
(AT-023), and exposing a destructive write over a token-authenticated JSON API
is a separate decision (major-bounded, revisit only with its own ADR).

| # | Operation | Method + path (under `api.prefix`) | Route name | Web parity | Ability (§12.3) |
| --- | --- | --- | --- | --- | --- |
| 1 | List logs | `GET /logs` | `audit-trail.api.index` | `audit-trail.index` | `permissions.view` |
| 2 | Log detail | `GET /logs/{id}` | `audit-trail.api.show` | `audit-trail.show` | `permissions.view_detail` |
| 3 | Model history | `GET /model/{type}/{id}` | `audit-trail.api.model-history` | `audit-trail.model-history` | `permissions.view` |
| 4 | User activity | `GET /user/{type}/{id}` | `audit-trail.api.user-activity` | `audit-trail.user-activity` | `permissions.view` |
| 5 | Export | `GET /export` | `audit-trail.api.export` | `audit-trail.export` | `permissions.export` (falls back to `view` when `export.permission_required = false`, docs/export.md §3) |

Path shapes mirror the web routes one-for-one (same `{type}`/`{id}` resolution
rules, same numeric `whereNumber` constraint on `{id}` for `/logs/{id}`, same
generic 404 for unresolvable `{type}` values without echoing the supplied
name — AT-027/AT-028 behavior reused, never reimplemented). Collection root is
`/logs` rather than `/`: an explicit noun keeps the export/model/user paths
unambiguous under any host-mounted prefix. `entry_uuid` is exposed in payloads
(AT-021 idempotency key) but is **not** a lookup key in v1.2 — numeric `id`
only, matching the web surface; uuid-addressed reads are a reserved additive
minor.

#### 1.2 Activation, prefix, middleware

- `api.enabled` default **false** (SEC-1 secure-by-default; §12.9). While
  false, no API route is registered at all — the same boot-time switch pattern
  as `restore.enabled` (AT-023), and the default-boot route inventory stays
  byte-identical, so the four frozen route-inventory guard tests are untouched
  by the contract. The implementation ticket registers the API group inside an
  `if (config('audit-trail.api.enabled'))` block, and the action re-checks the
  switch at request time so a stale route cache cannot keep a disabled API
  reachable (the export/restore precedent).
- `api.prefix` default `api/audit-trail` (§12.9 pre-named key, verbatim).
- `api.middleware` default `['auth', 'api']` (§12.9 pre-named key, verbatim).
  Two hard rules on this stack:
  - The **dashboard guest seam never applies to the API**: `dashboard.allow_guest`,
    `guest_access_token` and `guest_ip_allowlist` are web-surface relaxations
    (AUTH-2–5) and are not honored on `audit-trail.api.*` routes. An API caller
    is always an authenticated principal of the host's `auth` guard/token stack.
  - The API group carries **no `web` middleware**, therefore no session and no
    CSRF; every operation is a safe GET (read-only by construction, §1.1), so
    CSRF is structurally impossible rather than mitigated.
- Permission checks reuse the **same `AuditGate` seam** as the web routes
  (AT-014): "gate only when defined", `permissions.enabled = false` permits
  every authenticated caller, a registered ability's verdict is authoritative.
  One decision path for web and API is the primary drift control (ticket
  risk 1); the API may never grow its own permission vocabulary.

#### 1.3 Response envelope

JSON:API-style, uniform for every operation:

```json
{ "data": …, "meta": { … }, "links": { … } }
```

- `data` is a single **audit resource object** (detail) or an **array of audit
  resource objects** (list, model history, user activity). Never null — a
  missing record is a 404 error document (§1.5), not `data: null`.
- `meta` on paginated reads: `current_page`, `per_page`, `total`, `last_page`,
  `from`, `to` (the `LengthAwarePaginator` facts `AuditLogQuery::paginate()`
  already produces); plus `tenant_id` when isolation is enabled (§2.4) so a
  client can verify which scope it read.
- `links` on paginated reads: `self`, `first`, `last`, `prev`, `next`
  (nullable). Detail payloads carry `links.self` only.
- Export JSON keeps its **frozen AT-025 document shape** (`{meta, data[]}` with
  the export meta keys `generated_at`, `format`, `filters`, `total_matching`,
  `exported`, `max_rows`, `truncated`) — it is a file artifact, not a
  paginated resource, and re-shaping it would break the accepted export
  contract. The envelope difference is intentional and documented here.

#### 1.4 Audit resource shape (the `AuditResource` of PC-001 §5.1/§7)

One resource schema for all four JSON operations, serialized **exclusively
through the `Audit` presentation methods** (`rawJson()` / `displayOldValues()`
/ `displayNewValues()` / `displayMetadata()` — PC-001 §3), so exclusion
(SEC-2), hidden-field removal (FR-30) and masking (FR-31/SEC-3/AT-022) are
literally the same pass the web views and the export take. Contract rules:

- Fields: `id`, `entry_uuid`, `event`, `auditable_type`, `auditable_id`,
  `user_id`, `user_type`, `user_name`, `user_email`, `guard`, `source`,
  `method`, `url`, `ip_address`, `user_agent`, `request_id`, `changed_fields`,
  `old_values`, `new_values`, `metadata`, `tenant_id`, `created_at`. This is
  `ExportAuditLogs::COLUMNS` plus `tenant_id` (which joins the wire with this
  release — §2.6). `checksum` stays **absent** from every API payload: the
  column is an unwritten v1.0 seam (SEC-8 future), and exposing an
  always-null integrity field would advertise tamper evidence that does not
  exist (the AT-025 precedent).
- `created_at` serializes as **ISO-8601 UTC** (`YYYY-MM-DDTHH:mm:ssZ`) on API
  reads: a machine client must not depend on the host's display timezone or
  Laravel's model date format. The export artifact keeps its frozen canonical
  `Y-m-d H:i:s` shape (AT-025 determinism decision) — the two shapes are
  deliberately different and each is frozen where it is.
- The AC5 hidden-override (`$allowHiddenOverride = true`, masked reveal) has
  **no API surface**: it is an interactive, per-view authorization affordance
  and the JSON API always renders the default (hidden-removed) path.
- Value masking is identical to the web: masked fields arrive pre-masked
  (fixed-width generic, email/phone/card shapes — AT-022); the API never
  exposes a "reveal" parameter.

#### 1.5 Error contract

Laravel-native JSON error shapes (no invented envelope), so web and API
clients see one error vocabulary:

| Status | When | Body |
| --- | --- | --- |
| 401 | Unauthenticated on any API route (`auth` middleware) | `{"message": "Unauthenticated."}` |
| 403 | `AuditGate` denies the mapped ability, or tenant scope cannot be resolved for the caller (§2.4) | `{"message": "This action is unauthorized."}` |
| 404 | Unknown numeric `{id}`, unresolvable/non-audited `{type}`, or a record outside the caller's tenant scope (§2.4) | `{"message": "No query results for model […]"}`-style generic; never echoes the supplied `{type}` value |
| 422 | Validation failure (filter/sort/pagination/format) | `{"message": …, "errors": {"<field>": ["…"]}}` — field keys are exactly the `AuditListRequest` vocabulary |
| 500 | Unhandled failure; audit-read failures never leak stack detail outside host debug config | `{"message": "Server Error"}` |

Rules: a tenant-isolated miss is a **404, never a 403** (existence of another
tenant's record is not disclosed — same non-leak posture as the `{type}`
resolution); validation messages are the AT-013 ones verbatim (one vocabulary);
error bodies never contain audit payload values, tokens or secrets (safeguard).

#### 1.6 Pagination, filter parity, sorting

- Query parameter vocabulary is **exactly** `AuditListRequest` +
  `AuditLogQuery::schema()`: `search`, `date_from`, `date_to`, `user_id`,
  `model`, `events[]`, `ip`, `url`, `field`, `source`, `guard`, `sort`,
  `page`, `per_page`. The API implementation ticket consumes the same
  FormRequest (JSON-transport validation included), so filter parity is
  structural, not a re-typed list (EXP-2 precedent). `source` accepts the
  closed six-value vocabulary the shared FormRequest already allows —
  `web|console|queue|api|http|system` — translated by `SOURCE_ALIASES`
  (AT-013): `web`/`api`/`http` all resolve to stored `http`, and
  `console`/`queue`/`system` resolve to themselves. The UI-3 select only
  *offers* four (web/console/queue/api), but because the API reuses the same
  validator it also accepts the raw `http`/`system` values, so system rows are
  filterable on the API exactly as they are programmatically on the web seam.
- `sort` allowlist is the UI-4 set (`newest`, `oldest`, `user`, `model`,
  `event`), default `newest`, with the same deterministic `id` tiebreaker.
- Pagination bounds: default `per_page` is **`api.pagination_limit` (50,
  §12.9)** — not the dashboard's 25; the hard ceiling is
  `min(api.pagination_limit, AuditLogQuery::MAX_PER_PAGE)` so the API cap can
  be lowered by config but never raised above the frozen query-seam constant.
  Out-of-range `page` clamps (empty-but-successful last page), matching
  `AuditLogQuery::paginate()` — no error, no drift.
- Model history and user activity accept the same filter/sort/pagination
  parameters **minus** the identity parameters they already carry in the path
  (`model`+`user_id` on `/model/{type}/{id}`; `user_id`+`guard` semantics on
  `/user/{type}/{id}`, where `guard` remains an accepted narrowing filter
  exactly as on the web route, AT-028).

#### 1.7 Export over the API

`GET /export` reuses `Actions\ExportAuditLogs` unchanged (AT-025 seam): same
`format` parameter (`csv|json`, intersected with `export.formats`), same
current-filter predicate (all §1.6 parameters accepted), same streaming
response, same `X-Audit-Export-Format|Rows|Truncated` headers, same
`export.max_rows` clamp to `HARD_MAX_ROWS`, same privacy floor
(`Audit::rawJson()` per row). API-specific decisions:

- `export.enabled` gates the API route exactly like the web route (registered
  at boot only while on; re-checked at request time).
- `Content-Disposition` keeps the deterministic package filename shape; an API
  client that wants a different name renames locally (no client-chosen
  filenames — header-injection floor from AT-025).
- Once tenant isolation ships (§2), the export predicate is tenant-scoped like
  every read, and `tenant_id` joins `ExportAuditLogs::COLUMNS` in the
  implementation ticket (the "unwritten seam" note in AT-025 is discharged by
  §2.6 of this ADR).

#### 1.8 Versioning

- **No version segment in v1.2.** The contract surface is `api.prefix` itself;
  §12.9 pre-names the default `api/audit-trail` and this ADR does not invent a
  `/v1` the spec never named.
- Compatibility is governed by ADR-0002 §6: new endpoints, new optional
  parameters and new additive resource fields are **minors**; removing or
  renaming a field, path, parameter or changing a shape is **major-only**.
- If a breaking revision is ever required, the mechanism is a *second prefix*
  (`api/v2/audit-trail` via `api.prefix`, or a parallel key decided then) with
  the v1.2 contract deprecated per the ADR-0002 §6 flow (`@deprecated` +
  `UPGRADE.md`, removal only at the next major). URL-based versioning is the
  only sanctioned mechanism; header/content-type versioning is rejected
  (invisible to route inventories, untestable against the frozen route table).

### 2. Tenant-isolation contract (§18.11, §13.1 `tenant_id`, §22.3)

Tenancy is **optional and off by default**; nothing in this section changes
behavior for single-tenant hosts. The design goal is one isolation rule every
read path (web list/detail/diff/history/activity, export, API) inherits, so no
surface can forget the predicate (ticket goal).

#### 2.1 Configuration surface (new `audit-trail.tenant.*` block)

| Key | Type | Default | Semantics |
| --- | --- | --- | --- |
| `tenant.enabled` | boolean | `false` | Master switch. Off = no capture resolution, no read scoping, `tenant_id` stays a plain nullable column (v1.0/1.1 behavior verbatim). |
| `tenant.resolver` | string\|null | `null` | FQCN of a `Contracts\TenantResolver` implementation, container-bound when set (the `user.resolver` precedent, §12.4). |
| `tenant.column` | string | `tenant_id` | The §13.1 column name; configurable only for hosts that renamed semantics, never for adding columns. |
| `tenant.include_null` | boolean | `false` | When isolation is on, whether null-tenant rows are visible to a tenant-scoped reader (§2.5). Owner-confirmed default: hidden. |

New config keys follow the ADR-0002 §6 rule (config keys and semantics are
public surface): additive minor, documented in `docs/configuration.md` by the
implementation ticket, and `ConfigPublishingTest`'s `SPEC_DEFAULTS` drift guard
must learn them then (housekeeping, not part of this docs-only ticket).

#### 2.2 Capture-side resolver contract and precedence (owner-confirmed)

```php
namespace Hashox\AuditTrail\Contracts;

interface TenantResolver
{
    /**
     * The tenant identifier for the current execution context, or null when
     * there is none. Read-only: must never trigger authentication, database
     * writes, or side effects (the UserResolver::resolve() rules, PC-001 §2.2).
     */
    public function resolve(): int|string|null;
}
```

Precedence at write time (inside the `AuditManager::log()` pipeline,
`BuildAuditPayload`):

1. **Explicit caller context** `context['tenant_id']` — preserves the shipped
   PC-001 §2.1 passthrough contract verbatim; a host that passes a tenant
   always gets it stored.
2. **`tenant.resolver`** (when configured and returning non-null) — the
   host-central rule for everything that does not pass context (observers,
   queue jobs, console).
3. **Subject model attribute** — the audited model's own `tenant_id` attribute
   when it has one (common in tenant-scoped schemas); read via
   `getAttribute()`, never a magic-property side effect.
4. **null** — no tenant is a valid, stored value (§2.5 decides its exposure).

A resolver that throws is handled by the **ADR-0003 failure semantics**, not a
new mechanism: in `report` mode the audit write proceeds with `tenant_id`
null-resolved-attempt reported through the standard failure report; in
`strict` mode (sync only) it surfaces as `AuditWriteException`. Tenancy never
gets its own failure mode. Resolution happens **at capture time and is stored
on the row** — read paths filter the stored column and never re-resolve the
tenant of historical events (a row's tenant is a fact about the write, not
about the reader).

#### 2.3 Read-side isolation rule (the one rule)

When `tenant.enabled` is true, **every** package read path composes the same
predicate on the `AuditLogQuery` seam — a new `forTenant()` scope applied by
the query factory shared by web controllers, export and API (the AT-013
single-seam design; explicitly **not** an Eloquent global scope, so host code,
console commands and the privacy commands of AT-029 keep their documented
cross-cutting behavior and the scoping stays visible in one class):

```
WHERE tenant_id = :currentTenant
  [OR tenant_id IS NULL]        -- only when tenant.include_null = true
```

- The current tenant for a **request** is resolved by the same §2.2 chain
  (resolver first for reads — request context passthrough is a write-path
  affordance only). The current tenant for **console/queue** reads (prune
  scheduling etc.) is the resolver's answer in that process, or null.
- A `tenant_id` **client-supplied filter parameter does not exist** in v1.2,
  on any surface: the UI-3/API filter vocabulary (§1.6) is closed and does not
  gain a tenant key. Cross-tenant reading (a super-admin console) is a
  reserved future ability-gated feature; until it ships, the only way to read
  another tenant's rows is to disable `tenant.enabled` — an explicit host
  configuration act, never a request parameter. This closes the ticket's
  tabletop scenario by construction: tenant A requesting tenant B's list,
  detail, history or export **cannot express the request**; B's `{id}` under
  A's scope is a 404 (§1.5), B's export silently scopes to A.
- Isolation composes with every existing filter/sort/search (same builder,
  ANDed — the `forRecord()`/`forUser()` precedent), so a tenant-scoped user
  activity page can never merge identities across tenants, and the
  case-sensitivity caveat of AT-028 applies unchanged (tenant values compare
  as stored strings; hosts must store them consistently).

#### 2.4 Tenant denial behavior

- Caller has a resolvable tenant → scoped reads as §2.3; misses are 404.
- Caller's tenant resolves to **null while isolation is enabled** (a
  misconfigured resolver, an untenantable principal): package reads return
  **403** on API routes and deny on web routes (the `AuditGate` deny path),
  rather than silently showing null-tenant rows only. Rationale: a
  tenant-scoped deployment that suddenly serves an unscoped-looking empty/partial
  view is the ambiguity the ticket names; failing closed with a distinct
  status is diagnosable. `tenant.include_null` does not rescue a null-scope
  caller — it widens what a *tenant-scoped* caller sees, not who gets in.
- Hosts without tenancy leave `tenant.enabled = false` and none of this
  applies (fail-open by configuration, fail-closed by behavior once enabled —
  the ADR-0003 posture mirrored).

#### 2.5 Null-tenant rows and system events (owner-confirmed)

- With isolation **off**: null rows behave exactly as in v1.1 (visible
  everywhere; the column is inert).
- With isolation **on**: `tenant_id = NULL` rows — legacy data written before
  enablement, console/queue/system events with no tenant context, and any
  capture where the §2.2 chain ended at null — are **excluded by default**
  from every tenant-scoped read. `tenant.include_null = true` re-admits them
  to all tenant-scoped readers (the documented choice for hosts that want
  shared system events visible inside each tenant's history). There is no
  per-tenant or per-route null knob in v1.2; the ability-gated variant stays
  rejected-for-now (new permission key with no spec basis).
- System/console events that must be attributable to one tenant should be
  written with explicit context (`logCustom()` / `log()` `tenant_id`) — the
  capture path of §2.2 is the sanctioned attribution mechanism; the package
  never guesses a tenant for a system event.

#### 2.6 Migration and backfill handling (ADR-0002 §5 rules applied)

- **No column migration is needed**: `tenant_id` is in the frozen §13.1 base
  stub (all columns created up front — ADR-0002 §3 additive-schema row). The
  v1.0 note "tenant_id is a plain nullable column" (docs/installation.md)
  remains true; v1.2 adds *behavior*, not schema.
- **One additive runtime migration** ships with the implementation ticket,
  following the frozen `{ts}_add_{concept}_to_audit_logs_table.php` contract
  (table from `config('audit-trail.table_name')`, `Schema::hasTable` /
  `hasColumn` / `hasIndex` guards, symmetrical guarded `down()`,
  `migrations.load = false` respected): concept slug **`tenant_index`**, adding
  the §13.2 optional `tenant_id` index — guarded no-op when the index already
  exists (hosts that added their own per docs/installation.md §notes) and
  driver-safe per ADR-0001 §2. The `entry_uuid` runtime migration is the
  shipped precedent.
- **Backfill is the application owner's job** (PRIV-2 ownership posture):
  existing null rows are legacy/system data, and the package cannot know which
  tenant a historical row belonged to. Documented guidance: enable
  `tenant.include_null` for continuity, or backfill from the owner's own
  tenant-scoped tables, then disable it. No package command is added in v1.2.
- **Export column**: `tenant_id` is appended to `ExportAuditLogs::COLUMNS` in
  the implementation ticket (additive, documented here to discharge the
  AT-025 "deliberately absent" note); CSV/JSON rows then carry it like any
  other §13.1 column.

#### 2.7 Interaction with retention and privacy commands

`audit-trail:prune` and `audit-trail:anonymize` (AT-029) stay
**tenant-agnostic** in v1.2 — they are owner-operated compliance tools acting
on the whole table, and silently scoping them to the invoking shell's resolved
tenant would break the PRIV-3 contract. Tenant-scoped prune/anonymize options
are a reserved additive minor (`--tenant=`), recorded as a bounded follow-up.

## Consequences

- The v1.2 API and tenant implementation tickets become mechanical: routes,
  controllers, `AuditResource`, the `forTenant()` scope, `TenantResolver`
  binding and the `add_tenant_index` migration all have frozen shapes here and
  in the OpenAPI companion; the four frozen route-inventory guard tests only
  widen when `api.enabled` routes actually register (implementation ticket
  housekeeping, invisible while the default stays false).
- Web/API drift is structurally controlled: one FormRequest vocabulary, one
  `AuditGate` seam, one `AuditLogQuery` seam, one presentation-method
  serializer path; the only sanctioned divergences (envelope vs Blade, export
  document shape, timestamp formats) are enumerated in §1.3–§1.4.
- Null-tenant exposure has one answer everywhere (hidden by default, opt-in
  key), and cross-tenant reads are inexpressible as requests — both ticket
  risks closed by contract rather than by vigilance.
- Cost: hosts with legitimate cross-tenant auditor roles must keep
  `tenant.enabled = false` (or await the reserved ability-gated minor); the
  API stays read-only, so custom dashboards cannot restore/delete through it.

## Bounded decisions recorded (spec silence)

| Question | Decision | Reversibility |
| --- | --- | --- |
| Collection root path | `/logs` under `api.prefix` | minor (rename = major once shipped; chosen pre-implementation, free now) |
| Separate diff operation | None; detail payload carries old/new/changed_fields | additive minor if ever needed |
| Envelope | `{data, meta, links}` JSON:API-style; export keeps AT-025 shape | additive meta/links keys = minor |
| Error shapes | Laravel-native 401/403/404/422/500 bodies | frozen (host clients depend on them) |
| API timestamp format | ISO-8601 UTC on reads; export keeps `Y-m-d H:i:s` | major to change either |
| Versioning | No segment; prefix-based second version if ever breaking | additive minor to introduce |
| `checksum` on the wire | Absent until SEC-8 ships | additive minor |
| `entry_uuid` as lookup key | Payload field only in v1.2 | additive minor (`GET /logs/uuid/{uuid}`) |
| Tenant precedence | context > resolver > model attribute > null (owner-confirmed) | major (stored-data semantics) |
| Null-tenant visibility | Hidden under isolation; `tenant.include_null` opt-in (owner-confirmed) | behavior flag already provided |
| Null-scope caller | 403/deny while isolation on | config-recoverable (disable tenancy) |
| Cross-tenant filter param | Does not exist in v1.2; reserved ability-gated minor | additive minor |
| Tenant index | Package-owned additive runtime migration, slug `tenant_index` | frozen slug per ADR-0002 §5 |
| Backfill | Owner responsibility; no package command | additive minor (`--tenant=` options) |
| API guest access | Never; dashboard guest keys are web-only | frozen (SEC-1/SEC-6 posture) |

## Verification log (for AT-031 QA)

- **AC1** (request/response schemas for all five endpoints): companion
  `docs/api/audit-trail.openapi.yaml` — five operations, each with parameter
  schemas, envelope, resource and error responses. ✔
- **AC2** (pagination, filter parity, errors, versioning explicit): §1.3,
  §1.5, §1.6, §1.8; parity is by consumption of `AuditListRequest` /
  `AuditLogQuery::schema()`, enumerated parameter-by-parameter in the OpenAPI
  file. ✔
- **AC3** (disabled by default, configurable prefix + auth/api middleware):
  §1.2, honoring the §12.9 pre-named keys verbatim (defaults `false`,
  `api/audit-trail`, `['auth','api']`, `50`). ✔
- **AC4** (permission/masking/tenant denial per endpoint): §1.1 ability column,
  §1.4 masking rules, §1.5 + §2.4 denial shapes (403 vs 404 split). ✔
- **AC5** (resolver precedence, system events, null tenants, migrations):
  §2.2 (owner-confirmed chain), §2.5 (system/console attribution), §2.5
  (null default + opt-in), §2.6 (no column migration; guarded additive
  `tenant_index` runtime migration; owner backfill). ✔
- **Targeted QA — OpenAPI review against prerequisites:** walked operation by
  operation — list/detail/history/activity parameters are the AT-013
  `AuditListRequest::rules()` set verbatim (names, formats, bounds, sort
  allowlist, source alias vocabulary); ability mapping is the AT-014
  `AuditGate::ACTIONS` + §12.3 keys; export operation reuses the AT-025
  contract (formats, `rows` budget that only lowers the cap, `max_rows` clamp,
  truncation header, privacy floor) per docs/export.md; tenant scoping per §2
  composes on all five. Findings fixed in-place during review: (a) the `source`
  enum was corrected from the four UI-select options to the **six** values the
  shared `AuditListRequest` actually accepts (`web,console,queue,api,http,
  system`) — an initial draft under-scoped it and would have drifted from the
  reused validator; (b) the optional `rows` export parameter
  (`ExportAuditController` reads it; `resolveLimit` lets it only lower the
  ceiling) was added for parity; (c) `guard` retained as an accepted filter on
  user-activity (AT-028 parity); (d) export 422 documented for a
  disabled/unknown format. ✔ (document walkthrough; the executable check is the
  implementation ticket's route + contract test suite)
- **Tabletop — tenant A requesting tenant B resources** (recorded
  walkthrough, no implementation exists yet): A's session/token calls
  `GET /logs?search=<B record>`, `GET /logs/{b_id}`,
  `GET /model/{B_type}/{b_id}`, `GET /user/{B_type}/{b_id}`, `GET /export`
  with B's filters → every path composes `forTenant(A)` first (§2.3): the
  search and export return only A-scoped rows, both `{id}` reads 404 with the
  generic body (§1.5/§2.3 — no existence leak, no 403 oracle), history and
  activity are empty-or-404 within A's scope; no parameter in the closed
  vocabulary (§1.6) can express "tenant B"; with `tenant.include_null = true`
  A additionally sees null-tenant rows (documented, opt-in) but never B's.
  Verdict: the AC scenario is closed by contract. ✔ (walkthrough — not an
  executed check)
- **Checks not run:** no automated tests exist for an unimplemented contract;
  YAML well-formedness of the companion file was machine-checked (see
  handoff), but no OpenAPI validator was executed; no PHP/composer checks
  apply to a docs-only ticket.
- **Sources:** src.txt lines 1567–1589 (§12.9), 1595–1722 (§13.1/§13.2),
  1983–1993 (§18.8), 2014–2022 (§18.11), 2272–2282 (§22.3); ADR-0002 §3/§5/§6;
  PC-001 §2.1/§3/§5.1/§7; `AuditLogQuery`, `AuditListRequest`, `AuditGate`,
  `ExportAuditLogs`, `Audit`, `routes/web.php`, `config/audit-trail.php` as
  shipped at v1.1.
