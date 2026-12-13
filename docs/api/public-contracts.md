# Public Contracts Reference — hashox/laravel-audit-trail

- **Doc ID:** PC-001
- **Status:** Accepted (with ADR-0002)
- **Date:** 2026-11-24
- **Ticket:** AT-002
- **Authority:** this file is the single source of truth for the package public
  API. ADR-0002 defines the policy around it (migration rules, semver, reserved
  seams). Constraints from ADR-0001 apply: PHP `^8.3`, Laravel `^12.0 || ^13.0`.
- **Change rule:** any edit here that removes or alters a signature below is a
  **breaking change** (major only). Additive changes are minors. See ADR-0002 §6.

## 1. Package identity

| Item | Value |
| --- | --- |
| Composer | `hashox/laravel-audit-trail` |
| Root namespace | `Hashox\AuditTrail\` (PSR-4 `src/`) |
| Config file | `config/audit-trail.php` → runtime keys `audit-trail.*` |
| Service provider | `Hashox\AuditTrail\AuditTrailServiceProvider` (auto-discovered) |
| Default table | `audit_logs` (`audit-trail.table_name`) |
| Route name prefix | `audit-trail.` |

## 2. Core contracts (Public)

All interfaces live in `Hashox\AuditTrail\Contracts` and are container-resolvable
by interface type. Signatures use strict types; `Audit` is the Eloquent model
`Hashox\AuditTrail\Models\Audit`.

### 2.1 AuditManager

```php
namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;

interface AuditManager
{
    /**
     * Write one audit entry from event data. Returns null when the write is
     * skipped (package disabled, model/event excluded, or empty change set).
     */
    public function log(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],   // keys: ip, user_agent, url, method, source, guard, request_id, tenant_id, metadata, user
    ): ?Audit;

    /**
     * Manual/custom action logging (§18.17, FR-6, AT-020). `old`, `new` and
     * `metadata` travel as context keys. The subject must be a persisted
     * Eloquent model (§13.1 makes auditable_type + auditable_id required);
     * invalid names/shapes/subjects throw InvalidArgumentException first.
     */
    public function logCustom(string $event, array $context = [], Model|string|null $subject = null): ?Audit;

    /**
     * Custom write seam (AT-020, additive minor): the SAME pipeline as log()
     * with only the AT-009 registration gate bypassed. logCustom() validates
     * through Actions\RecordCustomAudit and lands here.
     */
    public function recordCustom(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit;

    /**
     * Run $callback with auditing suspended for the current process;
     * returns the callback result.
     */
    public function disabled(callable $callback): mixed;

    public function storage(): AuditStorage;

    public function userResolver(): UserResolver;
}
```

Semantics binding on all methods:
- Sensitive-field exclusion (SEC-2 defaults) and masking (FR-31/SEC-3) are
  applied **inside** the manager before storage; callers may pass raw diffs.
- No secret value may ever appear in returned `Audit`, thrown exception
  messages, or logs (safeguard; enforced by TEST-4).
- When `queue.enabled` is true the write is dispatched internally
  (`Jobs\StoreAuditLog`, AT-021 — idempotent via capture-time `entry_uuid`,
  after-commit, ADR-0003 §3/§5); when `queue.batch.enabled` is also true the
  same snapshots are buffered and dispatched as `Jobs\StoreAuditLogBatch`
  groups (AT-038, FR-34 batch option) with each item keeping its own event
  time, actor, context and `entry_uuid`. `log()` returns the hydrated-but-unsaved
  `Audit` **only in sync mode** and `null` in queued mode (tested behavior,
  `tests/Feature/QueuedAuditLoggingTest.php`; see `docs/operations/queue-logging.md`).
- Context keys consumers may pass (AT-011, additive): `user` is a sub-array
  `{id, type, name?, email?}`; `metadata` carries the process overflow keys
  `actor_label`, `console_command`, `queue_job`, `system_user` (§13.1 has no
  dedicated columns; ADR-0002 §5 additive rule 2). Package-side resolution
  honors the §12.4/AT-011 toggles: a disabled `user.store_*` key is stripped
  from resolved **and** caller-supplied context alike, `url` query values
  matching the SEC-2 floor or the token/session floor (`token`, `code`,
  `state`, `signature`, `password`, `*_token`, `*_secret`) or
  `user.url_redact_query_keys` are replaced with `***`, and no HTTP data is
  produced outside a real in-flight request.

### 2.2 UserResolver + AuditUser

```php
namespace Hashox\AuditTrail\Contracts;

interface UserResolver
{
    /**
     * Current actor, or null for guest/system (FR-15/FR-16).
     * Fields beyond id/type are populated only when enabled by
     * config user.enabled / user.display_fields. Implementations must be
     * read-only: never trigger authentication side effects, never invent
     * a user record for guest/system actors (AT-011).
     */
    public function resolve(): ?AuditUser;
}

namespace Hashox\AuditTrail\Data;

final readonly class AuditUser
{
    public function __construct(
        public int|string $id,
        public string $type,          // morph class name
        public ?string $name = null,  // null unless display tracking enabled
        public ?string $email = null, // subject to masking rules
        public ?string $guard = null, // AT-011 additive: guard that held the user
    ) {}
}
```

Default implementation: `Resolvers\GuardUserResolver` — walks
`audit-trail.user.guards` (array, §12.4; the earlier singular `user.guard`
drift is superseded) in configured order and returns the first match, so the
same numeric id under two guards stays distinguishable via `type` + `guard`.
`audit-trail.user.model` additionally restricts accepted actor classes.
Override via `user.resolver` config (§12 pre-named key). Custom
implementations must return the DTO or null — never a Model.

### 2.3 AuditStorage

```php
namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;

