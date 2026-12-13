# Security and Privacy — hashox/laravel-audit-trail v1.0

- **Doc ID:** DOC-004
- **Status:** Accepted (with the v1.0 sign-off, `docs/releases/v1.0-sign-off.md`)
- **Date:** 2026-11-26
- **Ticket:** AT-019
- **Source requirements:** src.txt §21.6 (security docs), §14 (SEC-1…SEC-8), §15 (PRIV-1…PRIV-4), §12.2/§12.3, §23.2/§23.3, §22.1–§22.4
- **Read-me-first:** this package *stores* sensitive application data. The defaults
  are conservative, and the residual risk (who can read the table, how long rows
  live, what your legal basis is) belongs to the application owner — see §7.

## 1. Secure by default (SEC-1)

Out of the box, with no configuration and no host code:

| Default | Value | Consequence |
| --- | --- | --- |
| `dashboard.requires_login` | `true` | Anonymous requests never render the dashboard. |
| `dashboard.allow_guest` | `false` | There is **no** guest path to relax. |
| `dashboard.middleware` | `['web','auth']` | The framework auth middleware runs before any controller. |
| `dashboard.guest_ip_allowlist` | `[]` | Even if you flip the two switches above, an empty allowlist admits **no** guest. |
| `dashboard.read_only_for_guest` | `true` | Guests cannot perform non-safe methods. |
| `exclude_fields` | full SEC-2 list | Secrets are not persisted (see §3). |
| `hidden_fields` | FR-30 list | Those values are also absent from every page. |
| `user.store_system_user` | `false` | OS account names are not captured. |
| `api.enabled` / `retention.enabled` | `false` | No API surface; no destructive pruning job. |
| standalone `<meta name="robots">` | `noindex, nofollow` | Audit pages are not handed to crawlers. |

The conservative pair is enforced in code, not documentation: login is required
unless **both** `allow_guest = true` and `requires_login = false` are set
(`AuditConfig::requiresAuthentication()`), which
`AuditAccessControlTest::test_guest_mode_denies_when_conservative_pair_is_incomplete`
proves end to end.

## 2. Guest access — read the warning before enabling it

Enabling guest access publishes your change history — record identifiers, URLs,
IP addresses, actor names — to unauthenticated requests. Treat it as exposing a
read replica of your database to whoever holds the link.

If you enable it, do all of the following:

1. Set the pair deliberately: `dashboard.allow_guest = true`, `dashboard.requires_login = false`.
2. **Set a token** from the environment, never a committed literal:
   `'guest_access_token' => env('AUDIT_TRAIL_GUEST_TOKEN')`. Guests then must supply it via
   `?access_token=…`, the `X-Audit-Token` header, or `Authorization: Bearer …`.
3. **Set an IP allowlist** — exact IPs or CIDR ranges (`203.0.113.0/24`). An empty
   list denies everything; a `/0` entry and any unparseable entry never match.
4. Keep `read_only_for_guest = true`.
5. Terminate behind your own SSO/VPN or a WAF rule; `dashboard.middleware` exists for that.

Guarantees the code provides (all asserted in `tests/Feature/AuditAccessControlTest.php`):

- Comparison is `hash_equals` (constant time), and a denial **reveals nothing** — no
  records, no token echo, no distinction between "unknown token" and "no token".
- Missing and malformed tokens are rejected; valid tokens work from all three transports.
- `X-Forwarded-For` is honored only as far as the host's `TrustProxies` configuration
  allows, so a spoofed header cannot pass the allowlist.
- The read-only floor for guests cannot be unlocked by a host-registered ability
  ("guest read-only floor holds even if host grants guest abilities").
- The floor also covers the dashboard's own controls: the filter form's POST apply
  route (`audit-trail.filters`, owner decision 2026-12-12) is refused for a guest like
  any other POST, so a read-only guest is served the `GET` filter form instead and
  keeps no session state at all. The relaxation pair was never widened to let a
  package feature through — asserted by
  `TailwindDashboardTest::test_guest_under_the_read_only_floor_gets_a_get_filter_form`.
  A guest token presented **in the query** is preserved as a hidden input so their
  filter submit stays authorized, exactly as pager links already carry it; a token
  presented through a header is never reflected into markup.
