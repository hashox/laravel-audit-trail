# ADR 0006 — Integrity Hash Chain and Archive Storage Contract

- **ID:** ADR-0006
- **Status:** Proposed
- **Date:** 2026-12-10
- **Ticket:** AT-039 (Release v2.0, Priority P2)
- **Prerequisites:** AT-008/ADR-0002 (schema, storage contract, migration
  rules — binding here), AT-012 + ADR-0003 (sync capture/persist and failure
  semantics), AT-021 (queued writes, `entry_uuid` idempotency), AT-029
  (retention pruning and privacy erasure), AT-038 (opt-in batch writes)
- **Source requirements:** src.txt SEC-8 (optional tamper detection), §13.1
  (`checksum` column), §18.15 (tamper-proof hash chain), §18.16 (archive
  logs), §22.4 (v2.0 scope)
- **Blocks:** nothing outside this ticket; the archive table and the
  integrity service become the seam any later external-archive driver
  (JSON file / CSV / S3 — explicitly **unclaimed** here, §18.16) extends.

## Context

§22.4 puts "tamper-proof hash chain" and "archive storage" in v2.0. SEC-8
frames both as **advanced optional features**: generate a checksum per audit
entry and optionally chain hashes for tamper detection. §13.1 already ships a
nullable `checksum` column in the frozen base stub — inert until now: no
package code computes, reads or verifies it. §18.15 asks that each log can
include the hash of the previous log; §18.16 lists four archive targets
(separate database table, JSON file, S3, CSV export).

Four facts were undefined and blocking:

1. **Canonicalization.** A checksum is only verifiable if the byte string it
   was computed over can be reproduced exactly — at write time from the
   in-flight attributes and later from what the database driver reads back.
   Drivers differ (SQLite returns native ints, MySQL PDO returns numeric
   strings; JSON columns round-trip through driver storage; `created_at`
   formatting varies), so a naive `json_encode` of the raw row is not stable
   across runtimes (ticket risk "canonicalization differs across runtimes").
2. **Chaining and concurrency.** A hash chain is a sequential structure; the
   write seam is concurrent (multiple requests, queue workers, batch jobs).
   Without a fixed ordering and locking rule, concurrent writes produce
   ambiguous chains (ticket risk "concurrent writes break chain ordering").
3. **Legacy and legitimately-mutated rows.** Installs predate the feature
   (NULL checksums), and PRIV-3 seams (`anonymizeByUser`, `deleteByUser`) plus
   retention pruning **legitimately** mutate or remove rows after the fact.
   Verification that cannot tell "legacy", "privacy operation" and "attack"
   apart is unusable.
4. **Archive semantics.** §18.16's only in-scope target is the separate
   database table. Whether archiving moves or copies rows, how retries avoid
   duplicates (ticket risk "archive retries duplicate records"), and whether
   archived rows stay reachable through the storage contract and the privacy
   seams were all open.

**Standing framing (AC6, SEC-8):** checksums produced under this ADR are
**optional tamper evidence, not legal certification**. They raise the cost of
undetectable modification for anyone without the HMAC key; they are not
signatures, not non-repudiation, and not admissible proof on their own.

Owner-confirmed decisions (this ticket, before writing): runtime-migration
placement (`database/migrations-runtime`, PC-001 §6 — the ticket's proposed
`database/migrations/0003_…` path conflicts with the frozen "only the base
stub ships there" invariant); live write-path chaining inside
`DatabaseStorage::writeMany()` (not backfill-only); a dedicated read-only
`audit-trail:verify` command as the operator surface for AC3; expanded file
budget (6 new + 6 housekeeping edits) per the AT-029 precedent.

## Decision

### 1. Feature gates and defaults (AC1)

New `audit-trail.*` config keys, all registered in `AuditConfig::SPEC_DEFAULTS`:

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `integrity.enabled` | bool | **false** | Master switch for checksum computation and chaining. While false the write path is byte-for-byte unchanged and `checksum` stays NULL. |
| `integrity.chain` | bool | **true** | While `integrity.enabled`, link each digest to the previous row's checksum (§18.15). `false` degrades to standalone per-row checksums (SEC-8's unchained option); the prev token is then always the genesis constant. |
| `integrity.key` | string\|null | **null** | Optional dedicated HMAC key, resolved from the host environment (`env('AUDIT_TRAIL_INTEGRITY_KEY')` — placeholder only, never a committed literal). `null` derives a key from `app.key` (§3). |
| `archive.enabled` | bool | **false** | Master switch for the archive path. While false `audit-trail:archive` refuses to run (fail-closed) and no archive write ever happens. The archive *table* may still exist (schema is inert, like `entry_uuid` before AT-021). |

