# Filtered CSV / JSON export (AT-025, v1.1)

Covers EXP-1…EXP-4 (§8.7), PERF-6 (§16), the §12.8 `export.*` keys and the
§22.2 v1.1 scope line. Read alongside `docs/configuration.md` §7–§8 (key
defaults) and `docs/security.md` §5/§7 (permission and privacy floors).

## 1. What shipped, and what did not

| Claim | Status |
| --- | --- |
| CSV and JSON downloads of the audit log | **Implemented** (`src/Actions/ExportAuditLogs.php`, `src/Http/Controllers/ExportAuditController.php`, `GET /audit-trail/export`). |
| The export honors the dashboard's search / filters / sort | **Implemented** — it consumes the same `AuditLogQuery` instance the list page builds (EXP-2, §3). |
| `XLSX` | **Not implemented.** Naming it in `export.formats` does not make it available; the request is rejected (§2). No spreadsheet library was added to the dependency graph. |
| Queued / large export, email delivery, saved export jobs | **Not implemented** (EXP-4 is explicitly "in future"). Export is a synchronous, bounded download of at most `ExportAuditLogs::HARD_MAX_ROWS` rows (§4). |
| An "Export" button in the dashboard themes | **Implemented** (AT-026) — both list pages render the shared `<x-audit-trail::export-form>` component (`resources/views/components/export-form.blade.php`): permission-aware (the §5 seam, evaluated server-side so denied users get no markup), format options limited to the §2 allowlist, and the current search/filter/sort state carried as hidden inputs so the download matches the visible table (EXP-2). An empty result set renders a status message instead of the form. Since the owner decision of 2026-12-12 (ADR-0004 addendum item 5) the list state rides the session rather than the query string, so the component takes it through its `state` prop (`:state="$filters + ['sort' => $sort]"`, i.e. the state the controller resolved for the visible table) and falls back to it per parameter whenever the query string carries nothing; an explicit query parameter still wins, which keeps a shared filtered export link working. The export request itself stays a `GET` — it is a download, not a state change. |

## 2. Formats (EXP-1, AC1)

`ExportAuditLogs::IMPLEMENTED_FORMATS` is `['csv', 'json']`. The accepted set is
the intersection of that constant with your configured `export.formats`, so a
config list cannot advertise a format the build does not have:

```php
// config/audit-trail.php (§12.8 defaults)
'export' => [
    'enabled' => true,
    'formats' => ['csv', 'json'],
    'max_rows' => 5000,
    'permission_required' => true,
],
```

| Request | Result |
| --- | --- |
| `?format=csv`, `?format=json` | 200 + attachment (§6). |
| `?format=` omitted | `csv`, the documented default. |
| `?format=xlsx` (or `pdf`, …) | 422 `format` — "The requested export format is not supported.", even when listed in `export.formats`. |
| `?format=json` while `export.formats = ['csv']` | 422 `format` — "The export format is not enabled in this application." The two cases get different messages on purpose: one is missing config, the other is a missing feature. |
| `export.enabled = false` | No `audit-trail.export` route at boot, and the action aborts 403 at request time, so a **stale route cache** cannot keep it reachable (§11.7 host-mounted routes included). |

A rejected request writes **no body bytes**: the format verdict, the row count
and the row budget are all computed before the stream starts, so a failure
renders as a normal 422/403 page instead of a half-written download.

## 3. Same query as the dashboard (EXP-2, AC2)

`ExportAuditController` type-hints the very `AuditListRequest` the list page
uses, and hands `$request->auditQuery()` to the action:

```php
return $this->export->handle(
    $request->auditQuery(),   // search + UI-3 filters + UI-4 sort, already validated
    $format,
    $request->filters(),      // echoed into export meta only
    $requestedRows,
);
```

Consequences worth relying on:

- No filter, sort or search parameter is re-interpreted for export, so an export
  **cannot** drift from the table the user was looking at. The package contains
  no second `where` builder for exports.
- The list page's validation failures are the export's failures: an impossible
  date (`2026-02-30`), a non-allowlisted `sort`, an out-of-bound `per_page` or a
  bad `source` is a 422 before any SQL runs (`AuditLogQuery`, AT-013).
