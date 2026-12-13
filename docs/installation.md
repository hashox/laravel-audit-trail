# Installation — hashox/laravel-audit-trail v1.0

- **Doc ID:** DOC-001
- **Status:** Accepted (with the v1.0 sign-off, `docs/releases/v1.0-sign-off.md`)
- **Date:** 2026-11-26
- **Ticket:** AT-019
- **Source requirements:** src.txt §21.2 (installation docs), §17 (COMP-1…COMP-4), §13 (schema), §12 (config), §11 (routing), §22.1 (v1.0 MVP scope)
- **Companion docs:** `docs/configuration.md` (DOC-002), `docs/dashboard-and-theming.md` (DOC-003), `docs/security.md` (DOC-004), `docs/api/public-contracts.md` (PC-001), `docs/ui/theming.md` (UI-001)

## 1. What the package does

`hashox/laravel-audit-trail` records who changed which Eloquent record, when, and
from where. Every `created`, `updated` and `deleted` event on an audited model is
written to a `audit_logs` table with old/new values, the changed-field list, the
authenticated actor (or a guest/console/queue label) and request context (IP, user
agent, URL, method). A read-only Blade dashboard renders list, detail and diff
pages in a Tailwind or Bootstrap theme.

**Security warning before you install (src.txt PRIV-2, §21.1).** Audit rows contain
personal data by nature — names, email addresses, IP addresses and the full
before/after values of whatever you audit. The package ships secure defaults
(login required, guest access off, secret fields never stored), but **the legal
responsibility for that data stays with the application owner**. Read
`docs/security.md` §7 (privacy/GDPR) before enabling the dashboard for a real
audience, and before enabling guest access at all.

## 2. Requirements

Constraints are the ones signed in `docs/adr/0001-support-matrix.md` and encoded
verbatim in `composer.json` and `.github/workflows/tests.yml`. A combination is
"supported" only if a CI job runs it (ADR-0001 §1.3).

| Requirement | Floor | Notes |
| --- | --- | --- |
| PHP | `^8.3` | 8.3, 8.4, 8.5 are in the CI matrix. PHP 8.6 is **not** claimed supported (non-blocking evidence job only). 8.2 is not supported. |
| Laravel | `^12.0 \|\| ^13.0` | Laravel 13 is the primary target; Laravel 12 is best-effort (security-fixes-only upstream until 2027-02-24, dated drop trigger in ADR-0001 §4). `conflict: laravel/framework <12.0 \|\| >=14.0`. |
| Database | MySQL 8.0/8.4, MariaDB 11.4, PostgreSQL 13/16, SQLite 3.26+ | JSON column support is required (COMP-3). SQLite runs entirely in-memory in the test harness; the others are covered by the CI `databases` matrix. |
| Frontend | Blade | No Node/Vite/Tailwind/Bootstrap build is needed. Tailwind **and** Bootstrap themes ship as package views; neither requires the framework's CSS or JS to be loaded (ADR-0004 §3). |
| Package manager | Composer | `type: library`, MIT license, auto-discovered provider. |

## 3. Install

### 3.1 Require the package

```bash
composer require hashox/laravel-audit-trail
```

The service provider `Hashox\AuditTrail\AuditTrailServiceProvider` is declared in
`composer.json` → `extra.laravel.providers`, so Laravel discovers it automatically.
No `config/app.php` edit and no `php artisan package:discover` is required on a
supported Laravel version (verified by `tests/Unit/ServiceProviderTest.php`, which
boots the package under Testbench with no host-side registration).

### 3.2 Publish the configuration (optional but recommended)

```bash
php artisan audit-trail:publish --tag=config
# equivalent: php artisan vendor:publish --tag=audit-trail-config
```

Writes `config/audit-trail.php` in your application. Publishing is **bounded**:
an existing file is never silently overwritten (the command reports `SKIPPED` and
you pass `--force` to replace it). The published file is merged over the package
defaults, so you only need to keep the keys you actually change.

You can skip this step entirely: the package's own defaults are registered with
`mergeConfigFrom()`, so `config('audit-trail.*')` is fully populated without
publishing. See `docs/configuration.md` for every key, its default and whether it
is active in v1.0.

### 3.3 Publish the migration and run it

```bash
php artisan audit-trail:publish --tag=migrations   # optional
php artisan migrate
```

Two supported shapes (ADR-0002 §5):

- **Runtime loading (default).** `migrations.load = true`, so the package's own
  migration (`0001_01_01_000000_create_audit_logs_table.php`) is loaded and runs
  with your normal `php artisan migrate`. Nothing to publish.
- **Consumer ownership.** Publish first, then edit the copy in
  `database/migrations/` (extra indexes, different column types, a multi-tenant
  key). Set `migrations.load = false` if you want the package to stop registering
  its copy, and rename the published file if you want both to coexist safely.

The table name is resolved from `audit-trail.table_name` at every run, so
renaming the table never breaks an upgrade. `up()` is guarded by
`Schema::hasTable()`, and `down()` drops exactly the configured table.

Required §13.2 indexes ship in the stub: `(auditable_type, auditable_id)`,
`(user_id, user_type)`, `event`, `created_at`. The optional `ip_address` /
`tenant_id` indexes are deliberately not shipped — add them to your own copy if
you filter on them.

### 3.4 Register the models you want audited

Either way, or both at once (deduplicated — no duplicate listeners, no duplicate
rows; verified by `tests/Unit/AuditableRegistrationTest.php`):

```php
// Option A — the trait (FR-26, DX-5)
use Hashox\AuditTrail\Concerns\Auditable;

class Article extends Model
{
    use Auditable;   // plus your own casts/scopes
}
```

