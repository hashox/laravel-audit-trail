# ADR 0002 — Public API and Migration Compatibility Contract

- **ID:** ADR-0002
- **Status:** Accepted
- **Date:** 2026-11-24
- **Ticket:** AT-002 (Release v1.0, Priority P0)
- **Prerequisite:** AT-001 / ADR-0001 (support matrix: PHP ^8.3, Laravel ^12 \|\| ^13 — binding here)
- **Source requirements:** src.txt DX-5 (§19), FR-33 (§7.6), §11.7–11.8, §13, §17
- **Companion document:** `docs/api/public-contracts.md` (authoritative signature reference)
- **Blocks:** package scaffolding, service provider, migration stubs

## Context

The specification defines behavior (§§7–16) but never fixes a vendor namespace,
class names, or method signatures. It *does* fix several surface facts we must honor:

- DX-5: model setup via trait, config registration, or both.
- FR-33: custom storage drivers "in future"; **v1.0 may ship database-only**, but the
  seam must exist now (FR-32 default storage).
- §11.7: five integration methods — menu link, route mounting, controller reuse,
  Blade/Livewire components in existing layouts, JSON API.
- §11.8: menu helper data (label, URL, permission, icon).
- §13: fixed column set (`audit_logs`), §13.2 indexes, §13.3 future `audit_settings`.
- §12: pre-named config keys (`table_name`, `user.resolver`, `api.enabled`,
  `api.prefix`, `register_routes` from §11.6, `enabled`).
- §14 SEC-5/SEC-6: audit rows are not mass-assignable/editable; guest access is
  read-only, token/IP-gated.

Migration compatibility is the hard constraint: once consumers publish and run
migrations, every schema change is an upgrade event on live data. Reserve
extension points now (storage, user resolution, queueing, restore, export, API,
additive schema) so later features land as minors, not majors.

## Decision

### 1. Package identity and namespace map

