<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/logo-dark.png">
    <img alt="hashox" src="docs/assets/logo.png" width="300">
  </picture>
</p>

<p align="center">
  <strong>laravel-audit-trail</strong> — a secure, database-backed audit trail for Laravel.<br>
  It records <em>who</em> changed <em>what</em>, <em>when</em>, and <em>from where</em> — and gives you a clean dashboard to read it all back.
</p>

<p align="center">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-%5E8.3-777BB4?style=flat-square">
  <img alt="Laravel" src="https://img.shields.io/badge/Laravel-%5E11%20%7C%20%5E12%20%7C%20%5E13-FF2D20?style=flat-square">
  <img alt="License" src="https://img.shields.io/badge/license-MIT-green?style=flat-square">
  <img alt="Tests" src="https://github.com/hashox/laravel-audit-trail/actions/workflows/tests.yml/badge.svg">
</p>

---

## What is this?

Every time someone creates, updates or deletes one of your Eloquent models, this package writes a row to an `audit_logs` table. That row keeps:

- **who** did it (the logged-in user, or a `Guest` / `Console` / `Queue worker` label),
- **what** changed (old values, new values, and the list of changed fields),
- **when** it happened,
- **where** it came from (IP address, user agent, URL, HTTP method, request id).

On top of that you get a ready-made, read-only **Blade dashboard** (Tailwind *or* Bootstrap theme, dark mode included) with list / detail / diff pages, filters, model history, user activity, export, restore, analytics and more — plus an optional JSON API, alerts, retention tools and tamper-evidence.

You do **not** need Node, Vite, Tailwind or Bootstrap installed. The themes ship as package views and styles.

> **A word about privacy.** Audit rows contain personal data by nature (names, emails, IPs, before/after values). The package ships secure defaults, but the legal responsibility for that data stays with **you**, the application owner. Read [`docs/security.md`](docs/security.md) before turning the dashboard on for a real audience.

---

## Features at a glance

- **Automatic model auditing** — add a trait (or a config line) and `created` / `updated` / `deleted` are recorded for you.
- **Soft-delete & force-delete tracking** — including a `restored` entry when you roll a deletion back.
- **Custom / manual events** — log your own named actions (`billing.invoice-exported`, …) or map application events.
- **Sensitive-data protection** — secret fields are never stored, some fields are hidden from views, others render masked.
- **Queued writes** — offload audit writes to a queue, with optional in-process batching.
- **Multi-tenancy** — optional `tenant_id` capture plus read isolation across every surface.
- **Version restore / rollback** — undo an `updated` change, or un-delete a soft-deleted record (opt-in).
- **CSV / JSON export** of whatever the dashboard is currently showing.
- **Retention & privacy** — prune old logs on a schedule, and anonymize or delete one user's rows (GDPR-style erasure).
- **Alerts** — webhook / email / Slack / Discord notifications for the events you care about (queued, never blocking).
- **Analytics & anomaly signals** — bounded widgets plus explainable counters (unusual IP, time, volume, behavior).
- **Authentication audit** — login, failed login, logout and password reset as audit entries (opt-in).
- **Annotations** — comments and tags on audit records via the JSON API (opt-in).
- **Integrity & archive** — optional HMAC-SHA256 chained checksums (tamper evidence) and a copy-to-archive command.
- **Approval-workflow hook** — record `requested → pending → approved → applied` transitions from your own workflow.
- **Optional JSON API** and an **optional Filament panel edition**.
- **Theming** — Tailwind or Bootstrap, light/dark, publishable views and assets.

Everything optional is **off by default**. A fresh install only records model lifecycle events and shows the dashboard.

---

## Requirements

| Requirement | Version |
| --- | --- |
| PHP | `^8.3` (8.3, 8.4, 8.5) |
| Laravel | `^11.0`, `^12.0`, or `^13.0` (11 and 12 are best-effort — see [ADR-0001](docs/adr/0001-support-matrix.md)) |
| Database | MySQL 8.0/8.4, MariaDB 11.4, PostgreSQL 13/16, or SQLite 3.26+ (JSON column support required) |
| Frontend | Blade only — no build step |

