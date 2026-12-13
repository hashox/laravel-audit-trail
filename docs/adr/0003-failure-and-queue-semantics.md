# ADR 0003 — Audit Failure and Queue Semantics

- **ID:** ADR-0003
- **Status:** Proposed
- **Date:** 2026-11-24
- **Ticket:** AT-003 (Release v1.0, Priority P0)
- **Prerequisites:** AT-001 / ADR-0001 (Accepted — drivers, CI tiers bind §7 failure QA);
  AT-002 / ADR-0002 (Accepted — `AuditManager`/`AuditStorage` seams, `RecordAuditJob`
  payload-array decision, additive-migration rules bind this ADR)
- **Source requirements:** src.txt FR-34 (§7.6), PERF-3 (§16), §12.1 (General
  Settings), §22.1–22.3 (version plan); supporting: FR-23/24/25 (context capture),
  §13.1 (columns, `created_at`), SEC-2 (no secrets), FR-30/31 (hidden/masked)
- **Blocks:** capture/observer implementation, `RecordAuditJob`, queue config
  defaults, failure-reporting wiring
- **Amends:** `docs/api/public-contracts.md` §2.1 note and config list (see §8)

## Context

FR-34 requires that audit logs "should optionally write … using queue to improve
performance," with options *sync logging*, *queued logging*, *batch logging*.
PERF-3 repeats the queueable requirement for high-traffic apps. §12.1 pre-names
exactly two config keys for this: `queue_logs` (bool, default **false**) and
`queue_name` (string|null, default **null**) — the defaults therefore make
**sync the shipped default**. §22.1 (v1.0 MVP) lists database storage but no
batching; §22.3 defers "queue improvements" to v1.2.

The specification is otherwise **silent** on the hard parts, which must be
decided before any capture or queue code is written:

1. What happens to a business mutation when the audit write fails? (Silence,
   but risk "silent audit loss" forbids ignoring it.)
2. How do retries, timeouts, and at-least-once queue delivery interact with
   duplicate prevention and idempotency?
3. What does `created_at` (§13.1, "Time of audit event") mean when seconds or
   minutes elapse between the event and its persistence — and where does the
   write sit relative to business transaction boundaries?
4. A queued job runs in a worker with no HTTP request and no authenticated
   user; FR-13–16/FR-23 context (actor, IP, UA, URL, method, source, guard,
   request id) must therefore be captured **at dispatch time**, and per the
   execution safeguards and SEC-2, that payload must contain no secrets.

ADR-0002 already fixed the seams this ADR uses: `AuditManager::log()` returns
`?Audit` (null = skipped; in queued mode null because unsaved), the job carries
an **array snapshot**, not a serialized model (`@internal`), and
`AuditStorage::writeMany()` exists as the future batch hook.

## Decision

### 1. Write modes and defaults (FR-34, PERF-3, §12.1)

| Mode | Trigger | v1.0? | Write path |
| --- | --- | --- | --- |
| **sync** (default) | `queue.enabled = false` (i.e. §12.1 `queue_logs = false`) | Yes | Observer/manager → `AuditStorage::write()` inline, same request, same connection |
| **queued** | `queue.enabled = true` (`queue_logs = true`) | Yes | Observer/manager → dispatch `RecordAuditJob` after business tx commits (§4) → worker → `AuditStorage::write()` |
| **batch** | — | **No — deferred to v1.2** | Reserved: `writeMany()` + `FlushAuditBatch` seam (ADR-0002 §3). **Bounded decision:** FR-34 lists batching as an "option" but the §22.1 MVP omits it and §22.3 schedules "queue improvements"; the seam costs nothing now, so shipping batch in v1.0 is rejected as scope creep |

§12.1 `queue_name` maps onto `RecordAuditJob` via `$job->onQueue()`; `null` =
the app's default queue. Connection is taken from Laravel's queue config unless
`queue.connection` is set (new key, §7).

### 2. Failure semantics — can an audit write fail, roll back, or only report? (AC1)

**Decision: fail-open by default, fail-closed by configuration.**