interface AuditStorage
{
    public function write(Audit $audit): void;

    /** @param iterable<Audit> $audits */
    public function writeMany(iterable $audits): void;

    /** PRIV-3: hard delete of a user's entries. Returns rows removed. */
    public function deleteByUser(int|string $userId, ?string $userType = null): int;

    /** PRIV-3: null/mask identity columns, keep events. Returns rows updated. */
    public function anonymizeByUser(int|string $userId, ?string $userType = null): int;
}
```

v1.0 registers exactly one driver: `Storage\DatabaseStorage` (FR-32/33). Driver
selection: `audit-trail.storage.driver`, extension via
`StorageManager::extend(string $name, Closure $factory): void` (Public).

### 2.4 AuditRestorer (reserved seam, Public in v1.0)

```php
namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;

interface AuditRestorer
{
    /**
     * Restore $subject from $audit's old_values. Empty $fields = all
     * restorable fields; a list restricts the write (§18.3-ready).
     * Returns the updated model, or null when nothing was restorable.
     * MUST throw Hashox\AuditTrail\Exceptions\RestoreException (not Audit
     * exceptions) on integrity/authorization failure.
     */
    public function restore(Audit $audit, array $fields = []): ?Model;
}
```

Gated by `restore.enabled` config; authorization is checked by the caller
(controller) **and** re-checked in the service (SEC-4 defense in depth).

As shipped, this reserved interface is still unimplemented: restore lives behind the
`@internal` `src/Actions/RestoreAuditVersion.php` seam (AT-023 all-field, AT-036
selected-field), so the observable surface is the `restore.*` config keys, the
`audit-trail.restore` route/permission and the recorded `restored` entry — not a
contract a host can bind. The owner decision of 2026-12-12 added one more shape on
that same seam and the same switch: a `deleted` entry whose subject uses
`SoftDeletes` is offered an **un-delete** (clear the trash timestamp, rewrite no
captured value, refuse a hard-deleted row and a `created` entry); `$fields` is
refused there because an un-delete writes no field. See `docs/security.md` §5 for the
guard ladder and `docs/dashboard-and-theming.md` §1 for the two controls that reach
it. A same-day owner amendment ("Undo = revert to previous values") changed the
`updated` shape from replaying the entry's `new_values` to **undoing** it: the target
is the pre-change `old_values`, offered only while the row still holds the
post-change `new_values` baseline (409 otherwise), and a field is restorable only when
captured on both sides and allowed by SEC-2/AT-036. The `restore.*` config keys, the
`audit-trail.restore` route/permission and the recorded `restored` entry remain the
whole observable surface — no new public contract, no schema change.

### 2.5 AuditExporter (reserved seam, Public in v1.0)

```php
namespace Hashox\AuditTrail\Contracts;

use Illuminate\Support\Collection;

interface AuditExporter
{
    public function supports(string $format): bool;   // 'csv' | 'xlsx' in v1.0

    /**
     * @param Collection<int, Audit> $rows  already limited by export.max_rows (PERF-6)
     * @return string  serialized payload (paths/temp files handled by caller)
     */
    public function export(Collection $rows, array $options = []): string;
}
```

Masked/hidden fields (FR-30/31) remain masked in exports; exporters receive
model instances whose attribute visibility the package enforces.

**Status note (AT-025, v1.1).** The shipped CSV/JSON export does **not** bind this
interface: `export(Collection $rows)` hands the caller the whole capped result
set, which conflicts with PERF-6's bounded-memory requirement. The feature lives
behind the internal `src/Actions/ExportAuditLogs.php` seam (streaming, chunked
reads) and its observable surface is the §12.8 `export.*` keys, the column list
and the download headers — see `docs/export.md`. Adopting a format-plugin
contract remains a later decision; nothing here implements `xlsx`.

## 3. Model and table data contract (Public)

`Hashox\AuditTrail\Models\Audit` — columns are the §13.1 set, frozen names:

```
id bigIncrements; user_id nullable; user_type nullable string;
user_name nullable string; user_email nullable string;
auditable_type string; auditable_id string;      // string: UUID-safe (§13.1)
event string; old_values json nullable; new_values json nullable;
changed_fields json nullable; ip_address nullable string;
user_agent nullable text; url nullable string; method nullable string;
source nullable string; request_id nullable string; guard nullable string;
tenant_id nullable string; metadata json nullable; checksum nullable string;
created_at timestamp nullable                            // §13.1: no updated_at
```

- `$fillable = []`-equivalent: model is **write-once** via internal
  `newFromEvent()` factory only; no public setters for event data (SEC-5).
- `casts()`: all `json` columns cast to `array`.
- Indexes per §13.2 shipped in the base migration.
- Presentation (AT-010, additive): `displayOldValues()`,
  `displayNewValues()`, `displayMetadata()`, `diffView()`,
  `changedFieldsView()`, `rawJson()` — each takes
  `$allowHiddenOverride = false`; the default path removes hidden fields
  from every surface (FR-30, AC3), the override path renders them masked
  only (AC5) and can never emit SEC-2 excluded values. Dashboard views and
  `AuditResource` must render through these methods; raw columns stay for
  in-package seams only.

## 4. Trait and registration (DX-5, Public)

```php
namespace Hashox\AuditTrail\Concerns;