---

## Installation

### 1. Require the package

```bash
composer require hashox/laravel-audit-trail
```

The service provider is auto-discovered, so there is nothing to add to `config/app.php`.

### 2. Publish the config (optional but recommended)

```bash
php artisan audit-trail:publish --tag=config
```

This writes `config/audit-trail.php` into your app. You can skip this entirely — the package merges its own secure defaults, so `config('audit-trail.*')` is always fully populated. Publishing just gives you a file to edit. Publishing never overwrites an existing file unless you pass `--force`.

### 3. Create the table

```bash
php artisan migrate
```

That's it. By default (`migrations.load = true`) the package loads its own migration, so a plain `migrate` creates the `audit_logs` table plus the package's additive runtime migrations.

If you'd rather own the schema (extra indexes, different column types, a tenant key), publish and edit your own copy, then set `migrations.load = false`:

```bash
php artisan audit-trail:publish --tag=migrations
```

### 3.5 Before you open the dashboard: the login route

The dashboard URL is **`/audit-trail`** (the prefix comes from `dashboard.path`, default `'audit-trail'`), and by default its routes run under the **`auth` middleware** — so you must be logged in to see them.

⚠️ **If your project has no authentication set up yet**, visiting `/audit-trail` while logged out makes Laravel try to *redirect you to a `login` route* — and when that route doesn't exist you get:

```
Symfony\Component\Routing\Exception\RouteNotFoundException
Route [login] not defined.
```

This is **not** a package bug — it just means your app has no place to redirect unauthenticated users to. Pick one:

**Option A — Add authentication (recommended for real apps).** Install any auth scaffold that defines a `login` route, then log in and visit `/audit-trail`:

```bash
composer require laravel/breeze --dev
php artisan breeze:install          # or jetstream, fortify, your own login route…
php artisan migrate
```

**Option B — Let guests open the dashboard (local/testing only).** In `config/audit-trail.php` (publish it first with `php artisan audit-trail:publish --tag=config`), set **all three** keys, then clear caches. The `guest_ip_allowlist` is **required** — an empty allowlist denies every guest with a `403 This source is not allowed.`:

```php
// config/audit-trail.php
'dashboard' => [
    'requires_login' => false,               // drop the login wall
    'allow_guest'     => true,               // required together with the above
    'guest_ip_allowlist' => ['127.0.0.1', '::1'],  // the IPs allowed in; localhost uses BOTH forms
],
```

```bash
php artisan config:clear
php artisan route:clear
```

> If you still see `403 This source is not allowed.`, the IP Laravel resolves for you (`$request->ip()`) isn't in the list — add the exact address you're connecting from (behind a proxy this depends on your `TrustProxies` config).

> Guest access is read-only by default (`dashboard.read_only_for_guest = true`) and, for anything beyond local testing, should also be gated with `dashboard.guest_access_token`. Never expose the dashboard to the whole internet.

