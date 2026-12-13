# Filament Edition (AT-041)

Optional Filament admin-panel integration for `hashox/laravel-audit-trail`.

## Compatible Version

| Package | Constraint |
|---------|-----------|
| `filament/filament` | `^3.0` |

Recorded in `AuditTrailPlugin::COMPATIBLE_FILAMENT_VERSION`.

## Installation

The Filament edition is **opt-in**. The core package installs and tests without
Filament present (AC4).

```bash
composer require filament/filament:"^3.0"
```

## Registration

Register the plugin in your Filament panel provider:

```php
use Hashox\AuditTrail\Filament\AuditTrailPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        // …
        ->plugin(AuditTrailPlugin::make());
}
```

Nothing auto-discovers or self-registers — the Blade dashboard stays fully
functional when Filament is absent.

## Features

### List View

The resource table provides:

- Columns: ID, event (badge), model, record, user, IP, timestamp
- Filters: event type, date range
- Search: event, model, record, user, IP
- Sorting: timestamp (default desc), ID, model, record, user
- Pagination: 25 / 50 / 100

### Detail View

The infolist provides:

- **Event summary** — ID, event badge, model, record, timestamp
- **User information** — name, email, type, guard
- **Request information** — IP, URL, method, source, user agent
- **Field changes (diff)** — old → new with change classification
- **Values** — sanitized old/new key-value pairs
- **Metadata** — custom event payload (when present)

### Diff View

The diff section renders `Audit::diffView()` through `AuditPresenter::format()`
and `AuditPresenter::classify()`, producing the same added/removed/modified
classification the Blade dashboard shows.

## Authorization

Every view delegates to the **same seams** the Blade dashboard uses:

| Seam | Role |
|------|------|
| `AuditGate::permits('view')` | List access |
| `AuditGate::permits('view_detail')` | Detail/diff access |
| `TenantContext::recordVisible()` | Per-record tenant check |
| `TenantContext::scope()` | Query-level tenant isolation |
| `Audit::displayOldValues()` | Masking (AT-022) |
| `Audit::diffView()` | Masked diff (AT-010/AT-022) |

The §12.3 `permissions.*` config keys control ability names exactly as they do
for the Blade dashboard and JSON API.

## Tenant Isolation

When `audit-trail.tenant.enabled` is true:

- The resource query is scoped to the current tenant (ADR-0005 §2.3).
- A null-scope caller sees nothing (fail-closed, §2.4).
- Cross-tenant records are invisible (404, never 403 — no existence leak).
- `include_null` re-admits pre-tenancy rows only when explicitly configured.

## Read-Only Guarantee

The resource is **read-only by construction** (SEC-5):

- `canCreate()` → `false`
- `canEdit()` → `false`
- `canDelete()` → `false`
- `canDeleteAny()` → `false`

No restore, approval, or analytics action is implied or registered (AC5).

## Guest Defaults

The Filament panel's own authentication middleware governs guest access. The
package's `dashboard.allow_guest` / `dashboard.requires_login` keys apply to the
Blade routes only; Filament panels enforce their own auth stack. Within an
authenticated panel session, `AuditGate` applies the same §12.3 permission
checks regardless of which UI renders the data.

## Architecture

```
src/Filament/
├── AuditTrailPlugin.php          Plugin registration (opt-in)
├── Pages/
│   └── AuditLogs.php             ListRecords + ViewRecord pages
└── Resources/
    └── AuditLogResource.php      Table, infolist, query, authorization
```

All classes are `@internal` (PC-001 §7): replaceable in any release. The Public
surface is the config keys and the PERM-*/AUTH-* behaviors they enable.

## Bounded Decisions

| ID | Decision | Rationale |
|----|----------|-----------|
| BD-A | `ViewAuditLog` defined alongside `AuditLogs` in one file | Filament page resolution always loads via `getPages()` left-to-right; PSR-4 independent discovery is never needed. Avoids a 6th file. |
| BD-B | Filament panel auth governs guest access, not `dashboard.allow_guest` | Filament panels have their own middleware stack; duplicating the Blade guest seam would create two conflicting auth paths. |
| BD-C | `^3.0` recorded as the compatible constraint | Filament v3 is the current stable; v2 has a fundamentally different plugin API. |