trait Auditable
{
    // Public API of the trait (everything else @internal):
    public function audits(): \Illuminate\Database\Eloquent\Relations\MorphMany;
    public function initializeAuditable(): void;   // boots observer
    public function disableAuditing(): static;
    public function enableAuditing(): static;
    public function isAuditingEnabled(): bool;     // additive minor (AT-009)
    public function auditableEvents(): array;      // default: config ∩ model overrides
    public function auditableExcept(): array;      // merged with SEC-2 global list
    public function auditableOnly(): array;        // include narrowing (FR-28; additive minor, AT-010)
}
```

Usage: `class Product extends Model { use Auditable; }`.
Config alternative: `'models' => [Product::class => ['events' => [...], 'except' => [...]]]`.
The literal §12.5 list shape (`'models' => [Product::class, ...]`) is accepted
too and simply inherits the global `events` / `exclude_fields` defaults.
Both → trait wins; observer dedupe guard guarantees one entry per event
(ADR-0002 §7).

Registration semantics, fixed with AT-009 (one shared seam, internal
`Support\AuditableRegistry`, single package observer under `src/Observers/*`):

- Attachment happens once per model class **and** event, whichever path
  registers first, so trait + config together cannot double listeners or rows.
- Dedupe state lives against the live event dispatcher, so a host application
  that already attached the package observer is not registered a second time.
- Only events the observer implements are attached; `trashed`/`restored` join
  with the soft-delete ticket (`track_soft_deletes`).
- `enabled = false` prevents both attachment and capture (§12.1, re-checked
  per event for runtime flips).
- `auditableEvents()` returning `[]` means "inherit configuration"; a non-empty
  list overrides `events` and `models.<class>.events`.
- `auditableExcept()` is merged over `exclude_fields` (SEC-2) and the per-model
  `except` list; the merge is resolved at registration and consumed by capture.
- A `models` entry naming a missing class or a non-Eloquent class fails fast
  (`InvalidArgumentException`) instead of silently leaving a model unaudited.

## 5. Routing, controllers, components, menu (Public)

### 5.1 Routes (web, §11.1–11.6)

| Name | URI (default prefix `audit-trail`) | Controller action | v1.0 status |
| --- | --- | --- | --- |
| `audit-trail.index` | `/` | `AuditLogController@index` | **MVP — registered (AT-015)** |
| `audit-trail.filters` | `/filters` (`POST` only) | `AuditLogController@storeFilters` | **Landed — registered unconditionally with `index` (owner decision 2026-12-12, ADR-0004 addendum item 5)** |
| `audit-trail.show` | `/{audit}` (numeric) | `AuditLogController@show` | **MVP — registered (AT-015)** |
| `audit-trail.diff` | `/{audit}/diff` (numeric) | `AuditLogController@diff` | **MVP — registered (AT-015)** |
| `audit-trail.export` | `/export` | `ExportAuditController` (invokable) | **Landed — registered while `export.enabled` (§12.8 default true, AT-025)** |
| `audit-trail.model-history` | `/model/{type}/{id}` (`?view=timeline` opts into the chronological mode) | `ModelHistoryController@modelHistory` | **Landed — registered unconditionally (AT-027, §22.2); timeline view mode added in v1.2 (AT-034)** |
| `audit-trail.user-activity` | `/user/{type}/{id}` | `UserActivityController@userActivity` | **Landed — registered unconditionally (AT-028, §22.2)** |
| `audit-trail.analytics` | `/analytics` | `AnalyticsController@analytics` | **Landed — registered only while `analytics.enabled` (§12.8-style switch, default false, AT-040 v2.0); the action re-checks the switch at request time** |

Config: `route_prefix`, `route_domain`, `route_middleware`, `route_name_prefix`,
`register_routes` (all pre-named per §11/§12; canonical nested form
`dashboard.path`/`dashboard.domain`/`dashboard.middleware`, the flat `route_*`
keys are read-only aliases — config/audit-trail.php §12.2 note). Controllers live
at `Hashox\AuditTrail\Http\Controllers\*` and are public for §11.7 method 3 reuse;
the v1.0 MVP concrete class is `AuditLogController`.

**Filter apply route (Public).** `audit-trail.filters` is the POST target of both
themes' dashboard filter forms. It shares `index`'s authorization seam
(`audit-trail.authorize:view`), is validated by the same `AuditListRequest`, persists
the narrowed `AuditListRequest::STATE_KEYS` state in the session under
`audit-trail:list-state`, and answers with a `RedirectResponse` to the clean index URL
(PRG) — filter parameters never enter the address bar. A body carrying
`at_action=clear` resets the state; `at_clear_search=1` drops only the search term.
`index` reads that session state and lets explicit query parameters override it (and
sync back), so shared filtered links keep working. Hosts reusing the actions directly
(§11.7 method 3) must mount the `web` group's CSRF protection, exactly as for the
restore POST. See ADR-0004 addendum item 5 for the rationale and the accepted
trade-offs.

The transport is chosen **per visitor**: a guest under the PERM-5/SEC-6 read-only
floor (`read_only_for_guest`, which makes `ValidateGuestAccess` 403 every non-safe
method) is served a `method="get"` form aimed at the index URL instead, because they
may hold no written state — the session included — so the query string is their only
transport. `index()` exposes that decision to the views as `filterMethod`
(`post`|`get`) and `filterCarry` (the non-filter parameters the visitor arrived with,
rendered as hidden inputs so a submit does not drop the guest's own query-presented
`access_token`). Both are Internal view data, not a contract, and both default to the
POST transport when absent, so a host rendering the view directly is unaffected. A
header-presented token is never reflected into markup.

AT-015 (v1.0 MVP, §22.1) registers **only** `index`, `show` and `diff`, in one
group gated by `enabled` AND `dashboard.enabled` AND `register_routes` (§11.6).
The group carries the configured prefix, optional domain, effective middleware
(§11.4 list plus the `audit-trail.guest` seam) and the `route_name_prefix`;
`show`/`diff` are `whereNumber('audit')`-constrained so a future static segment
under the prefix can never collide with the parameter route. Each route enforces
its §12.3 permission through the `audit-trail.authorize:{view|view_detail}` alias
(SEC-4); missing records 404 via implicit model binding. With
`register_routes = false` no package route is registered and the host reuses the
Public controller/actions itself (§11.7 method 3, AC3). Export landed in v1.1
(AT-025) and restore in AT-023, each registered only while its own switch was on
at boot and re-checked at request time. Model history landed in v1.1 (AT-027) and
registers unconditionally like `index`/`show`/`diff` — DP-4 is a `view`-gated read
of the same data scoped to one record, not a switch-bound feature; its `{type}`
segment resolves only to an audited Eloquent class (config `models` map, the
`Auditable` trait, or an attached observer) and any other value 404s generically
without echoing the supplied name, while `{id}` stays unconstrained (a key may be a
UUID). User activity landed in v1.1 (AT-028) and likewise registers
unconditionally — DP-5 is a `view`-gated read of the same data scoped to one actor
identity, not a switch-bound feature. Its identity is the `{type}`+`{id}` pair
(a bare id would merge equal ids of different user models, AC1/AC2): `{type}`
resolves through `class_exists()`/the morph map to any Eloquent model — an actor
class need NOT be an audited subject (bounded decision, unlike model history) —
and any other value 404s generically; `{id}` is digit-constrained (the §13.1
unsigned big-int `user_id`), which also keeps the UI-8 `guest`/`system` label words
from ever resolving as an identity (AC5). An optional validated `guard` query
parameter narrows one identity's stream to a single authentication guard (FR-17).
Model history gained an opt-in **timeline view mode** in v1.2 (AT-034, §18.1,
§22.3): `?view=timeline` on the same `audit-trail.model-history` route renders the
record's entries chronologically, grouped by day, in both themes, and each theme's
table and timeline pages carry a Table | Timeline switch between the two. It is a
view *mode*, never a second route or a second permission — the same login +
`view` gate, `{type}` allow-list generic 404, record scope and tenant predicate
apply verbatim, and any other `view` value keeps the default table. While in
timeline mode `sort` is restricted to the two chronological keys (`newest`, the
default, and `oldest`): a non-date list ordering carries no chronological meaning,
so it degrades to `newest` instead of mislabeling the axis. Day groups are
computed once, server-side, in the same display timezone `AuditPresenter::format()`
renders (`default_timezone`, else `app.timezone`) and are page-scoped — a day
spanning a page boundary repeats its heading rather than the query loading the
whole history (bounded decision, PERF-1).
The §12.9 JSON API landed in v1.2 (AT-033); see §5.1.1.

### 5.1.1 API routes (§12.9, §18.8, AT-033; ADR-0005 §1)

The optional read-only JSON API registers only while `enabled` AND
`api.enabled` (default **false**) are both on — **independently** of
`register_routes` and `dashboard.enabled`, so a host may serve JSON without the
Blade dashboard. While `api.enabled` is false `routes/api.php` is never
included and the default-boot route inventory is unchanged (ADR-0005 §1.2).
When on, five GET operations mount under `api.prefix` (default
`api/audit-trail`) carrying `api.middleware` (default `['auth','api']` — no
`web`, no session, no CSRF, no guest seam) and the `audit-trail.api.` name
prefix:

| Name | URI (under `api.prefix`) | Controller action | Ability |
| --- | --- | --- | --- |
| `audit-trail.api.index` | `/logs` | `Api\AuditLogController@index` | `view` |
| `audit-trail.api.model-history` | `/model/{type}/{id}` | `Api\AuditLogController@modelHistory` | `view` |
| `audit-trail.api.user-activity` | `/user/{type}/{id}` | `Api\AuditLogController@userActivity` | `view` |
| `audit-trail.api.export` | `/export` (also gated by `export.enabled`) | `Api\AuditLogController@export` | `export` (or `view` when `export.permission_required` is false) |
| `audit-trail.api.show` | `/logs/{id}` (numeric) | `Api\AuditLogController@show` | `view_detail` |

Each route enforces its §12.3 ability through the same `audit-trail.authorize`
alias / `AuditGate` seam the dashboard uses, and every action re-checks
`api.enabled` at request time so a stale route cache cannot keep a disabled API
reachable. The operations reuse the web filter vocabulary, masking/hidden-field
policy and tenant isolation verbatim: a cross-tenant detail is a generic 404
(never an existence oracle) and a null readable scope is a 403. `{type}`
resolution and the digit-constrained `{id}` / `guest`/`system` guard rules are
shared with §5.1 through `Support\AuditTypeResolver`. List responses use the
`{data, meta, links}` envelope and `show` returns `{data, links}`; rows
serialize through `Http\Resources\AuditResource` — the frozen
`ExportAuditLogs::COLUMNS` set (no `checksum`) plus `tenant_id`, with
`created_at` rendered ISO-8601 UTC — and `export` keeps the AT-025 CSV/JSON
artifact byte-for-byte. `api.pagination_limit` (default 50) caps page size and
can never exceed the frozen query-seam ceiling (100). There is no diff
operation, no write operation and no tenant filter parameter (ADR-0005 §1).

### 5.1.2 API annotation routes (§18.12 comments, §18.13 tags, AT-044; v2.0)

The optional audit-comment/tag surface registers only while `enabled` AND
`api.enabled` AND `annotations.enabled` (default **false**) are all on, so it is
a strict subset of the §5.1.1 API group — with any switch off no annotation
route is included and the default-boot route inventory is unchanged. These are
the API's only non-GET operations; they are CSRF-safe because the group carries
no `web` middleware. `{id}` is numeric-constrained and the parent audit record
is tenant-gated in the controller before any annotation row is touched, so a
cross-tenant annotation attempt is one generic 404 (never an existence oracle)
and a null readable scope is a 403 — the §5.1.1 verdicts verbatim.

| Name | URI (under `api.prefix`) | Controller action | Ability |
| --- | --- | --- | --- |
| `audit-trail.api.comments.index` | `/logs/{id}/comments` (numeric) | `Api\AuditAnnotationController@listComments` | `view_detail` |
| `audit-trail.api.comments.store` | `/logs/{id}/comments` (numeric, POST) | `Api\AuditAnnotationController@storeComment` | `annotate` |
| `audit-trail.api.tags.index` | `/logs/{id}/tags` (numeric) | `Api\AuditAnnotationController@listTags` | `view_detail` |
| `audit-trail.api.tags.attach` | `/logs/{id}/tags` (numeric, POST) | `Api\AuditAnnotationController@attachTag` | `annotate` |
| `audit-trail.api.tags.detach` | `/logs/{id}/tags/{tag}` (numeric id, DELETE) | `Api\AuditAnnotationController@detachTag` | `annotate` |

Writes are gated by the new §12.3 `permissions.annotate` ability (default
`audit-trail.annotate`) through the same `audit-trail.authorize` / `AuditGate`
seam; reads reuse `view_detail`. Comment bodies are length-bounded by
`annotations.comments.max_length`, tags are restricted to the configurable
`annotations.tags.allowed` taxonomy (`Rule::in`, a value outside it is a 422)
with a per-record `annotations.tags.max_per_audit` cap; attach is idempotent
(the unique `(audit_id, tag)` arbiter). Bodies and tags are stored raw and
escaped on output (JSON transport encoding plus the `{{ }}`-escaped
`<x-audit-trail::audit.annotations>` component), never sanitized at rest. Rows
live in the derived `{table_name}_comments` / `{table_name}_tags` runtime tables
(AT-039 additive-migration precedent) and carry the parent record's `tenant_id`.

### 5.2 Blade components (§11.7 method 4)

`<x-audit-trail::diff old=... new=... fields=... />`,
`<x-audit-trail::event-badge event=... />`,
`<x-audit-trail::value-cell value=... masked=... />` (escapes output — SEC-7),
`<x-audit-trail::menu-item />`,
`<x-audit-trail::audit.annotations comments=... tags=... />` (theme-neutral
§18.12/§18.13 comment + tag panel for a custom dashboard, §10.7; escapes every
value — AC5, AT-044). Publishable (DX-3); themes: Tailwind (default)
and Bootstrap via `audit-trail.theme` — component names identical across themes.
Livewire: not in v1.0 (COMP-4).

### 5.3 Menu helper (§11.8)

```php
namespace Hashox\AuditTrail;

function menu(): ?Data\MenuItem;   // null when permission check fails

namespace Hashox\AuditTrail\Data;

final readonly class MenuItem
{
    // label, url (route-generated), permission ('audit-trail.view'), icon
    public function __construct(
        public string $label, public string $url,
        public string $permission, public string $icon = 'history',
    ) {}
}
```

### 5.4 Facade + commands (Public)

`Hashox\AuditTrail\Facades\AuditTrail` → proxies `AuditManager` methods only.
Artisan: `audit-trail:prune {--days=} {--force}` (FR-35/PERF-5; AT-029, v1.1),
`audit-trail:anonymize {user} {--user-type=} {--delete} {--force}` (PRIV-3;
AT-029, v1.1), `audit-trail:publish {--tag=*} {--all} {--theme=} {--force}`
(AT-007; DX-2/3/4 wrapper that never silently overwrites; `--theme` added by
AT-030), `audit-trail:archive {--days=}` and `audit-trail:verify {--from=}
{--to=} {--archive}` (AT-039, v2.0, ADR-0006; opt-in integrity/archive —
archive is a fail-closed idempotent COPY that never deletes source, verify is
read-only and its exit code is the tamper-evidence signal). The command
**names** and the `{user}` / `--delete` argument shape are
the Public surface; the extra options (`--days`, `--user-type`, `--theme`,
`--force`, `--from`, `--to`, `--archive`) and the confirmation behavior are
Internal and may change in a minor.
Behavior and the privacy-ownership caveat: `docs/retention-and-privacy.md`.
Publish tags: `audit-trail-config|audit-trail-migrations|audit-trail-views|
audit-trail-assets` (short aliases `config|migrations|views|assets` accepted by
the wrapper). The `audit-trail-assets` tag (AT-030, ADR-0004 §3) copies
`resources/dist/*` to `public/vendor/audit-trail/`; `--theme=tailwind|bootstrap`
narrows the `views` tag to one theme's subtree plus the shared `components/` and
`lang/` files. Publishing, override resolution and the upgrade/republish
workflow: `docs/theming-and-publishing.md`.

## 6. Migration files (Public contract per ADR-0002 §5)

| File | Kind | Notes |
| --- | --- | --- |
| `create_audit_logs_table` stub | publishable, consumer-owned after publish | columns §3, indexes §13.2, table via `config('audit-trail.table_name')`; ships a nullable `checksum` column (§13.1) and is NOT edited by AT-039 (ADR-0006 §2 bounded decision) |
| `{ts}_add_{concept}_to_audit_logs_table.php` | package-owned, runtime-loaded | additive-only, `Schema::hasTable/hasColumn/hasIndex` guarded, symmetrical guarded `down()` |
| `{ts}_add_integrity_and_archive_tables.php` | package-owned, runtime-loaded | AT-039/ADR-0006 §2/§7: adds the additive nullable `prev_hash` `string(64)` chain-link column to the audit table AND creates the derived `{table_name}_archive` table (source `id` PK, §13.1 columns + `entry_uuid`/`checksum`/`prev_hash`/`archived_at`); `hasTable`/`hasColumn` guarded, `down()` drops the archive table + the `prev_hash` column only |

`migrations.load = false` disables runtime loading (consumer takes ownership).

## 7. Surface map — planned files → classification (QA for AT-002)

| Planned file | Namespace | Classification |
| --- | --- | --- |
| `src/AuditTrailServiceProvider.php` | `Hashox\AuditTrail` | Public (class name only) |
| `src/Facades/AuditTrail.php` | `…\Facades` | Public |
| `src/Contracts/{AuditManager,UserResolver,AuditStorage,AuditRestorer,AuditExporter}.php` | `…\Contracts` | Public (§2) |
| `src/Contracts/ProvidesAuditPayload.php` | `…\Contracts` | Public (§2 custom-event seam, AT-020): optional contract a registered application event implements to declare its audit name and the subject/old/new/metadata a custom record requires |
| `src/Contracts/AlertDispatcher.php` | `…\Contracts` | Public (§2 alert-delivery seam, AT-037, §18.6/§18.7): the custom notification channel the package binds for webhook/Slack/Discord delivery; one container swap replaces every HTTP alert transport (ADR-0002 §6). Implementations must throw on an undelivered channel so the `alerts.tries`/`alerts.backoff` budget is consumed, and must never include an endpoint URL, header value or response body in a message |
| `src/Models/Audit.php` | `…\Models` | Public (§3) |
| `src/Concerns/Auditable.php` | `…\Concerns` | Public (§4) |
| `src/Data/{AuditUser,MenuItem}.php` | `…\Data` | Public (§2.2/§5.3) |
| `src/Exceptions/*` | `…\Exceptions` | Public |
| `src/helpers.php` (`menu()`) | `Hashox\AuditTrail` | Public |
| `src/Http/Controllers/*` (incl. `Api\AuditLogController`, `Api\AuditAnnotationController`) | `…\Http\Controllers` | Public (§5.1/§5.1.1/§5.1.2) |
| `src/Http/Resources/AuditResource.php` | `…\Http\Resources` | Public (§5.1.1 API rows) |
| `resources/views/components/*` | `x-audit-trail::*` | Public (§5.2) |
| `routes/{web,api}.php`, `config/audit-trail.php`, migration stubs | — | Public (§5/§6/§1) |
| `src/Managers/{AuditManagerImpl,StorageManager,ExportManager}.php` | `…\Managers` | Internal impl; contract Public |
| `src/Console/PublishAuditTrailCommand.php` | `…\Console` | Internal impl; command name + short tags Public (§5.4) |
| `src/Console/{PruneAuditLogsCommand,AnonymizeAuditUserCommand}.php` | `…\Console` | Internal impl; command names + the `{user}`/`--delete` shape Public (§5.4, AT-029) |
| `src/Console/{ArchiveAuditLogsCommand,VerifyAuditIntegrityCommand}.php` | `…\Console` | Internal impl; command names `audit-trail:archive`/`audit-trail:verify` Public (§5.4, AT-039, ADR-0006) — options/output shape Internal |
| `src/Services/AuditIntegrityService.php` | `…\Services` | Internal integrity/archive seam (AT-039, ADR-0006): owns `AT-CANON-1` canonicalization, HMAC-SHA256 keying, chain-head locking, `verify()`/`rechain()` and archive-table access; the Public surface is the `integrity.*`/`archive.*` config keys, the two command names, and the stored `checksum`/`prev_hash`/archive-table data shapes — not the class (replaceable per ADR-0002 §6) |
| `src/Support/AuditConfig.php` | `…\Support` | Internal typed snapshot of `audit-trail.*`; config keys themselves remain Public via §7 |
| `src/Support/AuditableRegistry.php` | `…\Support` | Internal registration + dedupe seam behind §4 (trait, `models` config); trait API and config keys stay the Public surface |
| `src/Support/SensitiveFieldPolicy.php` | `…\Support` | Internal resolution of include/exclude/hidden/masked rules (FR-28–31, SEC-2/3); the config lists and the exclude-floor/precedence semantics are the Public surface (§3 presentation note) |
| `src/Support/AuditValueSanitizer.php` | `…\Support` | Internal recursive sanitization used by manager capture (PC-001 §2.1) and the `Audit` display methods (§3); consumers rely on behavior, not the class |
| `src/Support/AuditPresenter.php` | `…\Support` | Internal shared formatting/diff seam both themes' views call (AT-016, FR-13, DIFF-1–8, SEC-7, §10.9–§10.10): value formatting, added/removed/modified classification, JSON/long-text presentation and escaping; it consumes only the §3 display methods, so hidden/excluded data cannot reach it. The Public surface is the rendered behavior, the `<x-audit-trail::*>` component names/props and the `audit-trail::messages.*` keys — not this class |
| `src/Support/AuditGate.php` | `…\Support` | Internal single authorization seam behind the dashboard action checks (AT-014, PERM-1–4, SEC-4); the §12.3 `permissions.*` keys and the "gate only when defined" behavior are the Public surface |
| `src/Support/AuditTypeResolver.php` | `…\Support` | Internal shared resolver behind the `{type}`/`{id}` route segments of both the web model-history/user-activity routes (§5.1, AT-027/AT-028) and the JSON API (§5.1.1, AT-033): maps a segment to an audited (history) or any Eloquent (activity) class via the config `models` map / `Auditable` trait / morph map and 404s generically otherwise so no class detail leaks; the route URIs and generic-404 behavior are the Public surface, the class is replaceable |
| `src/Support/DashboardIntegration.php` | `…\Support` | Internal seam behind the Public `menu()` helper (§5.3) and `Data\MenuItem` (AT-015, §11.8): resolves the configured dashboard URL, route name and `permissions.view` ability and returns null when the dashboard is disabled or the gate denies; the `menu()` function and the `MenuItem` DTO are the Public surface |
| `src/Policies/AuditLogPolicy.php` | `…\Policies` | Internal concrete policy registered for `Models\Audit` (AT-014, PERM-3); ability names come from the Public §12.3 config, the class itself is replaceable |
| `src/Http/Middleware/ValidateGuestAccess.php` | `…\Http\Middleware` | Internal impl; route alias `audit-trail.guest` + AUTH-2–5/SEC-6 behavior Public (AT-014) |
| `src/Http/Middleware/AuthorizeAuditAccess.php` | `…\Http\Middleware` | Internal impl; route alias `audit-trail.authorize` + SEC-4/AUTH-7 behavior Public (AT-014) |
| `src/Support/RequestSource.php` | `…\Support` | Internal source detection + request/console/queue/system metadata reads + URL redaction floor (AT-011, FR-19–FR-25); the toggles and redaction semantics are the Public surface via §2.1/§12.4 |
| `src/Actions/{AuditContext,ResolveAuditContext}.php` | `…\Actions` | Internal single read-side context seam behind capture (AT-011); the §2.1 context keys it produces remain the Public surface |
| `src/Actions/{BuildAuditPayload,PersistAuditEvent}.php` | `…\Actions` | Internal write-side capture seam behind `AuditManager::log()` (AT-012, FR-1–FR-13): snapshot selection, value serialization, policy application and the synchronous ADR-0003 §2/§3/§4/§6 persist + report behavior; the §2.1 payload columns, the `failure.mode` table and `AuditWriteException` are the Public surface |
| `src/Actions/RecordCustomAudit.php` | `…\Actions` | Internal custom-write validation seam behind `AuditManager::logCustom()` and the registered listener (AT-020, FR-6/§18.17): enforces the name pattern, the persisted-model subject and array payload shapes **before** delegating to `recordCustom()` (the shared log() pipeline); the config map, `ProvidesAuditPayload` and the logCustom()/recordCustom() signatures are the Public surface |
| `src/Actions/ExportAuditLogs.php` | `…\Actions` | Internal filtered CSV/JSON serializer behind the export route (AT-025, EXP-1–EXP-4, PERF-6, §12.8): consumes an already-built `AuditLogQuery`, formats against `export.formats`, clamps `export.max_rows` to `HARD_MAX_ROWS`, streams chunked reads and serializes every row through `Audit::rawJson()`; the Public surface is the §12.8 `export.*` keys, `COLUMNS`, the content types/filename shape and the `X-Audit-Export-*` headers (docs/export.md) |
| `src/Actions/RestoreAuditVersion.php` | `…\Actions` | Internal restore/rollback write seam behind the `audit-trail.restore` route (AT-023 all-field, AT-036 selected-field, plus the owner decision of 2026-12-12 that added the soft-delete **un-delete** shape): opt-in re-check, captured-version guard, restorable-field allowlist, pre-image conflict check, `withTrashed()` + `lockForUpdate()` re-read, and one transaction writing the model plus its authoritative `restored` entry. Its `public static rollbackableIds(iterable $entries): array<int,true>` is the availability probe the theme views call so markup never restates eligibility — read-only, batched into one narrow key-only query per subject type, skipped entirely while restore is off, and failing closed on an unqueryable subject so the list page still renders. It is **internal**: no more Public API than the class it lives on (hosting it in a new `src/` class would have required amending the frozen §7 allow-list guard). The Public surface stays the `restore.*` config keys, the route/permission names and the recorded `restored` entry shape (docs/security.md §5) |
| `src/Http/Controllers/RestoreAuditController.php` | `…\Http\Controllers` | Internal invokable POST action for the restore/rollback route (reusable by a host per §11.7 method 3): re-asserts `restore.enabled` and `AuditGate::permits('restore')`, validates the REST-5 confirm phrase through `hash_equals`, maps the domain outcome to 409/422/404 and answers with a redirect carrying the flash status; the Public surface is the route name/URI and the `permissions.restore` key |
| `src/Listeners/CustomAuditListener.php` | `…\Listeners` | Internal container-resolved listener registered per `audit-trail.custom_events` class (AT-020): records payload-declaring events through RecordCustomAudit, silently skipping subject-less events and swallowing host programming errors so dispatch never breaks; the `custom_events` config map + `ProvidesAuditPayload` are the Public surface (docs/custom-events.md) |
| `src/Jobs/StoreAuditLog.php` | `…\Jobs` | Internal queued-write job (AT-021, ADR-0003 §3/§5 — the `RecordAuditJob` of the ADRs): carries the capture-time array snapshot, owns attempt classification (transient release vs terminal `fail()` + one §6 report); the observable surface is `queue.*` config behavior + the `entry_uuid` column, not the class (ADR-0002 §5: jobs carry arrays, never models) |
| `src/Jobs/StoreAuditLogBatch.php` | `…\Jobs` | Internal queued BATCH-write job (AT-038, FR-34 batch option, §22.3): carries an immutable LIST of the same capture-time snapshots, gates the whole batch through `Actions\BuildAuditLogBatch` before any write (oversized/malformed fails whole, AC5), writes via the `AuditStorage::writeMany()` seam then falls back to isolated per-item writes (AC4), and reports exactly once per LOST item through the shared §6 seam; the observable surface is `queue.batch.*` config behavior, not the class |
| `src/Actions/BuildAuditLogBatch.php` | `…\Actions` | Internal batch assembly/validation seam (AT-038): bounds the item count to `queue.batch.size` (hard-capped at `AuditConfig::MAX_BATCH_SIZE`), validates each snapshot's required columns and array shapes, and chunks an oversized buffer into dispatch-sized batches — shape-only, never echoing item values; the Public surface is the `queue.batch.*` config behavior |
| `src/Listeners/AuditAlertListener.php` | `…\Listeners` | Internal container-resolved listener for the write seam's `audit-trail.recorded` string event (AT-037, §18.6/§18.7): matches `alerts.rules` (event/model/fields/tenant, intersection semantics — an omitted key means "any"), builds the masked payload exclusively through the §3 `Audit` presentation methods so exclusion/hidden/masking floors are byte-identical to the views, and hands a queued notification to the bus. Registered only while `enabled` **and** `alerts.enabled` are true (AC1), issues zero queries so an alert can never carry another tenant's history (ADR-0005), and swallows its own errors so alerting can never alter the write outcome (AC2); the Public surface is the `alerts.*` config keys |
| `src/Notifications/AuditAlertNotification.php` | `…\Notifications` | Internal queued delivery vehicle for every alert (AT-037): a `ShouldQueue` notification carrying the masked payload plus channel **names** only — endpoints/headers are re-read from `alerts.channels` at delivery time so no credential is ever serialized into a job payload or `failed_jobs`. `via()` names `mail` for mail-driver channels and `AlertDispatcher` for the HTTP family, and `failed()` is the single terminal report (ADR-0003 §3.6 applied to delivery, AC4); the observable surface is `alerts.*` behavior, not the class |
| `src/Notifications/WebhookAlertDispatcher.php` | `…\Notifications` | Internal default `AlertDispatcher` (AT-037): one HTTP transport, three drivers (`webhook` sends the masked alert + a stable `type` discriminator, `slack` an incoming-webhook `text`, `discord` a `content` message), each body length-clamped to the service's own bound. All channels are attempted before it throws, so one unreachable target cannot hide another's failure, and every message it produces names channels and HTTP statuses/classes only (AC4) |
| `src/Resolvers/*`, `src/Storage/*`, `src/Observers/*`, `src/Jobs/*`, `src/Services/*`, `src/Queries/AuditLogQuery.php` (UI-1–UI-4 read-side query seam behind the dashboard/export/API surfaces; the parameter vocabulary of its `schema()` is the observable contract, the class is replaceable), `src/Http/Requests/*`, `src/Http/Middleware/*`, view internals | — | Internal (replaceable per ADR-0002 §6) |

Tabletop notes (recorded walkthroughs, not executed checks):
- **Fresh install:** require → auto-discovery → `vendor:publish` three tags →
  `migrate` (table name honored from config) → add trait → CRUD → dashboard.
- **Rollback:** `migrate:rollback --step=N` removes base + runtime migrations in
  order; guarded `down()`s verified by review against §6 rules.
- **Additive upgrade:** simulated `add_tamper_columns` (checksum already in §13.1;
  used `add_chain_columns` as the fictional concept) against a **renamed** table —
  guard chain + config lookup leave the migration correct without edits.

## 8. Non-goals / not claimed

- No support claims for versions beyond ADR-0001 §1.
- Storage drivers other than `database` are reserved seams, not features (FR-33).
- Timeline/heatmap/compare (§18) have no public surface yet — deliberately absent
  to avoid premature constraints (AT-002 risk).
