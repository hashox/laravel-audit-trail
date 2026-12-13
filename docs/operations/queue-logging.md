# Queued Audit Logging (AT-021)

- **Doc ID:** DOC-007
- **Status:** Draft (pending review of the v1.1 slice)
- **Date:** 2026-11-26
- **Ticket:** AT-021 (single-item queued writes); AT-038 (opt-in batch logging, §9)
- **Source requirements:** src.txt FR-34, PERF-3, §12.1, §22.2, §22.3; ADR-0003 (accepted, `docs/adr/0003-failure-and-queue-semantics.md`)
- **Implements:** the queued write path of ADR-0003 §1/§3–§6 (`RecordAuditJob` there, shipped as `Jobs\StoreAuditLog` under the owner-confirmed ticket name); FR-34's third option (batch logging) via `Jobs\StoreAuditLogBatch` (AT-038)

## 1. How it works

With `audit-trail.queue.enabled = true` the capture pipeline is unchanged up to
the point where a synchronous write would happen (AT-012):

1. **Capture (request/console process).** The observer/manager resolves the
   actor, request context and event timestamp and builds the sanitized §13.1
   payload — exactly the sync-path snapshot. All of it is frozen **before**
   dispatch (AC3); the worker never re-resolves anything.
2. **Idempotency key + lag marker.** A capture-generated `entry_uuid` (UUIDv4)
   is stamped into the payload, and `metadata._queued_at` records the dispatch
   time for lag diagnostics. Both `entry_uuid` and `_`-prefixed metadata keys
   are package-reserved.
3. **Payload cap.** If the JSON snapshot exceeds `queue.max_payload_bytes` it
   is shrunk to previews (then a value-less skeleton) and flagged
   `metadata._truncated` with `_dropped_bytes`; the degradation is logged,
   never silent (ADR-0003 §5 rule 2).
4. **Dispatch.** `Jobs\StoreAuditLog` carries the array snapshot (never a
   model or `Request` — ADR-0002 §5) to `queue.queue` / `queue.connection`
   with the ADR §7 knobs (`tries`, per-attempt `backoff`, optional `timeout`)
   and `afterCommit = true`, so a rolled-back business transaction never
   enqueues an entry for a change that never existed (§4 row 3). `log()`
   returns `null` in queued mode — the entry is not yet persisted.
5. **Worker.** The job writes through the bound `AuditStorage` driver.
   `DatabaseStorage` uses insert-or-ignore keyed on the unique
   `audit_entry_uuid_index`, so duplicate delivery stores exactly one row
   (§3.3). A successfully hydrated row keeps the captured `created_at` —
   event time is capture time, never worker time.

Synchronous logging remains the default and is byte-for-byte unchanged:
`queue.enabled` defaults to `false`, sync rows carry `entry_uuid = NULL`
(which never collides on any ADR-0001 driver) and take the plain
`insertGetId` path.

## 2. Configuration reference (§12.1, nested form per ADR-0003 §8)

| Key | Default | Effect |
| --- | --- | --- |
| `queue.enabled` | `false` | Opt in to queued writes (spec `queue_logs`). |
| `queue.queue` | `null` (= connection default) | Target queue name (spec `queue_name`). |
| `queue.connection` | `null` (= `queue.default`) | Target connection; **must not be a sync-driver connection** — see §7. |
| `queue.tries` | `3` | Per-job attempt budget (floored at 1). |
| `queue.backoff` | `[10, 60, 300]` | Per-attempt release delays in seconds; the last value repeats. |
| `queue.retry_after` | `null` | Visibility timeout intent; applied at the connection level — see §7. |
| `queue.timeout` | `null` | Per-job execution timeout, read by the worker. |
| `queue.max_payload_bytes` | `65536` | Snapshot cap before truncation (floored at 1024). |
| `queue.batch.enabled` | `false` | Opt in to BATCH dispatch (AT-038); meaningful only with `queue.enabled = true` — see §9. |
| `queue.batch.size` | `50` | Items per batch job; clamped to `1..500` (`AuditConfig::MAX_BATCH_SIZE`). |
| `queue.batch.max_wait` | `10` | Max seconds an item waits in the buffer before the next capture/lifecycle hook flushes it; clamped to `0..3600`. |