**Where to edit these settings:** every dashboard/routing option lives in `config/audit-trail.php` under the `dashboard.*` block — `path` (the URL), `middleware` (the `web, auth` stack), `requires_login`, `allow_guest`, and more. See [Configuration → Dashboard & routing](#dashboard--routing-dashboard) below.

### 4. Choose the models to audit

**Option A — the trait** (recommended):

```php
use Hashox\AuditTrail\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use Auditable;
}
```

**Option B — configuration**, no model edit needed:

```php
// config/audit-trail.php
'models' => [
    App\Models\Product::class => ['events' => ['created', 'updated', 'deleted']],
    App\Models\Plan::class => [],          // plain entry inherits the global `events`
],
```

You can use both at once — registration is deduplicated, so you never get double listeners or double rows.

Narrow things down per model by overriding these methods on the model:

```php
class Article extends Model
{
    use Auditable;

    public function auditableEvents(): array   // wins over config
    {
        return ['updated'];
    }

    public function auditableExcept(): array   // extra fields to never store
    {
        return ['internal_notes'];
    }

    public function auditableOnly(): array     // only audit these fields
    {
        return ['title', 'status'];
    }
}
```

### 5. Decide who may open the dashboard

By default **any authenticated user** can view the dashboard, because the package only *calls* Gate abilities that **you** define. For a real deployment, define them:

```php
// app/Providers/AppServiceProvider.php
use Hashox\AuditTrail\Models\Audit;
use Illuminate\Support\Facades\Gate;

Gate::define('audit-trail.view', fn ($user) => $user->is_admin || $user->hasRole('auditor'));

Gate::define('audit-trail.view-detail', fn ($user, Audit $audit) => $user->is_admin || $user->hasRole('auditor'));
```

> Don't call `$user->can('audit-trail.view')` *inside* its own definition — that recurses. Query roles/permissions directly, as above.

Only the abilities you actually define are consulted; anything you don't define stays behind the normal login wall.

### 6. Open it

```bash
php artisan route:list --name=audit-trail
```

Then visit `/audit-trail` while logged in. You should see the list page.

### Verifying it works

1. `php artisan migrate` created the `audit_logs` table.
2. `Article::create([...])` then `Article::find($id)->audits` returns one `created` row.
3. `config('audit-trail.dashboard.requires_login')` is `true` and `...allow_guest` is `false`.
4. An update that touches `password` stores **no** password value.

---

## Configuration

Everything lives in one file: `config/audit-trail.php`. The package ships a default for every key and merges your published copy on top, so **only keep the keys you actually change**. Never put secrets in this file — use `env()` placeholders.

Below is a tour of the blocks that matter day-to-day. The full annotated reference is the shipped config file itself plus [`docs/configuration.md`](docs/configuration.md).

### General

| Key | Default | What it does |
| --- | --- | --- |
| `enabled` | `true` | Master switch. `false` stops all capture and unregisters routes. |
| `table_name` | `'audit_logs'` | The audit table name. |
| `storage.driver` | `'database'` | Storage seam; only `database` ships. |
| `default_timezone` | `null` (app tz) | Display timezone for timestamps. |
| `date_format` | `'default'` | Display format keyword. |
| `failure.mode` | `'report'` | `report` = a failed audit write never breaks your business action; `strict` = it aborts and rolls back. Ignored while queueing. |
| `logging.channel` | `null` | Log channel that receives audit-write failure reports. |
| `migrations.load` | `true` | Load the package migration; `false` = you own the schema. |

### Dashboard & routing (`dashboard.*`)

| Key | Default | What it does |
| --- | --- | --- |
| `dashboard.enabled` | `true` | Register the dashboard routes + menu entry. |
| `dashboard.path` | `'audit-trail'` | URL prefix. |
| `dashboard.domain` | `null` | Optional route domain (e.g. a subdomain). |
| `dashboard.middleware` | `['web','auth']` | Route middleware stack. |
| `dashboard.requires_login` | `true` | The login wall. |
| `dashboard.allow_guest` | `false` | Guest access — **off by default**. Only relaxes login together with `requires_login = false`. |
| `dashboard.guest_access_token` | `null` | Optional shared secret for guests (`env('AUDIT_TRAIL_GUEST_TOKEN')`). |
| `dashboard.guest_ip_allowlist` | `[]` | Optional IP/CIDR allowlist. Empty = no guest IPs admitted. |
| `dashboard.read_only_for_guest` | `true` | Guests can only read; non-safe methods are denied. |
| `dashboard.items_per_page` | `25` | Page size (caller override capped at 100). |
| `register_routes` | `true` | `false` = the package registers no routes and you mount the controllers yourself. |
| `route_name_prefix` | `'audit-trail'` | Named-route prefix (`audit-trail.index`, …). |

> Routing is registered at **boot**. After changing `dashboard.path`, `dashboard.domain`, `dashboard.middleware`, `route_name_prefix` or `register_routes`, run `php artisan route:clear` (then re-cache if you use `route:cache`).

### Permissions (`permissions.*`)

Permission **names are configurable**; the package defines no abilities of its own, it calls yours.

| Key | Default ability name |
| --- | --- |
| `permissions.view` | `audit-trail.view` |
| `permissions.view_detail` | `audit-trail.view-detail` |
| `permissions.export` | `audit-trail.export` |
| `permissions.restore` | `audit-trail.restore` |
| `permissions.delete` | `audit-trail.delete` |
| `permissions.settings` | `audit-trail.manage-settings` |
| `permissions.annotate` | `audit-trail.annotate` |

`permissions.enabled = false` skips the ability check but still requires login.

### What gets captured (`user.*`)

| Key | Default | What it does |
| --- | --- | --- |
| `user.enabled` | `true` | Capture an actor at all. |
| `user.guards` | `['web']` | Guards checked, in order. |
| `user.model` | `null` (app `User`) | Restrict accepted actor classes. |
| `user.resolver` | `null` | Custom `UserResolver` class. |
| `user.display_fields` | `['name','email']` | Which user attributes are copied into `user_name`/`user_email`. |
| `user.store_user_agent` / `store_ip` | `true` | Store the `user_agent` / `ip_address` columns. |
| `user.store_url` / `store_method` / `store_request_id` | `true` | Store `url` / `method` / `request_id`. |
| `user.request_id_headers` | `['X-Request-Id','X-Trace-Id']` | Headers read for the request id (never generated). |
| `user.store_console_command` / `store_queue_job` | `true` | Store command name / job class for console & queue events. |
| `user.store_system_user` | `false` | OS account of a console/queue process (off by default). |
| `user.url_redact_query_keys` | `[]` | Extra query-param names whose **values** become `***` in stored URLs (on top of a non-removable floor). |
| `user.actor_labels` | guest→`Guest`, console→`Console`, queue→`Queue worker`, system→`System` | Labels used when there is no authenticated user. |

### Fields & secrets

Four lists control what is stored and shown. Precedence is **exclude > include > hidden > masked**. Matching is exact (case-insensitive) or a whole-name `*`/`?` glob — there is deliberately no substring matching, so `secret` never swallows `secretary_name`.

| Key | Default | Meaning |
| --- | --- | --- |
| `exclude_fields` | the full sensitive set | **Never stored**, at any depth. Config can extend this floor, never shrink it. |
| `hidden_fields` | the display set | Absent from list/detail/diff/raw JSON. Also a non-removable floor. |
| `masked_fields` | `[]` | Rendered masked (`email`, `phone`, `card`, `default` strategies; auto-picked from the value shape). Presentation-only — stored columns keep the original for the restore path. |
| `include_fields` | `[]` | When non-empty, only these fields are audited. Can never re-admit an excluded name. |
| `store_full_snapshot` | `false` | Store the whole attribute set instead of only changes. |
| `track_soft_deletes` / `track_force_delete` | `true` | Capture soft-delete / force-delete. |

Example — audit two models, keep secrets out, mask emails:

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

### Theme & UI (`ui.*`)

| Key | Default | What it does |
| --- | --- | --- |
| `ui.theme` | `'auto'` | `auto` \| `tailwind` \| `bootstrap` \| `custom`. `auto` falls back to Tailwind. |
| `ui.dark_mode` | `'auto'` | `auto` \| `on` \| `off`, scoped to the package wrapper. |
| `ui.layout` | `null` | `null` = standalone page; a view name = embedded in your layout (Bootstrap theme only; Tailwind is always standalone). |
| `ui.assets` | `'auto'` | `auto` \| `package` \| `published` — where the standalone layout loads its CSS from. |
| `ui.custom_view_namespace` | `null` | Custom view namespace resolved before project markers. |

Publish views / assets when you want to own the markup or serve CSS yourself:

```bash
php artisan audit-trail:publish --tag=views     # views + lang
php artisan audit-trail:publish --tag=assets    # resources/dist -> public/vendor/audit-trail
php artisan audit-trail:publish --all           # everything
```

---

## Using the features

### Reading audits from your code

The `Auditable` trait gives each model an `audits()` relation:

```php
$article->audits;                      // all audit rows for this record
$article->audits()->latest()->first(); // the most recent change
```

Each row is a `Hashox\AuditTrail\Models\Audit` model. Useful display helpers (these are what the dashboard and API render through, so hidden/masked rules always apply):

```php
$audit->displayOldValues();   // sanitized old values
$audit->displayNewValues();   // sanitized new values
$audit->diffView();           // field => ['old' => .., 'new' => ..]
$audit->changedFieldsView();  // visible changed-field names
$audit->rawJson();            // full row, sensitive content stripped
```

### Logging a manual / custom action

Use the `AuditManager` seam. The subject must be a **persisted** Eloquent model:

```php
use Hashox\AuditTrail\Contracts\AuditManager;

$audit = app(AuditManager::class)->logCustom(
    'billing.invoice-exported',
    [
        'old'      => ['status' => 'open'],
        'new'      => ['status' => 'exported'],
        'metadata' => ['batch' => ['id' => 7, 'driver' => 'csv']],
    ],
    $invoice,   // persisted model
);
```

Anything you don't pass (actor, IP, URL, …) is resolved from the current request/console/queue context, exactly like a lifecycle event. Other manager methods: `log()`, `recordCustom()`, and `disabled(fn () => …)` to suspend auditing for a callback.

**Or map an application event** in config, and give the event the optional `ProvidesAuditPayload` contract so it can declare its subject:

```php
// config/audit-trail.php
'custom_events' => [
    App\Events\TeamMemberInvited::class => 'team.member-invited',
],
```

Event names are `module.action` by convention, must be non-empty, ≤255 chars and free of whitespace. The package never reflects into your event's properties — only what `auditPayload()` declares is considered, and even that is sanitized.

### Queued writes & batching

Turn on queueing so audit writes never sit in your request path:

```php
'queue' => [
    'enabled' => true,
    'queue' => 'audit',          // optional queue name
    'connection' => null,        // null = app default (must NOT be a sync driver)
    'tries' => 3,
    'backoff' => [10, 60, 300],
],
```

Optionally buffer snapshots in-process and flush them as one batch job:

```php
'queue' => [
    'enabled' => true,
    'batch' => ['enabled' => true, 'size' => 50, 'max_wait' => 10],
],
```

Batching only matters while queueing is on. Buffers flush on size, on age, and at process/worker/command boundaries, so nothing stalls or leaks across jobs. See [`docs/operations/queue-logging.md`](docs/operations/queue-logging.md).

### Multi-tenancy

Off by default. Turning it on activates capture-resolution **and** read isolation together:

```php
'tenant' => [
    'enabled' => true,
    'resolver' => App\Audit\CurrentTenantResolver::class,  // implements TenantResolver
    'column' => 'tenant_id',
    'include_null' => false,
],
```

Capture precedence: explicit `context['tenant_id']` → resolver → the subject model's own tenant attribute → `null`. Every read (list, model history, user activity, export, API) is scoped server-side; there is no client-supplied tenant filter. A record outside the caller's tenant is a **404, never a 403**.

### Restore / rollback (opt-in)

```php
'restore' => ['enabled' => true, 'confirm_phrase' => 'RESTORE'],
```

With this on, the dashboard shows a restore control and registers `POST /audit-trail/{audit}/restore` (gated by `permissions.restore`). It covers two shapes:

- **Undo an `updated` change** — revert the changed fields back to the entry's pre-change (`old_values`). The record's current state is verified against the entry's `new_values` baseline; if someone edited the same field after that entry, the restore is **refused with HTTP 409** rather than silently overwriting newer work.
- **Un-delete** — clear the trash timestamp on a `deleted` entry whose model uses `SoftDeletes`, and record a `restored` event. A hard-deleted (permanently gone) row is refused (422).

`created` entries are also refused — there is no prior state to roll back to.

#### How conflicts are detected

Before writing, the action locks the row (`SELECT … FOR UPDATE` on MySQL/PostgreSQL), re-reads the fields that would be restored, and compares each one against the entry's post-change snapshot through the same serializer that produced the original audit record. If any field has moved, the restore aborts atomically — no partial writes.

#### Transactional safety

The entire operation (conflict check → model write → audit event recording) runs inside a single `DB::transaction()`. If any step fails, everything rolls back; the record is never left in a half-restored state.

#### The rollback itself is audited

Every successful restore writes a new `restored` audit event with `metadata.restored_from` referencing the original log entry (id, event, timestamp, subject). The trail stays append-only — history is never hidden.

#### Field allowlist and sensitive-field protection

Only columns that satisfy **all** of these are restorable:
- Present in the entry's changed-fields list (or the model's `$fillable`).
- A real column-shaped name (rejects mutator paths, nested keys).
- Not the primary key, not `created_at`/`updated_at`.
- Not excluded or hidden by the `SensitiveFieldPolicy` (the same `exclude_fields`/`hidden_fields` config governs the restore path — a `password` or API token that was never stored can never be written back).