- Accepted parameters: the whole `AuditLogQuery::schema()` vocabulary — `search`,
  `date_from`, `date_to`, `user_id`, `model`, `events[]`, `ip`, `url`, `field`,
  `source`, `guard`, `sort` — plus `format` and the export-only `rows` (§4).

## 4. Row budget and memory (PERF-6, AC4)

| Control | Value | Notes |
| --- | --- | --- |
| `export.max_rows` | default `5000` (§12.8) | The ceiling for one export. |
| `ExportAuditLogs::HARD_MAX_ROWS` | `50000`, frozen class constant | The safe cap: a larger `export.max_rows` is **clamped down**, never honored. §12.8 names no cap key, so the ceiling follows the AT-013 `MAX_PER_PAGE` precedent (a constant) instead of inventing config surface. |
| `?rows=N` | optional | May only **lower** the budget for one request (`min(configured, N)`, floor 1). It can never raise it. |
| `ExportAuditLogs::CHUNK_SIZE` | `500` rows per read | Rows are fetched slice by slice (`offset`/`limit` over the sorted predicate) and each row is serialized and released before the next slice, so peak memory tracks the chunk, not the result set. |
| Response | `StreamedResponse` | The document is written chunk by chunk rather than buffered into one string. |

Truncation is announced, never silent:

- JSON: `meta.total_matching`, `meta.exported`, `meta.max_rows`, `meta.truncated`.
- CSV: a final comment record `# truncated: true, total matching: N, exported: N, max rows: N`.
- Both: the `X-Audit-Export-Truncated` (`true`/`false`) and `X-Audit-Export-Rows`
  response headers, so a client can detect a partial file without parsing it.

To export more than the cap, narrow the filter window (typically `date_from` /
`date_to`) and run several exports; the announcement fields tell you how much you
missed. Bulk/queued generation is a v1.2-scale decision, not a config flag.

## 5. Authorization (EXP-3, AC3)

Three independent layers, all reading the same `AuditGate` seam:

1. **Group middleware** — `web`, `auth`, `audit-trail.guest`: an unauthenticated
   visitor is redirected (or, with the §12.2 guest relaxation pair, refused)
   before the action runs.
2. **`audit-trail.authorize:{export}`** route middleware, using
   `permissions.export` (default ability `audit-trail.export`). The ability name
   is configurable; an ability the host never registers is treated as "not
   gated" (the package's gate-only-when-defined rule), so a default install is
   not locked out.
3. **The controller's own re-assert** for the acting user, because §11.7 method 3
   lets a host mount `ExportAuditController` on its own route without the alias.
   A **guest is always refused**: `export` is in `AuditGate::DESTRUCTIVE_ACTIONS`,
   so the `read_only_for_guest` floor denies it even when `dashboard.allow_guest`
   opens the list pages (PERM-5/SEC-6).

**Bounded decision — `export.permission_required = false`.** §12.8 describes the
key as "require export permission", not "export without authorization". With the
key off the route alias and the controller check fall back to the configured
**`view`** ability instead of dropping the check: turning off the dedicated
export permission can never grant access the dashboard itself would deny. The
strictest-secure reading of an under-specified key; a host that wants the
opposite semantics should define its own route and gate.

## 6. Output shape (AC5)

Deterministic per format — one fixed content type, one column order, one line
ending, one filename shape:

| Format | `Content-Type` | Shape |
| --- | --- | --- |
| `csv` | `text/csv; charset=UTF-8` | RFC 4180: CRLF record separator, minimal quoting, `""` escaping, header row of `ExportAuditLogs::COLUMNS`. |
| `json` | `application/json; charset=UTF-8` | `{"meta": {...}, "data": [ {…}, … ]}`, pretty-printed, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR`. |

`Content-Disposition: attachment; filename="audit-trail-<Ymd-His UTC>.<format>"` —
derived from the clock and the validated format only, never from client input
(no header injection, no caller-chosen name). `Cache-Control: no-store, private`
and `Pragma: no-cache` accompany every download.

`ExportAuditLogs::COLUMNS` is the §13.1 column order, with two deliberate
omissions: `checksum` and `tenant_id` are unwritten seams in this release, and
exporting an always-empty column would advertise behavior that does not exist.

```
id, entry_uuid, event, auditable_type, auditable_id, user_id, user_type,
user_name, user_email, guard, source, method, url, ip_address, user_agent,
request_id, changed_fields, old_values, new_values, metadata, created_at
```

Structures (`changed_fields`, `old_values`, `new_values`, `metadata`) are
JSON-encoded inside their CSV cell, so a stored comma or newline stays one
field. `created_at` renders as `Y-m-d H:i:s`; JSON row objects keep the same
21-key order as the CSV header, so the two formats are interchangeable.

## 7. Privacy floor in export (FR-30/FR-31, SEC-2/SEC-3, AC5)

Every row is serialized through `Audit::rawJson()` — the AT-010/AT-022 display
seam the detail and diff pages use — and never from raw columns:

- `exclude_fields` names are absent from `old_values` / `new_values` /
  `metadata` (nested occurrences become `[filtered:***]`);
- `hidden_fields` names are absent by default and masked when an explicit
  override is in play — never raw;
- `masked_fields` values carry the package mask (`a***@domain`, `+94*******`,
  `**** **** **** 1234`, fixed-width generic otherwise).

A CSV cell has no Blade escaping to protect it, which is exactly why the
sanitizer runs before serialization rather than the other way round.

Two export-specific hardenings:

- **Spreadsheet formula injection.** A scalar cell whose first character is
  `=`, `+`, `-`, `@` or TAB is prefixed with `'`, and CR/LF/NUL are stripped from
  scalar cells, so a stored value cannot execute as a formula or forge an extra
  record in Excel/Sheets/LibreOffice.
- **No secrets in logs or names.** The export writes no log entries of its own,
  never derives a filename from user input, and carries only the §12.8-configured
  columns; nothing here bypasses the masking floors to "make export easier".

Note the consequence for privacy operations: `ip_address`, `user_agent` and `url`
**are** part of the export, so an export moves personal data out of the
application. Restrict `audit-trail.export` accordingly (SEC-7, `docs/security.md`
§7) and keep `user.store_ip` / `store_user_agent` off unless you need them.

## 8. Reusing the seam

```php
use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\Queries\AuditLogQuery;

$action = app(ExportAuditLogs::class);          // container-resolved, no binding needed

// (a) The download response — what the route returns.
$response = $action->handle(
    (new AuditLogQuery())->search('Invoice')->filters(['events' => ['updated']])->sort('oldest'),
    'csv',
    ['events' => ['updated']],                   // metadata echo only
    1000,                                       // optional per-request row budget
);

// (b) The same bytes as a string, for a host writing to storage or a test.
$document = $action->document(new AuditLogQuery(), 'json');

// (c) One row in export shape, already sanitized and column-ordered.
$row = $action->row($audit);                     // array<string, mixed>, COLUMNS order
```

`AuditLogQuery::toBase()` is the read-only escape hatch the action uses, so the
query object stays the single place filter/search/sort semantics live.

`Contracts\AuditExporter` (§2.5 of `docs/api/public-contracts.md`) is still
**reserved**: AT-025 shipped a concrete internal action rather than binding that
interface, because the spec's `export(Collection $rows)` signature would pull the
whole capped result set into memory — the opposite of the PERF-6 requirement.
Introducing a format-plugin contract is a separate decision for a later release.

## 9. Evidence

`tests/Feature/AuditExportTest.php` (24 tests) is the acceptance record: AC1
format acceptance/rejection including a configured-but-unimplemented `xlsx`;
AC2 id-sequence equality against the dashboard's own `AuditListRequest` through a
probe route, for search, user, model, ip, source and sort; AC3 the configured
ability, a renamed ability, the unauthenticated redirect, the guest read-only
denial, the `permission_required = false` fallback and the disabled-switch
non-route; AC4 the 5000 default, clamping at `HARD_MAX_ROWS`, announced
truncation and the 600-row cross-chunk ordering; AC5 hidden/masked protection in
both formats, fixed column order, byte-identical repeats, CRLF discipline and the
formula/separator neutralization. Frozen v1.0 inventories superseded:
`ServiceProviderTest`, `ConfigPublishingTest`, `AuditAccessControlTest`,
`AuditDashboardRoutesTest`, `RestoreAuditTest`.