- Authenticated users bypass the guest token/IP checks entirely (they are governed by §5).

## 3. Secrets are never stored (SEC-2, PRIV-1)

`sensitive names` are removed **before** the row reaches storage, at the sanitizer
seam inside the manager (PC-001 §2.1) — not at render time.

- Non-removable floor `SensitiveFieldPolicy::DEFAULT_EXCLUDED` = `password`,
  `password_hash`, `remember_token`, `api_token`, `access_token`, `refresh_token`,
  `secret`, `secret_key`, `credit_card_number` — exactly SEC-2's list.
- `config('audit-trail.exclude_fields')`, `models.<class>.except` and
  `Auditable::auditableExcept()` **extend** the floor; none of them can shrink it
  (`test_sec2_floor_cannot_be_removed_by_configuration`).
- Matching is exact case-insensitive or a whole-name `*`/`?` glob — **no** implicit
  substring, so `secretary_name` survives while `*token` catches `api_token`.
- Applied at every nesting depth, including inside JSON-string column values:
  a blocked top-level key is dropped, a blocked nested key becomes
  `[filtered:***]` (fail-visible shape, value gone).
- URLs are captured with query values redacted for a second floor:
  `token`, `code`, `state`, `signature`, `password`, `*_token`, `*_secret`, plus your
  `user.url_redact_query_keys` (IPv6 included; `user.store_*` toggles drop values
  even when a caller passes them explicitly).
- Nothing is logged on the failure path: the report-shaped
  `AuditWriteException` carries context metadata only, never row contents
  (`AuditStorage` contract note, ADR-0003 §6).

If your application has fields beyond these defaults (payment handles, national
identifiers, medical attributes), add them to `exclude_fields` — the floor is a
floor, not a complete inventory of your data.

## 4. Hidden and masked fields (SEC-3, FR-30/FR-31)

| List | Effect |
| --- | --- |
| `hidden_fields` | Absent from list, detail, diff **and** raw JSON. The shipped default is the FR-30 set (`DEFAULT_EXCLUDED` minus the generic `secret`) and is itself a non-removable display floor. |
| `masked_fields` | Rendered through the documented masking step (Support\ValueMasker): `a***@example.com` (email), `+94*******` (phone), `**** **** **** 1234` (card), `************` (default, fixed-width so neither the value nor its length leaks). Null/boolean values pass through and nested structures keep their shape. Strategies are configurable per name. |

Precedence is `exclude` > `include` > `hidden` > `masked`, so a masked name can
never re-admit an excluded one. An override path
(`Audit::displayWithHiddenMasked()`, `$allowHiddenOverride = true`) reveals hidden
fields **masked only, never raw**, and still removes SEC-2 excluded names — the
dashboard's default display methods do not enable it.

## 5. Permission enforcement (SEC-4, PERM-1…PERM-5)

Every dashboard read goes through one seam, `Hashox\AuditTrail\Support\AuditGate`,
which maps an action to the configured §12.3 ability name:

| Action | Config key | Default ability | Enforced by |
| --- | --- | --- | --- |
| view list | `permissions.view` | `audit-trail.view` | `audit-trail.authorize:view` + `AuditListRequest::authorize()` |
| view detail | `permissions.view_detail` | `audit-trail.view-detail` | `audit-trail.authorize:view_detail` (independent of `view`) |
| view diff | `permissions.view_detail` | `audit-trail.view-detail` | same |
| delete | `permissions.delete` | `audit-trail.delete` | `AuditLogPolicy::delete()` via the gate — no v1.0 UI calls it |
| export | `permissions.export` | `audit-trail.export` | `audit-trail.authorize:export` route middleware (AT-025, v1.1) **and** an `AuditGate` re-assert inside `ExportAuditController`, so a §11.7 host-mounted route cannot skip it; a guest is always denied (PERM-5) |
| restore / rollback | `permissions.restore` | `audit-trail.restore` | `audit-trail.authorize:restore` + action re-assert, registered only while `restore.enabled` (AT-023, opt-in off). The list page's row-level Rollback control is a **link** into the detail panel, so it adds no second write surface; the views hide it whenever the ability is denied or the visitor is a read-only guest |
| manage settings | `permissions.settings` | `audit-trail.manage-settings` | policy methods present; no settings route (§22.3) |