Both features are **disabled by default** and independent of each other:
archiving works on unhashed rows, and chaining works without archiving. The
master `enabled` switch still governs everything (a disabled package writes
nothing at all, so there is nothing to hash).

### 2. Canonicalization — `AT-CANON-1` and the chain columns (frozen)

Two stored columns carry the evidence, both written only while
`integrity.enabled` is true:

- `checksum` — the frozen §13.1 column: the row's own digest
  `H(content, prevToken)`.
- `prev_hash` — **one additive nullable `string(64)` column**, added to the
  audit table by the same package-owned runtime migration as the archive
  table (`database/migrations-runtime/2026_12_10_000001_add_integrity_and_archive_tables.php`,
  ADR-0002 §5, `entry_uuid` precedent, `Schema::hasColumn`-guarded).
  It stores the prev token the digest was computed with — the recorded chain
  link itself — which is what makes a deleted or edited predecessor
detectable at verification time (§6): without it, a broken link is
indistinguishable from altered content once the predecessor row is gone.

**Bounded decision:** the publishable base stub in `database/migrations/` is
**not** edited — it stays byte-identical to the frozen AT-021 surface (PC-001
§6, ServiceProviderTest asserts the exact file list). Consumers with
`audit-trail.migrations.load = false` create the `prev_hash` column and the
archive table themselves (documented, ADR-0002 §5 rule).

The digest input is a single canonical string, reproducible from the write-time
attribute array **and** from the stored row on every ADR-0001 §2 driver:

```
canonical = "at1|prev:{prevToken}|" . canonicalJson
```

- `at1` — canonicalization version token. Any future change to these rules
  bumps the token; verification treats a stored digest as opaque and always
  recomputes under the **current** rules (a token change therefore requires
  `rechain()`, §6).
- `prevToken` — the row's recorded predecessor digest: the value stored in
  `prev_hash` (write time: the chain head's `checksum` resolved under the §5
  lock). The genesis constant `str_repeat('0', 64)` substitutes for a
  NULL/empty token — no previous row, an unhashed predecessor, or
  `integrity.chain` false (then `prev_hash` is always stored NULL).
- `canonicalJson` — `json_encode` of an **ordered map** over the frozen column
  list below, with flags `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE |
  JSON_THROW_ON_ERROR` (no pretty-print, no other flag):

  ```
  user_id, user_type, user_name, user_email, auditable_type, auditable_id,
  event, old_values, new_values, changed_fields, ip_address, user_agent, url,
  method, source, request_id, guard, tenant_id, metadata, entry_uuid,
  created_at
  ```

  `id` is excluded (unknown before insert; the chain order *is* the id order,
  §4), `checksum` is excluded (the digest cannot cover itself) and `prev_hash`
  is excluded (it travels as the `prevToken`, where editing it is detectable
  through both the content recompute and the link check, §6).

Value normalization, applied identically at write time and verification time:

- **JSON columns** (`old_values`, `new_values`, `changed_fields`, `metadata`):
  decoded to a PHP array when stored/read as a string, then **recursively
  key-sorted** (`ksort`, `SORT_REGULAR`; list order is preserved because list
  keys are already ascending), then re-encoded by the canonical `json_encode`
  above. Absent/NULL stays NULL. This makes the digest independent of driver
  JSON storage details and of key-insertion order.
- **`created_at`**: parsed via Carbon (accepts Carbon instances, `Y-m-d H:i:s`
  and ISO-8601 strings) and re-formatted as `Y-m-d H:i:s` **without timezone
  conversion** — the stored wall time is the evidence, converting it would
  make verification depend on the verifying runtime's timezone. Unparsable or
  NULL stays NULL.
- **Every other column**: NULL stays NULL; any other scalar is cast to
  `(string)`. This erases the int-vs-numeric-string difference between
  drivers (SQLite native ints vs PDO strings) — the single most likely source
  of cross-runtime digest drift.