- **Default (`failure.mode = 'report'`, fail-open):** a synchronous audit-write
  failure MUST NOT roll back or otherwise affect the business mutation. The
  exception is caught at the manager boundary, classified (§3.4), **reported**
  (§6), and `log()` still returns the hydrated-but-unsaved `Audit` (return
  contract unchanged from ADR-0002 / contracts §2.1 — the object describes the
  entry that failed to persist; the failure event is the source of truth).
  Rationale: the audit trail is an observability control, not a consensus
  participant; a MySQL blip must not take down checkout.
- **Opt-in (`failure.mode = 'strict'`, fail-closed):** for compliance-driven
  consumers, the manager rethrows as `Hashox\AuditTrail\Exceptions\AuditWriteException`.
  Because the sync write joins the consumer's open transaction (§4), throwing
  naturally rolls the business mutation back — that is the *intended* semantic
  in strict mode ("no mutation without its audit record"). Outside any
  transaction, strict mode aborts the request but cannot "un-commit" the
  business write; documented limitation.
  **Anti-footgun rule:** strict mode is ignored (treated as report + one
  deprecation-style notice) when `queue.enabled = true` — a dispatched job's
  later failure cannot retroactively fail the already-answered request, and
  promising otherwise would lie.
- **Skipped ≠ failed (unchanged):** disabled package/model, excluded event, or
  empty change set → `log()` returns `null`, no exception, no report event.
- **Silent-loss prohibition (risk mitigation):** in **both** modes every failed
  write MUST produce exactly one reportable failure event (§6). A build in
  which failures are swallowed without reporting is a defect, tested for by
  QA-1 (§10).

### 3. Queued writes — retries, duplicates, idempotency (AC2)

#### 3.1 Timestamps (also AC3, see §4)
The event timestamp (`created_at`) is stamped **at capture, in the request**
(§4), serialized into the job payload; the worker MUST NOT overwrite it.
There is exactly one stored timestamp on the row — §13.1's `created_at`
("Time of audit event") — and it means **event time** even in queued mode,
where it intentionally precedes the physical insert. Persistence time is not
stored in v1.0 (§8 bounded decision); queue lag is observable from logs, not
from the row.

#### 3.2 Payload and delivery guarantees
`RecordAuditJob` carries the full sanitized snapshot (§5) plus:
- `entry_uuid` — UUID v4 generated **at capture**, immutable in the payload
  (idempotency key), and
- `event_at` — the capture timestamp (ISO-8601, UTC stored per §4).

Laravel queues are at-least-once: the package MUST assume duplicate delivery
(worker killed after `write()` but before `delete()`; visibility-timeout
redelivery; manual `queue:retry`).

#### 3.3 Duplicate prevention / idempotency — insert-if-absent by unique key
- New additive column `entry_uuid CHAR(36) NULL` on `audit_logs` with a
  **single-column unique index** — every supported engine (MySQL/InnoDB,
  MariaDB, PostgreSQL, SQLite ≥ 3.26 per ADR-0001 §2) permits unlimited NULLs
  in a unique index, so sync-mode rows (`entry_uuid = NULL`) are unaffected
  (ADR-0002 §5 additive rule 1; shipped as a package-owned runtime migration
  inside v1.0 pre-publication, so consumers upgrading from a pre-release take
  it as a normal additive migration, never a rewrite of the published stub).
- The worker writes with `insertOrIgnore()` semantics keyed on the unique
  index: a redelivered job whose row already exists is ignored → job **succeeds
  idempotently**. No dedupe table, no read-before-write race: the DB constraint
  is the arbiter.
- Repeated *legitimate* events (two identical updates) get distinct
  `entry_uuid`s and are never collapsed. Sync-mode failures retried by the
  application are naturally deduped by the transaction (§4), so NULL stays safe.

#### 3.4 Retries, timeouts, and error classification