An optional `fields[]` selection on the form narrows the write further (selected-field restore); any requested name outside the approved set rejects the whole restore (422).

#### Authorization

The restore route requires a **separate** Gate ability (`audit-trail.restore` by default) distinct from `audit-trail.view`. This lets you give auditors read access while restricting rollback to senior roles. The route is CSRF-protected POST; guests are always denied (the read-only floor rejects non-safe methods).

### Export

`GET /audit-trail/export` streams CSV or JSON of the current dashboard query (same filters/search/sort). Configure with `export.*` (`enabled`, `formats`, `max_rows`, `permission_required`). Gated by `permissions.export` (or `view` when `permission_required = false`). See [`docs/export.md`](docs/export.md).

### Retention & privacy erasure

Retention ships **off**. Enable an automatic prune schedule:

```php
'retention' => [
    'enabled' => true,
    'days' => 90,
    'keep_forever_models' => [App\Models\Contract::class],
    'schedule' => 'daily',   // hourly|daily|weekly|monthly|null
],
```

Or run the commands by hand (always allowed, even with retention off):

```bash
php artisan audit-trail:prune                  # uses retention.days, prompts first
php artisan audit-trail:prune --days=30        # one-off window
php artisan audit-trail:prune --force          # unattended / scheduler form

# Right-to-erasure for one actor:
php artisan audit-trail:anonymize 42 --user-type="App\Models\User" --force          # keep rows, drop identity
php artisan audit-trail:anonymize 42 --user-type="App\Models\User" --delete --force # hard delete rows
```