Semantics that matter for a host integrating a real permission package:

- **Gate only when defined.** The package probes whether the ability exists
  (`defines()`/`before()` inspection) and only then consults it; an undefined
  ability never causes a denial and is never bare-called (which would raise a
  `TypeError` through the policy). Result: an authenticated user passes with no
  gate configured, and `spatie/laravel-permission`-style gates plug in unchanged.
- `permissions.enabled = false` skips the ability check but **not** the login wall.
- `AuditGate` is the only authorization decision point; controllers do not
  re-implement it, and the menu helper funnels through the same seam.

**Deletion rollback (owner decision 2026-12-12).** A `deleted` entry whose subject
uses `SoftDeletes` may be rolled back, under the same switch, ability, CSRF token and
typed confirm phrase as a version restore — no second write surface and no wider
door. The row is re-read `withTrashed()` under `lockForUpdate()` inside one
transaction and must still exist (404), still be trashed (409), and still carry the
trash timestamp the entry captured when it captured one (409 — the record was deleted
again since). The write clears `deleted_at` and nothing else: no captured value is
rewritten, no row is ever re-created from a snapshot, so a hard-deleted record stays
deleted (422) and a `created` entry is never rolled back (422). A submitted `fields`
selection is refused (422) rather than silently ignored, since an un-delete writes no
field. The authoritative `restored` entry is written in the same transaction with the
model's own auditing suppressed for the save, so one rollback yields exactly one entry
(the suppression is trait-only: a config-registered non-trait model can still emit an
observer `updated` row alongside it, the caveat AT-023 already documents).

**Version undo (owner decision 2026-12-12, "Undo = revert to previous values").** An
`updated` entry's rollback **undoes** the captured change rather than replaying it:
it writes each restorable field back to the entry's `old_values` (the pre-change
state) under the same switch, ability, CSRF token and typed confirm phrase — no
second write surface. It is a strictly guarded overwrite: the row is re-read under
`lockForUpdate()` inside one transaction and must still hold the post-change
baseline captured in `new_values`, otherwise the undo is refused (409) and nothing
is written, so a newer edit is never clobbered. A field is reverted only when it is
captured on BOTH sides of the entry, survives the SEC-2 sensitive-field policy and
the AT-036 include narrowing, and is not a key or timestamp column; the record's own
auditing is suppressed for the save and one authoritative `restored` entry is written
in the same transaction. `created` entries and hard-deleted subjects stay refused.

## 6. Output safety and read-only logs (SEC-5, SEC-7)

- **Escaping.** Audit values are attacker-influenced data (a user can put `<script>`
  in a profile field). Every sink escapes: Blade `{{ }}` in both themes, the
  presenter's plain-string output, the diff component and the raw JSON viewer.
  Tested with HTML/script payloads per sink and with a `{{ }}`-injection payload
  round-tripped through capture → storage → render.
- **No mass assignment (SEC-5).** `Audit::$fillable = []`, so request arrays can
  neither create nor edit audit rows; the only in-package hydration is
  `Audit::newFromEvent()`. `AuditLogPolicy::create()` and `update()` hard-deny.
  The table has no `updated_at` column — rows are write-once by construction.
- **Injection.** Sort keys resolve through an allowlist, filters through a fixed
  key set and value-pattern validation (`FIELD_PATTERN`, `MODEL_PATTERN`, strict
  `YYYY-MM-DD`), `LIKE` wildcards are escaped, and page sizes are bounded — a raw
  SQL fragment never reaches the query (`AuditQueryTest`).
- **Transactions and failure mode.** Sync writes join the consumer's transaction,
  so a rolled-back business change leaves no audit row; the default
  `failure.mode = 'report'` keeps the business mutation and reports exactly once.
  Choose `strict` only where "no unaudited write" outranks availability
  (ADR-0003 §2, `AuditCaptureTest`).

## 7. Privacy ownership and GDPR (PRIV-1…PRIV-4, §21.6)