| Knob (config key, §7) | Default | Behavior |
| --- | --- | --- |
| `queue.tries` | **3** | Job attempts before permanent failure; then `failed()` runs |
| `queue.backoff` | **[10, 60, 300]** seconds | Exponential-style delays between attempts |
| `queue.retry_after` | null (connection default) | Visibility timeout for the job if a worker dies mid-write; MUST exceed expected write time |
| `queue.timeout` | null (connection default) | Max seconds a job run may take before the worker is SIGTERMed/released |

Failure classification inside the worker:
- **Transient** (connection loss, deadlock/lock-wait timeout, `QueryException`
  with SQLSTATE 40001/40P01/23xxx-not-unique, disk/resource errors): →
  **release** back to the queue with backoff, consuming a `tries` budget.
- **Duplicate** (unique violation **on `entry_uuid`**): → **success**, no
  release, no failure report (§3.3 idempotency).
- **Permanent** (payload structurally invalid, table missing, check-constraint
  violation from sanitized values that cannot succeed on any retry): → do not
  retry; `failed()` immediately.
- **Budget exhausted** after `tries` → `FailedRecordAuditJob` fires →
  reported as a §6 failure event (attempted delivery = one report at terminal
  failure, never per-retry spam).

#### 3.5 Ordering
No cross-event ordering guarantee in queued mode: two events for the same
record may land out of insertion order. Dashboard ordering is by **event time**
(`created_at`) with `id` as the deterministic tiebreaker — event-time ordering
is what users read; insertion order carries no meaning and `id` (auto-increment
PK) is never exposed as a sequence claim. `entry_uuid` plays no ordering role.

#### 3.6 Job failure reporting
`RecordAuditJob::failed(Throwable $e)` MUST emit the §6 failure event with the
terminal reason. A failed job is audit-adjacent data: the *business* mutation
already committed and is fine; the **audit entry is confirmed lost** and the
operator sees exactly one report per lost entry (risk "silent audit loss"
closed for queued mode).

### 4. Event time, persistence time, and transaction boundaries (AC3)

**Clock rule:** `event_at`/`created_at` is captured once, at observer fire time,
from `Carbon::now()` **in UTC storage**; display timezone is a presentation
concern only (§12.1 `default_timezone`, `date_format` — out of scope here). The
stored value is identical whether the write is sync or queued: same event ⇒
same timestamp in both modes.

Boundary matrix:

| Situation | Where the audit write happens | Consequence |
| --- | --- | --- |
| sync, no open consumer transaction | immediately, own implicit transaction | event/persist gap ≈ 0; a later consumer-level failure does NOT remove the row (possible "ghost" entry — accepted, fail-open priority per §2) |
| sync, inside consumer `DB::transaction()` | joins the consumer's transaction (same connection) | **rollback removes business change + audit entry together — atomicity is the correct default**; strict-mode throw triggers that rollback naturally |
| queued, inside or outside a consumer transaction | job is dispatched **after commit** — if a transaction is active on the audit connection, dispatch defers to its commit via Laravel's native transactional-dispatch (`public bool $afterCommit = true` on `RecordAuditJob`); otherwise dispatched immediately | a rolled-back business transaction never leaks an audit row; a committed one always has its entry scheduled. Trade-off: between commit and dispatch enqueue the entry exists only in memory (crash window ≈ µs); accepted under fail-open with §6 as the alarm |
| `AuditTrail::log()` called manually outside observer context | treated as "outside transaction" → immediate write (sync) / immediate dispatch (queued) | caller intent is explicit; no transaction guessing |

**Decision: no second connection for audit writes.** Writing sync audit rows on
a separate DB connection outside the consumer's transaction (an
"append-only-everything" design) was rejected: it would let audit rows survive
business rollbacks as ghosts *by default*, breaks SQLite file-locking behavior,
and complicates the four-driver matrix (ADR-0001 §2) for negligible benefit in
fail-open mode.

**Persist-time metadata:** in queued mode the payload may include
`metadata._queued_at` (dispatch time) purely for lag diagnostics; keys prefixed
`_` are package-reserved and stripped/never rendered. Not a column (would be a
schema change for a debug nicety).

### 5. Queued payload = sanitized context snapshot, no secrets (AC4)