Pruning deletes only rows strictly older than the cutoff, in chunks, honoring `keep_forever_models`. `anonymize` nulls the actor reference and replaces cached name/email with `[anonymized]`. Both are irreversible and confirm before acting. See [`docs/retention-and-privacy.md`](docs/retention-and-privacy.md).

### Alerts (webhook / email / Slack / Discord)

Off by default and inert until you add a matching rule **and** a channel. Delivery is always queued, so a slow endpoint can never block or roll back your business action. Payloads reuse the same masked, tenant-safe presentation as the dashboard.

```php
'alerts' => [
    'enabled' => true,
    'rules' => [
        ['event' => 'updated', 'model' => App\Models\Product::class,
         'fields' => ['price'], 'channels' => ['pricing-webhook']],
    ],
    'channels' => [
        'pricing-webhook' => [
            'driver' => 'webhook',
            'url' => env('AUDIT_ALERT_PRICING_URL'),
            'headers' => ['Authorization' => 'Bearer ' . env('AUDIT_ALERT_PRICING_TOKEN')],
        ],
        'ops-mail' => ['driver' => 'mail', 'to' => ['ops@example.test']],
    ],
],
```

Drivers: `webhook`, `slack`, `discord`, `mail`. Rule keys (`event`, `model`, `fields`, `tenant`) all must match (intersection); absent keys mean "any". A rule with no usable channel delivers nothing. **Never** commit URLs or tokens — resolve them from the environment at delivery time.