The digest itself: `checksum = hash_hmac('sha256', canonical, key)` — 64
lowercase hex characters, stored in the frozen §13.1 `checksum` column
(`string(255)` in the stub, ample). **The algorithm is fixed to
HMAC-SHA256 with no config surface** (AC2): a configurable algorithm invites
downgrade and cross-install verification drift, and plain SHA-256 without a
key would let anyone who can write to the table recompute matching digests —
which is exactly the attacker model tamper evidence exists for.

### 3. Key handling (frozen)

- Effective key = `integrity.key` when a non-empty string, else the derived
  key `hash('sha256', 'hashox/laravel-audit-trail|integrity|v2|' . config('app.key'))`.
- The key is **secret material**: it is never logged, never included in an
  exception message, verification output, or the archive; config comments and
  docs use `env()` placeholders only (ticket safeguard).
- **Rotation is not supported in v2.0**: changing `integrity.key` (or
  `app.key` while no dedicated key is set) invalidates every stored digest —
  verification will report mismatches until `rechain()` runs under the new
  key. Hosts that must rotate re-chain deliberately and log the administrative
  act themselves (§6 warning).
- Losing the key loses verifiability (digests cannot be recomputed); this is
  documented as an operational responsibility, mirroring the ADR-0003 §6
  reporting-channel ownership split.

### 4. Chain ordering (frozen)

- **One global chain per audit table, ordered by ascending `id`** (insertion
  order on every supported driver — `id` is the auto-increment primary key).
  Not per-tenant, not per-model: tenant-scoped chains are a possible future
  extension and would change `prevToken` resolution — explicitly out of scope.
- The prev token for a new row is the stored `checksum` of the **highest-id
  row that exists at insert time** (NULL → genesis), resolved under the lock
  in §5 and persisted with the row as its `prev_hash`. Rows removed later
  (prune, PRIV-3 delete) are simply absent: the chain continues from the
  highest surviving row, and verification reports the successor row as a
  broken link (§6) until an administrator re-chains.
- Queued and batch writes chain at **worker** time (when the row is actually
  inserted), never at capture time — a queued snapshot cannot know its
  predecessor. The `entry_uuid` idempotency rule is unchanged: a duplicate
  delivery inserts nothing **and does not advance the chain**.

### 5. Concurrency (frozen)

While `integrity.enabled` is true, `DatabaseStorage::writeMany()` — inside its
existing per-batch transaction — resolves the chain head with a locking read:

```sql
select checksum from {table} order by id desc limit 1 for update
```

(`lockForUpdate()`; on engines without row-level locks — SQLite — the
engine-level write lock serializes writers anyway.) Effects, fixed here:

- Concurrent audit inserts **serialize on the chain head** for the lifetime of
  the enclosing transaction (which, per ADR-0003 §4, may be the consumer's
  business transaction). This is the accepted cost of a sequential evidence
  chain; batch mode (AT-038) amortizes it over many rows per lock.
- A batch inserts its rows chaining within the one held lock, so a batch is
  never interleaved into another writer's chain segment.
- **Empty-table race**: two concurrent first-ever inserts can both chain from
  genesis; verification flags the successor as a broken link and `rechain()`
  repairs it. Accepted: it can only occur while the table is empty, and the
  failure is detectable — never silent.
- While `integrity.enabled` is false, **no locking read is issued at all** and
  the write path stays byte-for-byte the AT-038 shape (AC1).

### 6. Verification semantics (`audit-trail:verify`, AC3)

`AuditIntegrityService::verify()` walks the table in ascending `id` in bounded
chunks and classifies every row. Per row, with `L` = the previously walked
row's stored `checksum` (NULL when none/unhashed) and `P` = the row's own
stored `prev_hash`:

| Stored checksum | Checks | Classification |
| --- | --- | --- |
| NULL/empty | — | **unhashed** (legacy row — reported explicitly with counts and id ranges, never a failure; the walk continues with `L` = NULL) |
| set | `H(content, P)` matches **and** (`P` is NULL **or** `P` == `L`) | **verified** |
| set | `H(content, P)` differs | **checksum_mismatch** — MODIFIED ROW: the content, the stored digest or the recorded `prev_hash` was altered after write (the recompute uses the row's own recorded token, so a content edit cannot hide behind a link edit) |
| set | `H(content, P)` matches, but `P` ≠ `L` (with a non-NULL `P`) | **chain_link_mismatch** — BROKEN LINK: the row itself is intact, but its recorded predecessor is not the row the walk actually sees — a preceding row was deleted, a row was inserted out-of-band, or the predecessor's checksum was edited |

A NULL `prev_hash` on a non-first row is legitimate (genesis head, an unhashed
predecessor, or an unchained-mode write) and skips the link check — it can
never cause a false failure. The content check always runs first, so a row
whose digest does not even match its own recorded link is reported as
modified, not as a link problem. Report shape (frozen): counts of
verified / unhashed / each failure class, and for failures the row `id` plus
the preceding walked `id` — **never row contents, never the key, never a
digest** (a leaked expected digest would let an attacker forge a matching row
offline). The failure list is capped (first 100 ids) to bound memory on large
tables; the counts are complete.

Command behavior: `audit-trail:verify {--from=} {--to=}` (optional id bounds
for chunked auditing of huge tables) is **read-only**, runs even while
`integrity.enabled` is false (diagnosing legacy/rotated installs is the point)
with a warning, exits `SUCCESS` when there are no mismatches (unhashed rows
only warn), and exits `FAILURE` when any mismatch exists — so schedulers and
CI can alert on it. It never mutates anything.

**`rechain()`** is the single sanctioned repair: it recomputes and overwrites
`checksum` **and `prev_hash`** for every row in id order under one new chain.
It is the
documented follow-up after (a) legacy backfill of unhashed rows, (b) a
privacy operation — `anonymizeByUser()` legitimately rewrites identity
columns, so anonymized rows *will* report `checksum_mismatch` afterwards by
design, (c) prune/delete — successors report `chain_link_mismatch` by design,
(d) a deliberate key rotation. Because re-chaining also launders real
tampering, it is an administrative act: the service returns the number of
rewritten digests and callers (command or host code) are documented to log it.
`rechain()` is **not** exposed as a console command in v2.0 (bounded
decision: no destructive-by-nature surface without an owner request; hosts
call the service method deliberately).

**Honest limits (fixed, AC6):** the chain detects modification of stored rows
by anyone without the key — including a DBA with write access but not the
key. It does **not** detect a whole-table replacement by an attacker who
possesses the key, does not survive key loss, and is not legal certification
(§ Context). External timestamping / signing services are unclaimed extension
points.

### 7. Archive storage (§18.16, AC4/AC5)

**Scope:** the separate-database-table target only. JSON-file, CSV and S3
archive drivers are **unclaimed extension points** — the archive seam is one
service method plus one command, and a future driver replaces the destination
without touching eligibility or idempotency rules fixed here.

- **Table name (frozen derivation):** `{audit-trail.table_name}_archive` —
  derived, not configured, so a renamed audit table renames its archive with
  it (ADR-0002 §5: no hardcoded table names). Created by the package-owned
  **runtime** migration (`database/migrations-runtime/2026_12_10_000001_add_integrity_and_archive_tables.php`,
  PC-001 §6, guarded, symmetrical `down()` that drops the archive table and
  the `prev_hash` column only).
- **Schema:** the source row's `id` is the archive **primary key, without
  auto-increment** — an archive row *is* the source row under its original
  identity. All §13.1 columns plus `entry_uuid`, `checksum` and `prev_hash`
  mirror the source types exactly (**hashes are retained**, AC4 — so
  `audit-trail:verify --archive` can prove the archived copies were not
  altered either), and one additive column `archived_at` (timestamp) records
  when the copy was made. Indexes mirror the
  §13.2 pairs the archive-side privacy and query paths use
  (`audit_archive_user_index`, `audit_archive_auditable_index`,
  `audit_archive_created_at_index`). No unique index on `entry_uuid`: the PK
  is the dedupe arbiter and re-archiving must never collide on it.
- **Eligibility (AC4):** identical semantics to retention pruning — rows with
  `created_at` **strictly older** than `now − days` (`--days` override, else
  `retention.days`, positive-integer validated like prune), **excluding**
  `retention.keep_forever_models`. NULL `created_at` rows are never eligible
  (they are never pruned either — consistent). Archive eligibility is thus
  exactly retention eligibility: what prune would delete, archive can preserve
  first.
- **Idempotency (AC4, retry risk):** copies go through `insertOrIgnore` keyed
  on the PK. Running the command twice over the same eligible set archives
  every row once; the second run reports `0` newly archived and the archive
  count is unchanged. `archived_at` of an already-archived row is **not**
  refreshed (the first archival time is the evidence).
- **Copy, never move (AC5):** the command has **no** source-deletion option —
  not `--delete-source`, not `--purge`. Source rows survive archiving
  unconditionally; removing them stays the job of the already-shipped,
  already-confirmed `audit-trail:prune` (workflow: archive first, then prune;
  documented in §5.4 of PC-001). "Never silently deletes" is enforced by
  absence of the capability, not by a flag default.
- **Gating (AC1):** while `archive.enabled` is false the command prints one
  error and exits `FAILURE` before reading anything (fail-closed — unlike
  prune, whose manual path stays open because data minimization must never be
  blocked; archiving is a preservation feature with no equivalent urgency).
  A missing archive table (consumer set `migrations.load = false` and did not
  create it) exits `FAILURE` with a migrate hint — never a raw SQL error.
- **Non-destructive, therefore no confirmation prompt** (frozen contrast to
  prune): the worst outcome of a stray run is a redundant idempotent copy.
- **Queryability (AC5):** `AuditIntegrityService::archiveQuery()` returns an
  Eloquent builder over the archive table shaped by the same `Audit` model
  (table swapped per instance, the config-table precedent), so archived rows
  hydrate with the frozen §13.1 casts and the §3 presentation methods — the
  storage-contract surface reaches archived records unchanged.
- **Privacy seams extend (frozen):** `DatabaseStorage::deleteByUser()` and
  `anonymizeByUser()` apply to the archive table **in addition** to the source
  table whenever the archive table exists (`Schema::hasTable` guard). PRIV-3
  erasure that misses archived copies would be a compliance trap; the returned
  counts are the sum over both tables. Consequently, erasure on archived rows
  breaks their digests exactly like §6(b) — rechain-after-privacy applies to
  the archive table too (`rechain(archive: true)`).

### 8. Surface classification

- `src/Services/AuditIntegrityService.php` — Internal (PC-001 §7 already
  reserves `src/Services/*` as replaceable); the observable surfaces are the
  `integrity.*`/`archive.*` config keys, the two command names and the
  `checksum`/archive-table data shapes fixed above.
- `audit-trail:archive {--days=}` and `audit-trail:verify {--from=} {--to=}`
  — command **names** Public (PC-001 §5.4, additive minor); options and
  output Internal.
- `checksum` / `prev_hash` column semantics — Public via §13.1/PC-001 §3 (the
  `checksum` column was already frozen; `prev_hash` is the ADR-0002 §5
  additive column this ADR introduces; together they store a 64-char
  lowercase HMAC-SHA256 hex digest under `AT-CANON-1` and its recorded chain
  link, or NULL).
- The archive table name derivation and schema — Public data contract (hosts
  query it); the migration file itself is package-owned runtime (PC-001 §6).

## Consequences

**Positive**
- SEC-8/§18.15/§18.16 ship as opt-in features with zero cost while off:
  no extra queries, no locks, no schema beyond one inert table (AC1).
- Verification is deterministic across the four supported drivers (§2
  normalization) and gives operators an actionable, exit-code-driven signal
  that distinguishes legacy rows, modified rows and broken links (AC3).
- Archiving is idempotent under retry, preserves hashes, never destroys
  source data, and keeps PRIV-3 erasure authoritative over both tables
  (AC4/AC5).
- One service seam (`AuditIntegrityService`) owns canonicalization, keying,
  verification, re-chaining and archive access — an external-archive driver or
  a tenant-scoped chain later replaces internals without a contract change.

**Negative / accepted costs**
- With integrity on, audit inserts serialize on a chain-head row lock (§5);
  high-write hosts should combine it with AT-038 batching or keep the feature
  off. This is inherent to hash chains, not an implementation artifact.
- Privacy operations and pruning break digests by design and require an
  administrative `rechain()` to restore a clean verification run (§6); hosts
  that never re-chain will see standing link-suspect reports after erasure.
- Key loss or silent `app.key` change invalidates verification until
  re-chained under the new key (§3) — documented, not detectable by the
  package.
- The empty-table concurrency race (§5) is detectable but possible; the
  repair path is the same `rechain()`.

**Bounded follow-ups (not v2.0 claims)**
- External archive drivers (JSON file / CSV / S3, §18.16) — unclaimed.
- Tenant-scoped or per-model chains; external timestamping/signing;
  a `rechain` console command; automatic re-chain hooks after privacy
  operations; per-archive-table retention.