Snapshot fields (all serialized as scalars/arrays — **never** `SerializableClosure`,
never live objects, never the consumer model):

| Payload slot | Source (captured at dispatch, in the request) | Sanitization |
| --- | --- | --- |
| actor slot | `UserResolver::resolve()` → `AuditUser {id, type, name, email}` — FR-15 level honored **at capture**, never re-resolved in the worker | per resolver config only; nothing extra |
| request context | `ip_address`, `user_agent`, `url`, `method`, `guard`, `request_id`, `source` (FR-23) — and the resolved **string** values; no `Request` object is serialized | query strings in `url` are truncated to the §13.1 column length; **never** request headers, cookies, or bodies |
| diff data | `event`, `auditable_type/id`, `old_values`, `new_values`, `changed_fields` | SEC-2 global + model `except` lists and FR-30 hidden fields applied **before enqueue** (they already run inside `log()` per contracts §2.1); masking (FR-31) applied at the same point, so plaintext secrets never enter the payload |
| system fields | `entry_uuid`, `event_at`, optional `metadata` (caller-provided, same sanitization as diffs), `tenant_id` | package-controlled |

Hard rules:
1. **Secrets MUST NOT enter a queued payload** (execution safeguard + SEC-2):
   passwords, tokens (incl. `Authorization`/`Cookie` headers), card data, and
   `hidden`-listed fields are stripped at capture. `user_email` is a spec-mandated
   snapshot column (§13.1) — retained, but subject to FR-30/31 display rules;
   it is PII, not a secret.
2. Payload size cap `queue.max_payload_bytes` (default **65536**): oversize
   diffs are truncated per §16 PERF-4 semantics with
   `metadata._truncated = true` and a *reported* (not silent) degradation
   notice — a truncated audit entry is better than a dropped one. (New
   bounded decision; §8.)
3. The app's default queue connection (or `queue.connection`) MUST be a
   serializer-safe driver — `sync` is excluded from `queue.enabled=true`
   (validated at boot); `database`, `redis`, and `sqs` transports all accept
   the plain-array payload, so PHP serialize vs JSON framing both work.
4. If `serialize()` of the snapshot throws (caller put a resource/closure in
   `metadata`), the write fails at capture → §2/§6 failure path, not a silent
   skip.

### 6. Failure reporting mechanism (supports AC1, AC2, risks)

Internal contract (implementation in a later ticket; shape fixed here so the
ADR is testable):

- Event object: `Hashox\AuditTrail\Contracts\AuditWriteFailureReported`-style
  data — `{attempt: 'sync'|'queued_terminal', event_name?, exception class+
  message, entry_uuid? (?Audit-shaped payload array — already sanitized per §5),
  mode}`. Exception messages carry no secret values (§2.1 contract doc rule
  extends to failure reports).
- **Laravel event**: one public event class dispatched on failure (terminal
  for queued, immediate for sync); consumers listen to alert/aggregate.
- **Monolog channel**: config `logging.channel` (default `null` = no dedicated
  channel; set to a registered channel name to also log every failure at
  `error`). Log records contain payload-derived ids only, never raw secrets.
- **Console safety net:** when `app()` runs with no listener and no channel,
  the failure is reported via `Log::stderr`-equivalent default logger so the
  "silent audit loss" risk is closed even in minimal installs.
- Reporting itself MUST NEVER throw (report failures are swallowed by design;
  a broken listener must not fail a request whose write succeeded).

### 7. Config surface added by this ADR (proposed; becomes public in ADR-0002 terms)

Mapping of the §12.1 pre-names onto the ADR-0002 nested shape (see §8 for the
reconciliation record):

| Key | Type / default | Meaning |
| --- | --- | --- |
| `queue.enabled` | bool, **false** (§12.1 `queue_logs`) | sync vs queued (§1) |
| `queue.queue` | string\|null, **null** (§12.1 `queue_name`) | target queue name (§1) |
| `queue.connection` | string\|null, null | explicit queue connection for audit jobs; null = app default |
| `queue.tries` | int, **3** | §3.4 |
| `queue.backoff` | int\|array, **[10, 60, 300]** | §3.4 |
| `queue.retry_after` | int\|null, null | §3.4 |
| `queue.timeout` | int\|null, null | §3.4 |
| `queue.max_payload_bytes` | int, **65536** | §5 rule 2 |
| `failure.mode` | `'report'` \| `'strict'`, **`'report'`** | §2 |
| `logging.channel` | string\|null, null | §6 |