### Analytics & anomaly signals (opt-in)

```php
'analytics' => [
    'enabled' => true,
    'default_window_days' => 30,
    'max_window_days' => 92,
    'top_n' => 10,
    'anomalies' => [
        'unusual_ip' => ['enabled' => true, 'lookback_days' => 30],
        'unusual_time' => ['enabled' => true, 'from' => '22:00', 'to' => '06:00'],
        'unusual_volume' => ['enabled' => true, 'threshold' => 100],
        'unusual_behavior' => ['enabled' => true, 'lookback_days' => 30],
    ],
],
```

This adds one dashboard page (`/audit-trail/analytics`) with bounded widgets (most active users, most changed models, changes per day, failed events, top IPs) plus the four explainable counters above. These are plain `GROUP BY` / threshold counts over a bounded window — **not** a SIEM and **not** machine learning.

### Authentication audit (opt-in)

```php
'auth' => ['enabled' => true],
```

Attaches to Laravel's native `Login`, `Failed`, `Logout` and `PasswordReset` events and records `auth.login`, `auth.login-failed`, `auth.logout`, `auth.password-reset`. It never touches credentials, and a failed login for a nonexistent account writes no row (no account enumeration). Password/email/two-factor changes have no native event — dispatch your own and map it via `custom_events`.