The knobs are read **at capture time** and serialized into the job, so a
config change between dispatch and delivery cannot alter an in-flight job's
contract.

## 3. Delivery and ordering guarantees

- **At-least-once delivery** (assumption, not a queue promise): duplicates are
  made harmless by the `entry_uuid` unique index + insert-or-ignore.
- **Eventual visibility.** Between commit and worker execution the dashboard
  does not yet show the entry. For an entry it can see, content is complete
  (or truncated and flagged) — never partially applied.
- **Ordering.** `created_at` is the frozen event time, so *display* ordering is
  correct even when rows are inserted out of order. Cross-row write ordering
  in the table may differ from the business sequence; nothing in v1.x depends
  on physical insert order.
- **Transaction boundary.** Dispatch happens after commit (§1 step 4); a
  rollback produces neither a business row nor a queued job.

## 4. Failure and retry semantics (ADR-0003 §2/§3/§6)

| Outcome | Behavior | Reports |
| --- | --- | --- |
| Transient storage failure (connection loss, deadlock/lock-wait) | `release()` with the backoff ladder, consuming `tries` | never mid-retry |
| Budget exhausted / permanent failure (schema, constraint, unserializable) | `fail()` → worker invokes `failed()` | exactly **one** terminal report, `attempt = queued_terminal` |
| Duplicate delivery | insert-or-ignore adopts the existing row's id | not a failure — no report |
| Dispatch failure at capture | entry never reaches the queue | one report through the same seam (`queued_terminal`) |
| Oversized payload | truncated snapshot dispatched | one notice (log warning), plus `metadata._truncated` on the stored row |

`failure.mode = 'strict'` is **ignored while queueing** (§2 anti-footgun): the
request was answered long before the worker runs, so strict can neither abort
nor roll back the business mutation. The mode is carried on the job for
provenance only; the terminal report is always emitted in `report` semantics.
Reports carry ids and labels only — never payload values, traces or SQL binds
(SEC-2, AC5).

## 5. Operations

- Run a worker for the audit queue, ideally on a dedicated connection so
  backlog growth can never delay consumer business jobs:
  `php artisan queue:work audit-queue --queue=audit-heavy --tries=3`.
- The `entry_uuid` column arrives via the package-owned **runtime migration**
  (`database/migrations-runtime/`, loaded whenever `migrations.load` is true).
  Hosts that published the base stub before AT-021 only need `php artisan
  migrate`; the migration is additive and guarded (`hasTable`/`hasColumn`/
  `hasIndex`), so it is safe to re-run and never rewrites the base table
  (ADR-0002 §5, PC-001 §6).
- Lag triage: `metadata._queued_at` minus `created_at` is queue lag; a growing
  gap means the audit worker is under-provisioned.
- Loss triage: one `queued_terminal` `AuditWriteException` report per lost
  entry — alert on its rate (channel: `logging.channel` or your listener).

## 6. Privacy and safety

The snapshot rides the queue exactly as sanitized at capture: SEC-2 floor
names are excluded before the payload is built, so queue storage (and any
failed-job payload you inspect) never contains passwords, tokens or card
data. Failed-job storage inherits the same rule: `failed()` reports carry ids
and labels only.

## 7. Bounded decisions and known limitations

1. **Sync-driver degradation (vs ADR-0003 §5 rule 3 "fail at boot").** If
   `queue.enabled` is true but the resolved connection uses the `sync` driver,
   the manager logs a one-time warning and writes the snapshot synchronously
   (with `entry_uuid`, in report semantics) instead of dispatching. Rationale:
   the ADR's fail-open principle forbids failing business mutations on
   misconfiguration, and a sync-driver dispatch would execute the write
   inline anyway — degrading is honest, observable and never a silent skip.
   Boot-time validation of `queue.connection` remains the ADR §9 follow-up.
2. **`queue.retry_after` is connection-level.** Laravel's worker reads the
   visibility timeout from the queue connection, not per job; the key is
   carried on the job for intent and forward compatibility, but to enforce a
   custom value configure it on the connection (`queue.connections.*.retry_after`).
3. **No batching in v1.1.** One job per event (FR-34's batch optimization stayed
   on the `AuditStorage::writeMany()` seam, unchanged, for a later ticket).
   **Superseded by AT-038 (v1.2):** batch logging is now opt-in via
   `queue.batch.*` — see §9.