QA knobs (test-config only, not shipped defaults): `failure.mode=strict`
assertion jobs, fault-injection bindings on `AuditStorage`.

### 8. Bounded decisions recorded (spec silence / drift)

| Question | Decision | Reversibility |
| --- | --- | --- |
| Audit failure vs business mutation | fail-open `report` default; `strict` opt-in; ignored under queueing (§2) | config-only per write; default change = major doc note |
| Batch logging in v1.0 | deferred to v1.2 (§22.3 "queue improvements"); seam frozen (§1) | additive minor when built |
| §12.1 `queue_logs`/`queue_name` vs ADR-0002 `queue.enabled`/`queue.queue` | **nested `queue.*` wins** (accepted ADR-0002 surface; flat names are §12.1's only un-nested general keys) | free until first publish (ADR-0002 §7 "pre-1.0 rename still free"); follow-up updates `docs/api/public-contracts.md` config §, recording the mapping |
| Persistence-time column | not stored; `created_at` = event time everywhere (§3.1, §4) | additive nullable `persisted_at` column in a minor if demand appears |
| Second connection for atomic audit-survives-rollback | rejected (§4) | revisited only via new ADR |
| Oversize queued payload | truncate + `_truncated` marker + report (§5 rule 2) | cap is config |
| `entry_uuid` unique index on `audit_logs` | added within v1.0 pre-publication (§3.3) | dropping later = major |

### 9. Consequences

- **Positive:** one timestamp meaning (event time) in both modes; queued mode is
  duplicate-safe under at-least-once delivery via a DB constraint, not
  best-effort logic; no audit ghost rows from rolled-back transactions;
  every lost entry produces exactly one report; compliance consumers can
  upgrade safety by flipping one config key.
- **Negative / accepted:** fail-open default permits audit gaps on outage
  (mitigated: mandatory report + opt-in strict + after-commit dispatch);
  queued mode adds an eventual-consistency window and no ordering promise
  (§3.5); the crash window between business commit and job dispatch enqueue
  (§4 row 3) is a residual, reported-on loss path.
- **Follow-ups (separate tickets):** implement `RecordAuditJob` + idempotent
  `DatabaseStorage::write()` + `entry_uuid` runtime migration per §3; wire the
  failure event/channel (§6); update `docs/api/public-contracts.md` §2.1
  semantics note (queued-mode failure/report behavior) and add the §7 keys to
  the config reference when `config/audit-trail.php` is scaffolded (recording
  the §8 `queue_logs`/`queue_name` mapping); boot-validation rule from §5
  rule 3 (`queue.enabled=true` + sync connection → fail fast with clear
  message); CI fault-injection jobs (ADR-0001 §3) once code exists.

### 10. Tabletop QA (AC-mapped scenarios; document walkthrough — no executable code exists yet)

**QA-1 — synchronous DB outage during a model save (AC1, AC2; risk: silent loss)**
Product save fires `updated` observer; `queue.enabled=false`; `AuditStorage::write()`
throws `QueryException` (connection refused).
*Default (`failure.mode=report`):* exception caught at manager boundary →
classified transient (§3.4) → **no inline retry in sync mode** (an immediate
re-insert against a dead connection only adds latency; retry with backoff is
the queued path's mechanism) → one §6 failure report (event + logger) →
business save **remains committed**, request succeeds, response latency
+fail-time only. ✔ no rollback, no silence.
*`strict`:* `AuditWriteException` thrown → outside a transaction the business
row is already committed: entry lost, mutation kept, request aborts → caller
500; inside `DB::transaction()` both roll back together — both are the
documented §2 behavior. Operator alerting on the failure report closes the
gap either way. ✔ behavior is explicit in both modes, never undefined.

**QA-2 — queued job retried after partial worker failure (AC2; risk: duplicates)**
`RecordAuditJob` (payload includes `entry_uuid=U1`, `event_at=T`) is reserved on
the queue; the worker executes `insertOrIgnore` successfully but dies before
ack → visibility timeout (`queue.retry_after`) elapses → redelivery → second
run attempts insert → **unique violation on `U1` → classified Duplicate (§3.4)
→ job marked success, no re-report**. Row exists exactly once; `created_at=T`
(event time) both times — the payload timestamp means the worker never
re-stamps it (AC3 cross-check ✔). Variant: connection dies *before* the insert
→ transient classification → released with backoff, `tries` consumed →
eventually written or terminal-failed with one §6 report. ✔ no duplicates,
no silent loss, bounded retries.

**QA-3 — business transaction rollback after an audit event was dispatched (AC3)**
`DB::transaction(function () { $order->save(); })` with `queue.enabled=true`.
Observer builds the snapshot (`entry_uuid=U2`, `event_at=T`) but a transaction
is active on the audit connection → dispatch is **deferred to post-commit**
(§4 row 4). An exception at the end of the closure → full rollback → the
`afterCommit` dispatch never fires → **the job is never enqueued** → no ghost audit
row for a change that never existed; business state unchanged; nothing
reported (a rollback is not an audit failure). ✔ In the non-transactional
variant (manual compensating delete after commit), the audit entry for the
committed-then-reverted state legitimately remains — accepted: the package
records what was committed, and §2 fail-open philosophy does not un-dispatch
queued reality.

**QA-4 (supplementary) — secret-in-payload audit (AC4)**
Payload built for a request whose model diff contains `password`, and whose
headers include `Authorization`. Snapshot contains neither (SEC-2 strip at
capture, §5) — enforced by TEST-4-style unit assertion on
`RecordAuditJob::$data` once code exists; *not run* (no code).

## Verification log (for AT-003 QA)

- AC1 → §2 (report default / strict opt-in, §4 boundary matrix, QA-1). ✔ documented
- AC2 → §3.2–3.6 (retries/backoff/timeout table, at-least-once assumption,
  unique-key idempotency, classification, terminal reporting), QA-2. ✔ documented
- AC3 → §3.1 + §4 (event-time clock rule, single stored timestamp,
  after-commit dispatch, ghost-entry trade-offs), QA-3. ✔ documented
- AC4 → §5 (snapshot field table, capture-time resolution, header/cookie/body
  exclusion, secret prohibition, size cap), QA-4. ✔ documented
- FR-34 → §1 (three options enumerated; batch bounded-deferred with seam). ✔
- PERF-3 → §1/§3 (queued path exists; default remains sync per §12.1). ✔
- §12.1 → §1, §7, §8 (both pre-names honored and mapped; defaults `false`/`null`
  preserved). ✔
- §22.1/22.2/22.3 → §1 (v1.0 = sync+queued; batch → v1.2), §8. ✔
- ADR-0002 consistency: `log()` return contract unchanged; array payload
  (not model) respected; `entry_uuid` addition obeys additive-migration rule
  1; jobs remain `@internal`. ✔
- Cross-doc drift found: contracts §2.1 mentions `queue.enabled` (nested) while
  src.txt §12.1 pre-names `queue_logs`/`queue_name` — recorded §8 row 3;
  follow-up edits `docs/api/public-contracts.md` (out of this ticket's file list).
- Checks not run: none exist to run — repo has no `composer.json`, code, tests,
  or CI; all QA above is document tabletop walkthroughs. No git, install, or
  runtime actions performed.
- Sources: src.txt 541–550 (FR-34), 1860–1862 (PERF-3), 1291–1321 (§12.1),
  2237–2282 (§22.1–22.3), 428–457 (FR-23/24/25), 1592–1711 (§13.1),
  1740+ (SEC-2); ADR-0001 §2/§3; ADR-0002 §2/§3/§5/§7;
  docs/api/public-contracts.md §2.1.