| Item | Value |
| --- | --- |
| Composer name | `hashox/laravel-audit-trail` |
| Root namespace | `Hashox\AuditTrail\` (PSR-4 → `src/`) |
| Config | `config/audit-trail.php`, keys under `audit-trail.*` (pre-named keys from §12 verbatim) |
| Publish tags | `audit-trail-config`, `audit-trail-migrations`, `audit-trail-views` |
| Route names | `audit-trail.*` (§11.5) |
| Blade component namespace | `<x-audit-trail::*>` |
| Language | PHP ≥ 8.3 typed signatures, strict types (ADR-0001) |

Every planned implementation file maps to a namespace entry in the surface map in
`docs/api/public-contracts.md` §7; nothing may be added under `src/` that is not
classified Public or Internal there.

### 2. Core contracts (signatures in companion doc §2)

Three interfaces under `Hashox\AuditTrail\Contracts` form the stable spine; all are
registered in the container and resolvable by type-hint:

- **`AuditManager`** — single write entry point for trait, observer, jobs, custom
  logging (18.17), and console. `log()`, `logCustom()`, `disabled(callable)`,
  plus accessors `storage(): AuditStorage` and `userResolver(): UserResolver`.
  Returns `?Audit` (null when the write is skipped: disabled model, excluded event).
- **`UserResolver`** — `resolve(): ?AuditUser` returning a readonly DTO
  (`id`, `type`, `name`, `email`) honoring the FR-15 tracking levels and the
  §12 `user.resolver` override. Default impl `AuthUserResolver` reads the
  configured guard; guest/system entries resolve to `null` with `user_name`
  fallback per FR-16.
- **`AuditStorage`** — `write(Audit $audit): void`, `writeMany(iterable): void`,
  `deleteByUser(...): int`, `anonymizeByUser(...): int` (PRIV-3). Only
  `DatabaseStorage` ships in v1.0 (FR-33), but reads never bypass this seam for
  writes, and the file/API/Elasticsearch drivers of FR-33 hook in later without
  interface change.

**Bounded decision:** the spec names none of these signatures; the shapes above are
chosen to be the *minimum* that satisfies FR-32/33/34, FR-15/16, PRIV-3 and §13.
Anything beyond (query builders, timeline aggregates) stays off the interface until
a concrete feature needs it, per the "premature public surface" risk.

### 3. Reserved extension points

| Seam | v1.0 mechanism | Future growth (no breaking change) |
| --- | --- | --- |
| Storage drivers | `config('audit-trail.storage.driver') = 'database'`; `StorageManager` with `extend(string $name, Closure $factory)` | FR-33 file/Elasticsearch/S3 register via `extend()`; interface frozen |
| User resolution | bind `UserResolver` from `user.resolver` config (§12) | custom resolvers = swap binding; DTO gains nullable fields only |
| Queueing (FR-34) | `AuditManager` dispatches `RecordAuditJob`/`FlushAuditBatch` internally when `queue.enabled`; jobs carry an `Audit`-shaped payload array, not the model instance | `queue.connection/queue` config; batch strategy is impl detail — the `writeMany` seam already exists |
| Restore | `Contracts\AuditRestorer::restore(Audit $audit, array $fields = []): ?Model` — `$fields` reserved-empty semantics supports 18.3 selected-field restore later | gated by `restore.enabled` + permission (SEC-4); no schema change needed. Shipped as the `@internal` `Actions\RestoreAuditVersion` (AT-023, AT-036 selected-field) rather than as the reserved interface, which stays unimplemented and unbroken. The owner decision of 2026-12-12 added a second shape on the same seam and the same switch: a `deleted` entry of a soft-deleting subject un-deletes the row (404/409/422 guards, new `restored` entry), where `$fields` is refused because an un-delete writes no field. A same-day owner amendment ("Undo = revert to previous values") changed the `updated` shape from replaying `new_values` to **undoing** to `old_values` (target = pre-change `old_values`, baseline = post-change `new_values`; 409 when the row moved past the baseline; a field is restorable only when captured on both sides); the signature, switch and route are unchanged. Still no schema change, still one route, still no public contract consumed |
| Export | `Contracts\AuditExporter::supports(string $format): bool` + `export(Collection $rows, array $options = []): string` via `ExportManager::extend()` | CSV/XLSX in v1.0 (§12 export config); 18.x formats register later |
| API | routes under `api.prefix`, disabled by default (`api.enabled = false`, §12.9) | endpoints added as minors; names `audit-trail.api.*`; response shape = `Audit` resource fields |
| Additive schema | §13.1 columns all created up front, incl. `metadata` JSON as overflow slot (§13.3 `audit_settings` deferred; config-file-only in v1.0 per spec) | new features land as guarded additive migrations (see §5), never column redefinition in minors |

### 4. Integration surfaces (AC2)

1. **Trait (DX-5):** `Hashox\AuditTrail\Concerns\Auditable` — boots an observer,
   exposes `audits(): MorphMany`, `auditEvents(): array` overrides,
   `auditExcept()` merged with global exclusions (SEC-2), and no-op-safe methods.
   Public trait API is the trait *methods listed in the contract doc*; internal
   boot hooks are `@internal`.
2. **Config registration (DX-5):** `models` map (`Audit::class => [...]`) registers
   auditing without touching consumer models; when a model uses both trait and
   config, the trait wins and a single dedupe guard prevents double logging.
3. **Route surfaces (§11.1–11.6):** default prefix `audit-trail`, configurable
   prefix/domain/middleware/name-prefix, `register_routes = false` disables all
   package route registration.
4. **Controller reuse (§11.7 method 3):** controller classes and action names are
   public API — consumers reference them in own routes. Actions: `index`, `show`,
   `diff`, `export`, `modelHistory`, `userActivity` (matching §11.1 URIs), plus
   `storeFilters` — the `POST <prefix>/filters` filter-apply target added by the owner
   decision of 2026-12-12 (ADR-0004 addendum item 5). A host that mounts it directly
   must also provide a session and the `web` group's CSRF protection: the action
   persists the list state in the session and answers with a redirect (PRG).
5. **Blade components (§11.7 method 4):** anonymous components under
   `resources/views/components/` exposed as `<x-audit-trail::diff>`,
   `::event-badge`, `::value-cell`, `::menu-item`; views publishable (DX-3).
   Livewire variants are explicitly out of v1.0 scope (COMP-4 "future").
6. **Menu integration (§11.7 method 1, §11.8):** `AuditTrail\menu()` helper returns
   readonly `MenuItem {label, url, permission, icon}` from config — usable in Blade
   sidebars, Filament, or custom menus; the permission string is the §9 gate
   (`audit-trail.view`) and the item renders only when it passes.
7. **JSON API (§11.7 method 5):** see §3 API row.

### 5. Migration compatibility rules (AC3)

- **Ownership split:** the *base* migration (`create_audit_logs_table`) is a
  **publishable stub** — after publish it belongs to the consumer; the package never
  rewrites or re-publishes it over a modified file. All *later* schema changes ship
  as **package-owned runtime migrations** loaded via `loadMigrationsFrom()` (disable
  via `migrations.load = false`).
- **Naming:** package-owned additive migrations follow
  `{LtsTimestamp}_add_{concept}_to_audit_logs_table.php` (e.g.
  `..._add_tamper_columns_to_audit_logs_table.php`). Concept slugs are immutable once
  shipped.
- **Configurable table:** every migration (stub and package-owned) resolves the
  table through `config('audit-trail.table_name')` at runtime and wraps in
  `Schema::hasTable(config('audit-trail.table_name'))` guards, so renaming the
  table via config + `RENAME TABLE` doc procedure never breaks upgrade. Column set
  is exactly §13.1 (all columns created; nullability per the spec's Required flags);
  indexes exactly §13.2, each guarded by `Schema::hasIndex`-style checks and
  driver-safe per ADR-0001 §2 (e.g., index lengths on SQLite).
- **Rollback:** every package-owned `down()` is symmetrical and fully guarded
  (drop only what its `up()` added; no-op if absent). The published stub's
  `down()` uses `Schema::dropIfExists(config(...))`. `migrate:rollback` from a fresh
  install must succeed on all four supported drivers (CI job per ADR-0001 §3).
- **Additive-upgrade rules (hard):**
  1. Minor/patch releases may only **add** nullable-or-defaulted columns, indexes,
     or tables; never rename, retype, or drop a column outside a major release.
  2. New optional features prefer the `metadata` JSON column over schema changes.
  3. A shipped migration file is frozen; corrections ship as a *new* migration.
  4. `audit_settings` (§13.3) may land additively in a minor when DB-managed
     settings are built; reserved name, absent in v1.0.
  5. Published-stub changes for new consumers (e.g., added columns) are versioned
     as `v2` stubs only in majors; upgrading consumers receive additive runtime
     migrations instead.

### 6. Semver and deprecation policy (AC4)

- **Public surface** (breaking changes only in majors): the three core interfaces +
  `AuditRestorer`/`AuditExporter`; `Auditable` method list; facade
  `Hashox\AuditTrail\Facades\AuditTrail`; `Audit` model class and table columns;
  config keys and their semantics; route names and default URIs; controller classes
  and actions; `<x-audit-trail::*>` component names and their documented props;
  publish tags; artisan command names (`audit-trail:prune`, `audit-trail:anonymize`);
  exception classes; `MenuItem`.
- **Internal** (may change in any release, no deprecation required): everything not
  in the public list — concrete implementations (`Managers\`, `Resolvers\`,
  `Storage\DatabaseStorage`, `Jobs\`, `Observers\`, internal `Http\Requests`),
  view markup/classes, query details. Marked `@internal` in docblocks.
- **Deprecation flow:** removal candidates get `@deprecated` +
  `trigger_error(..., E_USER_DEPRECATED)` behind a `audit-trail.deprecations`
  config switch (default on in dev via `app()->runningInConsole()/debug` gating),
  are listed in `UPGRADE.md`, and are removed **only in the next major**. Adding to
  interfaces (methods/params with defaults) = minor. PHP/Laravel floor changes
  follow ADR-0001 §4.
- **Risk control (premature surface):** the public list is deliberately narrow —
  two read-side surfaces (controllers, components) are public only because §11.7
  *requires* consumer-side referencing; everything else is reached through
  contracts or config.

### 7. Bounded decisions recorded (spec silence)

| Question | Decision | Reversibility |
| --- | --- | --- |
| Vendor namespace / class names | `Hashox\AuditTrail\*`, names per §1/§2 above | major rename only; frozen now to unblock scaffolding |
| Exact interface signatures | companion doc §2 (minimum shapes) | additive params w/ defaults in minors |
| Trait-vs-config precedence when both apply | trait wins; dedupe guard | behavior flag under `models.dedupe` if contested |
| `log()` vs `record()` naming | `log()` (aligns with 18.17 "manually log") | pre-1.0 rename still free |
| Queue payload | array snapshot, not serialized model | internal; jobs are `@internal` |

## Consequences

- Scaffolding can proceed mechanically: every `src/` file has a pre-assigned
  namespace, visibility class (Public/Internal), and contract reference.
- FR-33's "future drivers" and 18.x features become additive minors by design;
  the frozen migration rules protect live consumer data across upgrades.
- Cost: two read-side surfaces (controllers, components) are public from day one;
  mitigated by §6 narrow list and the deprecation flow.
- Follow-ups (separate tickets): implement provider/config/migrations per this ADR;
  README/UPGRADE.md generation; CI jobs asserting `migrate`/`rollback` on all four
  drivers (ADR-0001 §3 already schedules them).

## Verification log (for AT-002 QA)

- AC1 → AuditManager/UserResolver/AuditStorage signatures + return types:
  companion doc §2; summarized in Decision §2. ✔
- AC2 → trait, config registration, controller reuse, Blade components, menu
  integration documented: Decision §4 items 1–6. ✔
- AC3 → migration naming, configurable table, rollback, additive rules:
  Decision §5 bullets. ✔
- AC4 → public-vs-internal split + semver/deprecation flow: Decision §6. ✔
- QA mapping table (every planned file → contract): companion doc §7. ✔ proposed
  layout; re-run when scaffolding lands.
- Tabletops executed (document walkthrough, no code yet): fresh v1.0 install
  (composer → publish tags → migrate on configurable table), rollback
  (`migrate:rollback` guarded `down()`), additive upgrade (fictional
  `add_tamper_columns` migration against a renamed table) — walkthroughs recorded
  in companion doc §7 notes; executable QA blocked until scaffolding exists.
- Not run: any automated check — repo has no code, tests, or CI yet; claims of
  passing installs are deliberately not made.
- Sources: src.txt lines 233–580 (FR-32/33/34), 1191–1284 (§11), 1286–1590
  (§12 pre-named keys), 1592–1737 (§13), 1740–1810 (§14), 2098–2106 (DX-5),
  1878–1916 (§17); ADR-0001 (accepted AT-001).