**The application owner carries the compliance responsibility (PRIV-2).** This
package provides mechanisms; it does not provide a lawful basis, a DPA, a record of
processing, a privacy notice, or any certification. Before processing EU/UK personal
data you must, as controller:

- establish a lawful basis and document it (legitimate interest for security
  auditing is common but not automatic), and state it in your privacy notice;
- apply **data minimization (PRIV-1)** to your own configuration: audit only the
  models you need, narrow with `include_fields` / `models.<class>.only`, extend
  `exclude_fields`, and turn off context you do not need
  (`user.store_ip`, `store_user_agent`, `store_url`, `store_system_user`);
- set a **retention period (PRIV-4)**. In v1.0 the `retention.*` config keys are
  inert and **no pruning command ships**: enforce retention operationally —
  `AuditStorage::deleteByUser()`, a scheduled job of your own, or a database
  lifecycle policy. Do not read `retention.enabled = true` as "compliance achieved";
  it does nothing in v1.0;
- support **erasure (PRIV-3)**. The storage contract ships both documented options,
  programmatically, in v1.0: `deleteByUser($id, $type)` (hard delete) and
  `anonymizeByUser($id, $type)` (nulls `user_id`/`user_type`, replaces
  `user_name`/`user_email` with `[anonymized]`, keeps the event). Both scope to the
  configured table. There is **no admin UI or artisan command** for erasure in
  v1.0 — plan for that in your own operations, and remember that rows can also
  contain personal data in `old_values`/`new_values`, which erasure of the actor
  reference does not remove.

IP addresses, user agents and URLs are personal data in most jurisdictions and
**are** part of an export. Since v1.1 (AT-025) the dashboard can move that data
out of the application as CSV/JSON, so treat `audit-trail.export` as a data
transfer: grant it deliberately, keep `user.store_ip` / `store_user_agent` /
`store_url` off unless the audit trail needs them (§7 of `docs/configuration.md`),
and remember the export inherits the `exclude_fields` / `hidden_fields` /
`masked_fields` floors (`docs/export.md` §7) — it is not a path around them. A
bulk/queued export facility still does not exist: rows leave only through the
bounded, permission-checked download.

## 8. Tamper detection is optional, future, and not a certification (SEC-8)

SEC-8 describes an **advanced optional feature** for a future version: generate a
checksum/hash per audit entry and optionally chain hashes for tamper detection.

v1.0 position, stated plainly:

- The `audit_logs` table has a nullable `checksum` column and **nothing writes to
  it**. It exists so a later additive migration is not required.
- There is no hashing, no HMAC, no key management, no chain, and no verification
  command in v1.0.
- Even when implemented, a checksum or hash chain is an **integrity-evidence
  aid**: it can reveal that a row was modified *if* the attacker did not also
  recompute the chain, and its trustworthiness depends entirely on your database
  permissions, key custody and backup isolation. It is **not** a legal
  certification, an immutable/audit-grade record, a WORM archive, a non-repudiation
  mechanism, or evidence admissible anywhere by virtue of existing.
- Do not market or describe v1.0 (or a future hash-chain release) as "tamper-proof",
  "tamper-evident certified", "compliant with X", or "legally binding". Protecting
  the table requires database-level controls you own: a dedicated least-privilege
  DB role, no write access from the application user beyond `INSERT`/`SELECT` if you
  can arrange it, backups with independent retention, and access logging on the
  database itself.

## 9. Operational checklist before production

1. Define `audit-trail.view` and `audit-trail.view-detail` abilities behind real roles.
2. Keep `allow_guest = false`; if you must open it, apply every item in §2.
3. Add your domain's secret field names to `exclude_fields` (the floor is not your inventory).
4. Decide `failure.mode` explicitly and wire `logging.channel` to a monitored channel.
5. Put a retention rule in your own scheduler until the v1.1 retention feature lands.
6. Confirm your privacy notice covers audit logging, IP capture and actor identity.
7. Restrict `audit_logs` database privileges; the app role does not need `UPDATE`/`DELETE` on it.
8. Verify the deployed combination you actually run (PHP × Laravel × driver) is one the CI matrix executes.