4. **Out-of-order physical inserts.** See §3; display order is event-time
   based and unaffected.

## 8. Test evidence

`tests/Feature/QueuedAuditLoggingTest.php` covers AC1–AC5: sync default
unchanged; dispatch to the configured queue/connection with the §7 knobs;
capture-frozen actor/context/event time and column-for-column parity with the
sync capture (ticket QA); duplicate delivery and retry-after-failure storing
one final row; sync-driver degradation; terminal-report-only on permanent
failure with no payload values in reports; payload truncation flags; real
after-commit behavior against the `database` queue driver; the unique index
and the guarded runtime migration.

## 9. Batch logging (AT-038; FR-34 "batch logging", §22.3 "queue improvements")

Batch mode is FR-34's third option and is **opt-in**: it activates only when
BOTH `queue.enabled` and `queue.batch.enabled` are true. With queueing off,
`queue.batch.enabled` is ignored (one notice) and the synchronous default is
byte-for-byte unchanged; with queueing on but batching off, the AT-021
single-item path is unchanged.

### 9.1 How it works

1. **Buffer at capture.** The frozen, sanitized snapshot (same
   `buildQueuedSnapshot()` the single path uses — capture-time `entry_uuid`,
   `_queued_at`, byte-cap truncation) is appended to an in-process buffer on
   the singleton manager instead of being dispatched. `log()` still returns
   `null` (nothing persisted yet).
2. **Flush triggers.** The buffer is dispatched as ONE
   `Jobs\StoreAuditLogBatch` per group when: it reaches `queue.batch.size`;
   the OLDEST item passes `queue.batch.max_wait` seconds (checked on the next
   capture); the process terminates (`Application::terminating()` backstop);
   or a queue worker finishes/fails a job or a console command finishes (the
   provider registers these lifecycle hooks only while batch mode is enabled
   at boot). The flush swaps the buffer out atomically, so concurrent or
   repeated hooks never double-dispatch an item.
3. **Bounded dispatch.** The flush chunks through
   `Actions\BuildAuditLogBatch` to the configured size (hard-capped at
   `AuditConfig::MAX_BATCH_SIZE`), so an oversized buffer becomes several
   bounded jobs, never one oversized one — bounding the serialized payload
   (ticket risk "large serialized job payloads").
4. **Worker.** The job re-validates the whole batch through the same
   builder BEFORE any write (a config raise in flight cannot legitimize an
   oversized delivered batch), then writes via `AuditStorage::writeMany()`
   (one transaction, insert-or-ignore per `entry_uuid`). On a non-transient
   whole-batch failure it falls back to isolated per-item writes so ONE bad
   item cannot hold the whole batch hostage.

### 9.2 Per-item guarantees (AC3/AC4)

- Every item keeps its OWN frozen event timestamp (`created_at`), actor,
  request context and `entry_uuid` identity — the worker never re-resolves or
  re-stamps any item (ADR-0003 §3.1/§5, applied per item).
- Duplicate delivery of a batch is idempotent per item (entry_uuid unique
  index + insert-or-ignore): exactly one row per logical event.
- Transient failures release the whole job with the configured backoff and
  never report mid-retry (§3.6); already-written items dedupe on redelivery.
- A terminal failure reports **exactly once per LOST item** through the same
  §6 seam the single path uses; items already stored or deduplicated by an
  earlier attempt are tracked and never re-reported. Reports carry ids and
  labels only, never payload values.

### 9.3 Corruption safety (AC5)

An oversized or malformed delivered batch fails WHOLE before any write — the
well-formed items do not partially land. A failed batch DISPATCH at capture
degrades to the proven AT-021 single-item job per entry, so batching can never
lose an entry the single path would have delivered.

### 9.4 Batch test evidence

`tests/Feature/AuditBatchQueueTest.php` covers AC1–AC5: opt-in default and
sync/single-queue preservation; configurable bounded size/queue/connection;
per-item frozen time/actor/context/identity; duplicate delivery and
retry-after-transient storing one row per item; terminal-report-per-item with
no payload values; oversized/malformed failing whole; termination and
worker/console lifecycle flushes; and dispatch-failure fallback to single
jobs.