### Annotations — comments & tags (opt-in, API-only)

Requires **both** `api.enabled` and `annotations.enabled`. Mounts inside the API group:

```php
'annotations' => [
    'enabled' => true,
    'comments' => ['max_length' => 2000],
    'tags' => ['allowed' => ['billing', 'security', 'content'], 'max_per_audit' => 10],
],
```

Reading needs `permissions.view_detail`; writing needs `permissions.annotate`. Unknown tags are refused; comment/tag text is stored raw and escaped on output.

### Integrity & archive (opt-in)

```php
'integrity' => ['enabled' => true, 'chain' => true, 'key' => env('AUDIT_TRAIL_INTEGRITY_KEY')],
'archive' => ['enabled' => true],
```

With `integrity.enabled`, every write stores an HMAC-SHA256 `checksum` chained to the previous row (tamper evidence — **not** legal certification). Verify and archive with:

```bash
php artisan audit-trail:verify                 # read-only checksum/chain check
php artisan audit-trail:archive --days=365     # idempotent COPY into {table}_archive (source rows kept)
```

### Approval workflow hook (opt-in)

Map your own workflow callback events; each recorded transition becomes one audit entry named `{event_prefix}.{state}` (`approval.requested`, `.pending`, `.approved`, `.applied`, `.rejected`):

```php
'approval' => [
    'enabled' => true,
    'adapter' => App\Audit\MyWorkflowAdapter::class,  // optional, implements ApprovalWorkflowAdapter
    'events' => [App\Events\ApprovalStateChanged::class],
],
```

### JSON API (opt-in)

```php
'api' => ['enabled' => true, 'prefix' => 'api/audit-trail', 'middleware' => ['auth', 'api'], 'pagination_limit' => 50],
```

Read-only GET operations under `/api/audit-trail`: `/logs`, `/logs/{id}`, `/model/{type}/{id}`, `/user/{type}/{id}`, `/export`, plus the annotation routes when enabled. No session, no CSRF — callers are authenticated principals of your auth stack. See [`docs/api/public-contracts.md`](docs/api/public-contracts.md).

### Filament edition (optional)

If you run a Filament v3 panel, register the plugin explicitly:

```php
// your Panel provider
$panel->plugin(\Hashox\AuditTrail\Filament\AuditTrailPlugin::make());
```

It reuses the same authorization, tenant and masking seams as the Blade dashboard. Requires `filament/filament ^3.0`. See [`docs/filament.md`](docs/filament.md).

### Dashboard menu helper