```php
// Option B — configuration, no model change (FR-27)
// config/audit-trail.php
'models' => [
    \App\Models\Product::class => ['events' => ['created', 'updated', 'deleted']],
    \App\Models\Plan::class => [],                 // plain-list shape, inherits `events`
],
```

Per-model narrowing and overrides:

```php
class Article extends Model
{
    use Auditable;

    public function auditableEvents(): array   // wins over config
    {
        return ['updated'];
    }

    public function auditableExcept(): array    // merged over the SEC-2 floor
    {
        return ['internal_notes'];
    }

    public function auditableOnly(): array      // FR-28 narrowing, same effect as models.<class>.only
    {
        return ['title', 'status'];
    }
}
```

An unknown or non-model class in `audit-trail.models` fails fast at boot rather
than being ignored.

### 3.5 Grant access to the dashboard

With the default configuration, **any authenticated user** can reach the
dashboard, because the package only calls a Gate ability that your application
defines. For real deployments define the permission names from
`audit-trail.permissions` (§12.3):

```php
// App\Providers\AppServiceProvider::boot()
use Hashox\AuditTrail\Models\Audit;

Gate::define('audit-trail.view', function ($user): bool {
    return $user->is_admin || $user->hasRole('auditor');
});

Gate::define('audit-trail.view-detail', function ($user, Audit $audit): bool {
    return $user->is_admin || $user->hasRole('auditor');
});
```

(Do not call `$user->can()` with the *same* ability name inside its own
definition — that recurses. Query roles/permissions directly, as above.)

Only the abilities you register are consulted; unregistered actions stay behind
the login wall and the read-only floor. Guest access, IP allowlists and tokens
are documented in `docs/security.md` §4 and are **off by default**.

### 3.6 Open the dashboard

```bash
php artisan route:list --name=audit-trail
```

Expected: `audit-trail.index` (`GET /audit-trail`), `audit-trail.filters`
(`POST /audit-trail/filters` — where the filter form applies its state before
redirecting back to the clean list URL), `audit-trail.show`
(`GET /audit-trail/{audit}`), `audit-trail.diff` (`GET /audit-trail/{audit}/diff`)
and the unauthenticated static route `audit-trail.asset`. Then visit `/audit-trail`
while logged in. Routing, theme and menu integration options are in
`docs/dashboard-and-theming.md`.

## 4. Verifying a clean install

The full acceptance suite runs against the package with no host application code:

```bash
composer install
vendor/bin/phpunit --colors=always        # Unit + Feature suites, SQLite in-memory
```

> `composer test` is **not** defined in this package (deliberate, AT-006 scope
> decision); `vendor/bin/phpunit` is the equivalent command.

In your own application, four quick checks prove the wiring:

1. `php artisan migrate` creates `audit_logs` (or your configured table).
2. `Article::create([...])` then `Article::find($id)->audits` returns one `created` row.
3. `config('audit-trail.dashboard.requires_login')` is `true` and `...allow_guest` is `false`.
4. An update containing a `password` change stores no password value (see `docs/security.md` §3).

## 5. Upgrading and uninstalling

- **Upgrades.** Backward compatibility for everything you may depend on
  (contracts, config keys, route names, publish tags, migration column set) is
  governed by ADR-0002 §6 and the surface map in PC-001 §7. Blade markup and CSS
  class names are **Internal** — a minor release may restyle them; the wrapper
  attributes, component names/props and `--at-*` token names are the stable hooks.
- **Config changes are boot-time for routing.** The dashboard route group is
  registered during provider boot, so after changing `dashboard.path`,
  `dashboard.middleware`, `register_routes` or `route_name_prefix` run
  `php artisan route:clear` (or re-run `route:cache`).
- **Upgrading with a cached route table.** A stale `route:cache` predates the
  `audit-trail.filters` route, so the filter form answers `405 Method Not Allowed`
  instead of applying. Run `php artisan route:clear` (plus `view:clear` if you also
  published the theme views) after upgrading, then re-cache if you rely on it.
- **Uninstall.** Set `enabled = false` to stop all capture and unregister the
  routes without touching data, then `php artisan migrate:rollback` (drops the
  configured table) or keep the table for offline analysis and remove the
  package. Nothing outside the package's own table is written.

## 6. What v1.0 does *not* include

Do not look for these in v1.0; they are later releases per src.txt §22.2–§22.4
and are listed so nobody assumes an inert config key is a feature. Two §22.2
items have since landed and are **not** in this table's "not implemented" set:
filtered CSV/JSON export (AT-025, `docs/export.md`) and version restore (AT-023,
behind the opt-in `restore.enabled`).

| Item | Status in v1.0 | Target |
| --- | --- | --- |
| Model-history and user-activity pages, retention pruning, custom events beyond create/update/delete | Not implemented; no route, no action, config keys inert (§12.7 and `retention.*`) | v1.1 (§22.2) |
| JSON API endpoints, timeline view, version compare, selected-field restore, webhook alerts, `tenant_id` behaviour, queue batching | Not implemented; `api.*` keys inert, `tenant_id` is a plain nullable column | v1.2 (§22.3) |
| Tamper-proof hash chain, checksums, Filament plugin edition, archive storage, analytics, login/auth audit module | Not implemented. A nullable `checksum` column exists and is never written — see `docs/security.md` §8 | v2.0 (§22.4), optional |
| `audit-trail-assets` publish tag | **Not registered** in v1.0 — only `audit-trail-config`, `audit-trail-migrations`, `audit-trail-views` exist. CSS is served from the package by the `audit-trail.asset` route; for self-hosted CSS copy `resources/dist/audit-trail-base.css` to `public/vendor/audit-trail/` yourself | follow-up ticket |
| Livewire / Filament integration | Out of scope (ADR-0001 §5) | future |