Drop the package's menu entry into your own navigation; it returns `null` when the viewer shouldn't see it:

```php
use function Hashox\AuditTrail\menu;

@if ($item = menu())
    <a href="{{ $item->url }}">{{ $item->label }}</a>
@endif
```

---

## Routes

**Dashboard** (registered when `enabled` + `dashboard.enabled` + `register_routes`):

| Method | URI | Name | Ability |
| --- | --- | --- | --- |
| GET | `/audit-trail` | `audit-trail.index` | view |
| POST | `/audit-trail/filters` | `audit-trail.filters` | view |
| GET | `/audit-trail/export` | `audit-trail.export` | export (or view) |
| GET | `/audit-trail/model/{type}/{id}` | `audit-trail.model-history` | view |
| GET | `/audit-trail/user/{type}/{id}` | `audit-trail.user-activity` | view |
| GET | `/audit-trail/analytics` | `audit-trail.analytics` | view (opt-in) |
| GET | `/audit-trail/{audit}` | `audit-trail.show` | view-detail |
| GET | `/audit-trail/{audit}/diff` | `audit-trail.diff` | view-detail |
| POST | `/audit-trail/{audit}/restore` | `audit-trail.restore` | restore (opt-in) |
| GET | `/audit-trail/assets/{file}` | `audit-trail.asset` | public (CSS/PNG) |

**API** (only when `api.enabled`): the same reads under `api.prefix`, named `audit-trail.api.*`, plus annotation routes when `annotations.enabled`.

---

## Artisan commands

| Command | Purpose |
| --- | --- |
| `audit-trail:publish` | Publish config / migrations / views / assets (`--tag=`, `--all`, `--force`). |
| `audit-trail:prune` | Permanently delete logs older than the retention cutoff (`--days`, `--force`). |
| `audit-trail:anonymize` | Erase one user's identity from audit logs (`--user-type`, `--delete`, `--force`). |
| `audit-trail:archive` | Copy retention-eligible logs into the archive table (`--days`). |
| `audit-trail:verify` | Verify checksums and the hash chain (`--from`, `--to`). |

---

## Testing the package itself

The full suite runs with no host application:

```bash
composer install
vendor/bin/phpunit --colors=always
```

---

## Documentation index

| Topic | File |
| --- | --- |
| Installation & upgrade | [`docs/installation.md`](docs/installation.md) |
| Configuration reference | [`docs/configuration.md`](docs/configuration.md) |
| Dashboard & theming | [`docs/dashboard-and-theming.md`](docs/dashboard-and-theming.md), [`docs/ui/theming.md`](docs/ui/theming.md) |
| Security & privacy | [`docs/security.md`](docs/security.md) |
| Custom events & manual actions | [`docs/custom-events.md`](docs/custom-events.md) |
| Export | [`docs/export.md`](docs/export.md) |
| Retention & erasure | [`docs/retention-and-privacy.md`](docs/retention-and-privacy.md) |
| Queue logging | [`docs/operations/queue-logging.md`](docs/operations/queue-logging.md) |
| Public API contracts | [`docs/api/public-contracts.md`](docs/api/public-contracts.md), [`docs/api/audit-trail.openapi.yaml`](docs/api/audit-trail.openapi.yaml) |
| Filament edition | [`docs/filament.md`](docs/filament.md) |
| Architecture decisions | [`docs/adr/`](docs/adr) |

---

## Security notes (the short version)

- Login is required by default; guest access is **off** and read-only when enabled.
- Secret field names are never stored, at any nesting depth (non-removable floor).
- Audit rows are write-once: no mass assignment, no `updated_at`.
- Cross-tenant or missing records answer **404**, never an existence-revealing 403.
- Failure mode defaults to `report`: a broken audit write never breaks your business action, but is reported exactly once.
- Never commit tokens, webhook URLs or integrity keys — use `env()`.

Full detail: [`docs/security.md`](docs/security.md).

---

## License

MIT © [hashox](https://github.com/hashox). Free to use, modify and redistribute.
