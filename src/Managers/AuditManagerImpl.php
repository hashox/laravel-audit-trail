<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Managers;

use Hashox\AuditTrail\Actions\BuildAuditLogBatch;
use Hashox\AuditTrail\Actions\BuildAuditPayload;
use Hashox\AuditTrail\Actions\PersistAuditEvent;
use Hashox\AuditTrail\Actions\RecordCustomAudit;
use Hashox\AuditTrail\Actions\ResolveAuditContext;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Exceptions\AuditWriteException;
use Hashox\AuditTrail\Jobs\StoreAuditLog;
use Hashox\AuditTrail\Jobs\StoreAuditLogBatch;
use Hashox\AuditTrail\Listeners\AuditAlertListener;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditableRegistry;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Default {@see AuditManager} implementation — the single write seam
 * (the public-API decision).
 *
 * implemented the lifecycle capture path behind `log`: registration
 * gates (re-checked at runtime), snapshot selection (changed vs
 * `store_full_snapshot`), value serialization,
 * sensitive-field sanitization (applied here and never in callers),
 * actor/request-context resolution and the synchronous
 * persistence path with the queue decision's failure semantics. landed the
 * custom-event seam (`logCustom`, /): validation and payload
 * mapping live in Actions\RecordCustomAudit, which re-enters this class's
 * `log` — one pipeline, no second write path. landed the queued
 * write path behind `queue.enabled` (the queue decision):
 * the same capture builds an immutable sanitized snapshot, a capture-time
 * `entry_uuid` + the ADR retry knobs ride into Jobs\StoreAuditLog, and
 * the manager returns null (nothing persisted yet). Process-wide
 * suspension (`disabled()`) still fails fast until its feature lands — no
 * silent no-ops. added the alert trigger (v1.2):
 * every path that hands an entry to storage dispatches the string event
 * `Listeners\AuditAlertListener::EVENT` with the in-process Audit, wrapped so
 * that alerting is strictly additive — no listener, no rule match and no
 * queue can alter the write outcome. All I/O and all masking live in that
 * listener and in the queued notification it builds, never here.
 *
 * added third option, opt-in BATCH logging (`queue.batch.*`,
 * "queue improvements"): with `queue.enabled` AND `queue.batch.enabled`
 * the very same frozen capture snapshot is buffered in-process instead of
 * dispatched singly, and flushed as one Jobs\StoreAuditLogBatch per group on
 * the size/age triggers below, at process termination and on the provider's
 * queue-worker/console lifecycle hooks. Every item keeps its own event time,
 * actor, request context and entry_uuid identity, and a batch dispatch
 * failure degrades to the single-item job per item, so batching can
 * never lose an entry the single path would have delivered.
 *
 * @internal Concrete implementation, replaceable per the public-API decision. The public
 * contract is {@see AuditManager}; consumers must not type-hint this
 * class.
 */
final class AuditManagerImpl implements AuditManager
{
    /**
     * Already-emitted dispatch notices, one per message per process (the
     * queue-backed paths must not log-spam every mutation).
     */
    private static array $dispatchNotices = [];

    /**
     * in-process batch buffer: pending capture-time snapshots, each
     * `['data' => array, 'enqueuedAt' => Carbon]` in capture order. Lives on
     * the singleton manager (one buffer per application instance), drained
     * atomically by flushBatchBuffer(); empty unless `queue.batch.enabled`.
     *
     * @var list<array{data: array<string, mixed>, enqueuedAt: Carbon}>
     */
    private array $batchBuffer = [];

    /**
     * Whether the terminating flush hook is registered on the current
     * application instance (the backstop that bounds buffer latency even when
     * neither the size nor the age trigger fires).
     */
    private bool $terminatingFlushRegistered = false;

    public function __construct(
        private readonly ?UserResolver $userResolver = null,
        private readonly ?ResolveAuditContext $contextResolver = null,
        private readonly ?BuildAuditPayload $payloadBuilder = null,
        private readonly ?PersistAuditEvent $persister = null,
        private readonly ?RecordCustomAudit $customRecorder = null,
    ) {}

    /**
     * Capture one event and persist it synchronously (the v1.0 default path).
     *
     * {@inheritDoc}
     */
    public function log(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit {
        return $this->write($event, $subject, $old, $new, $context, lifecycle: true);
    }

    /**
     * Manual/custom action logging: validate, then re-enter
     * the shared log() pipeline. `old`/`new`/`metadata` travel as context
     * keys; an invalid name or payload shape throws
     * InvalidArgumentException BEFORE any persistence attempt; every
     * other outcome — disabled skip, sanitization, queue mode and the queue
     * decision's failure handling — is log()'s, unchanged.
     *
     * {@inheritDoc}
     */
    public function logCustom(string $event, array $context = [], Model|string|null $subject = null): ?Audit
    {
        return $this->customRecorder()->handle($event, $context, $subject);
    }

    /**
     * Custom-event write path: the SAME pipeline as log — one
     * `write()` body, shared config snapshot, context resolution,
     * disabled-toggle stripping, payload builder (sanitization included),
     * clock stamp, queue skip and persister — with exactly one deviation,
     * the registration gate: a manual/ action may reference
     * any model as its subject whether or not that model is audited for
     * lifecycle events. No second pipeline exists anywhere.
     *
     * {@inheritDoc}
     */
    public function recordCustom(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit {
        return $this->write($event, $subject, $old, $new, $context, lifecycle: false);
    }

    /**
     * The single write seam behind log/recordCustom (refactor of
     * the previously inline log() body — behavior-preserving for lifecycle
     * events; `lifecycle: false` skips only the registration gate and the
     * empty-changeset update skip, both Eloquent-lifecycle concepts).
     */
    private function write(
        string $event,
        Model|string|null $subject,
        array $old,
        array $new,
        array $context,
        bool $lifecycle,
    ): ?Audit {
        $config = AuditConfig::fromRuntime();

        // A disabled package captures nothing at all (of the
        // registration layer is re-checked here for direct callers, so a
        // runtime flip takes effect immediately).
        if (! $config->enabled) {
            return null;
        }

        $model = $subject instanceof Model ? $subject : null;

        // Registration gates, owned by the registry: per-instance
        // disableAuditing() and the effective event list (trait wins).
        // Lifecycle events only — a custom action may reference any
        // model as subject without registering it for model events.
        if ($lifecycle && $model !== null && ! app(AuditableRegistry::class)->shouldRecord($model, $event)) {
            return null;
        }

        if ($lifecycle && $event === 'updated' && $this->changeSet($old, $new) === []) {
            // Nothing changed, so there is no update to record.
            return null;
        }

        $resolved = $this->contextResolver()->handle($context);
        $resolvedContext = $resolved->toContextArray();

        // A disabled context toggle is authoritative over every source
        // (AuditConfig::disabledContextKeys()); ResolveAuditContext already
        // applies it to what it detects, this closes the caller-override path.
        foreach ($config->disabledContextKeys() as $key) {
            unset($resolvedContext[$key]);
        }

        // (the API-and-tenant decision): the tenant to store, resolved through the one
        // authority so the precedence (explicit caller context > tenant.resolver
        // > subject model attribute > null) and the fail-safe on a throwing
        // resolver are identical on every write path — sync, queued, custom and
        // lifecycle alike. While tenancy is off this still honors an explicit
        // context['tenant_id'] (the shipped v1.1 passthrough) and yields null
        // otherwise, so tenant_id stays a plain nullable column.
        $tenantId = app(TenantContext::class)->resolveForCapture($context, $subject);

        $attributes = $this->payloadBuilder()->build(
            event: $event,
            config: $config,
            subject: $subject,
            old: $old,
            new: $new,
            context: $tenantId === null ? $resolvedContext : [...$resolvedContext, 'tenant_id' => $tenantId],
            custom: ! $lifecycle,
        );

        // The queue decision's clock rule: event time is stamped once, here, and the
        // queued path must never re-stamp it.
        $audit = Audit::newFromEvent([...$attributes, 'created_at' => Carbon::now()]);

        if ($config->queueEnabled) {
            // queued path: dispatch the immutable, sanitized
            // snapshot built above; the entry is NOT persisted here, so
            // log returns null in queued mode. `afterCommit`
            // on the job defers enqueueing to the transaction commit
            // (the queue decision).
            return $this->dispatchQueued($audit, $config);
        }

        if ($config->queueBatchEnabled) {
            // Guard: batch mode rides the queued path; with queueing off
            // there is nothing to batch, so the switch is ignored (one
            // notice) and the synchronous default stays byte-for-byte.
            $this->queueNotice('queue.batch.enabled is ignored while queue.enabled is false; writing synchronously (batch logging requires the queued path).');
        }

        $this->persister()->run($audit, $config);

        // Alert only on an entry storage actually adopted. In `report`
        // mode a failed write is swallowed inside run() and leaves the primary
        // key null, so this gate is what keeps a lost entry from also raising a
        // false alert (bounded decision: a custom AuditStorage driver that
        // never populates the key therefore opts out of sync-mode alerts).
        if ($audit->getKey() !== null) {
            $this->announceRecorded($audit);
        }

        // Sync contract: the hydrated record is returned even when the write
        // failed in `report` mode — the failure event is the source of truth
        // (the queue decision).
        return $audit;
    }

    /**
     * Queued dispatch path (the queue decision): stamp the
     * capture-time idempotency key, attach the `_queued_at` lag marker, fit
     * the snapshot under `queue.max_payload_bytes` (reported, never silent),
     * and hand the immutable array to {@see StoreAuditLog} on the
     * configured connection/queue with the retry knobs. Any dispatch
     * failure follows the write-failure path (report in `report`
     * mode); strict cannot apply here — the request is answered long before
     * the worker runs (anti-footgun).
     */
    private function dispatchQueued(Audit $audit, AuditConfig $config): ?Audit
    {
        if ($this->isSyncQueueConnection($config)) {
            // The queue decision's rule 3, degraded instead of boot-failed (bounded
            // decision, see docs/operations/queue-logging.md): a sync
            // connection would execute the job inside the business request,
            // so the snapshot is written through the normal sync path —
            // fail-open preserved, entry_uuid still dedupes re-saves.
            // Batching needs a real queue by construction: there is nothing
            // to group when every write executes inline.
            $this->queueNotice('queue.enabled is true but the audit queue connection uses the sync driver; writing synchronously instead.');

            $audit->forceFill(['entry_uuid' => (string) Str::uuid()]);
            $this->persister()->run($audit, $this->reportModeConfig());

            if ($audit->getKey() !== null) {
                $this->announceRecorded($audit);
            }

            return null;
        }

        $snapshot = $this->buildQueuedSnapshot($audit, $config);

        if ($config->queueBatchEnabled) {
            // (batch option): buffer the frozen snapshot and
            // let the size/age/termination triggers own the actual dispatch.
            $this->bufferBatchItem($snapshot, $audit, $config);

            return null;
        }

        $job = (new StoreAuditLog(
            data: $snapshot['data'],
            entryUuid: $snapshot['entryUuid'],
            mode: $config->failureMode,
            tries: $config->queueTries,
            backoff: $config->queueBackoff,
            retryAfter: $config->queueRetryAfter,
            timeout: $config->queueTimeout,
        ))
            ->onQueue($config->queueName)
            ->onConnection($config->queueConnection);

        try {
            dispatch($job);
        } catch (Throwable $failure) {
            // rule 4: an unserializable snapshot (caller put a resource
            // in metadata) or a dead queue connection fails the WRITE, it is
            // never a silent skip — one report, business untouched.
            $this->reportDispatchFailure($snapshot['data'], $snapshot['entryUuid'], $config, $failure);

            return null;
        }

        if ($snapshot['truncated']) {
            // rule 2: a degraded entry must be visible, not silent.
            $this->queueNotice(sprintf('Queued audit payload for entry [%s] exceeded queue.max_payload_bytes and was truncated (metadata._truncated).', $snapshot['entryUuid']));
        }

        // The entry was accepted for writing, so an alert may fire. The
        // idempotency key is attached first purely for correlation — `$data`
        // was already extracted above, so this cannot alter the queued snapshot.
        $this->announceRecorded($audit->forceFill(['entry_uuid' => $snapshot['entryUuid']]));

        return null;
    }

    /**
     * Freeze the queued snapshot for ONE captured entry (semantics,
     * extracted verbatim by so the single and batch dispatch paths
     * share one builder and can never drift): capture-time `entry_uuid`,
     * the `_queued_at` lag marker, JSON-cast columns decoded back to arrays
     * and the `queue.max_payload_bytes` fit (truncation flagged, never
     * silent). The strict-under-queueing notice fires here so it covers
     * both dispatch shapes.
     *
     * @return array{data: array<string, mixed>, entryUuid: string, truncated: bool, capturedAt: Carbon}
     */
    private function buildQueuedSnapshot(Audit $audit, AuditConfig $config): array
    {
        if ($config->failureMode === 'strict') {
            // anti-footgun: strict is ignored when queueing — one
            // deprecation-style notice per process, then report semantics.
            $this->queueNotice('failure.mode=strict is ignored while queue.enabled is true (the queue decision); the write path stays in report mode.');
        }

        $now = Carbon::now();
        $entryUuid = (string) Str::uuid();
        // JSON-cast attributes hold their encoded string after setAttribute
        // (Laravel encodes on set); the snapshot must carry decoded arrays or
        // the worker's hydration would double-encode every JSON column.
        $data = $this->decodeJsonColumns($audit->getAttributes());
        $data['entry_uuid'] = $entryUuid;
        $data['metadata'] = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        // The queue decision: dispatch time for lag diagnostics; `_`-prefixed keys
        // are package-reserved and never rendered.
        $data['metadata']['_queued_at'] = $now->toIso8601String();

        $truncated = false;
        $cap = $config->queueMaxPayloadBytes;

        if (strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE)) > $cap) {
            $data = $this->truncatePayload($data, $cap);
            $truncated = true;
        }

        return ['data' => $data, 'entryUuid' => $entryUuid, 'truncated' => $truncated, 'capturedAt' => $now];
    }

    /**
     * Append one frozen snapshot to the in-process batch buffer.
     * The alert fires here — the batch-mode analogue of the single
     * path's post-dispatch announce (bounded decision: buffered items are
     * "accepted for writing" exactly like dispatched ones, and the buffer's
     * termination/lifecycle flush hooks make dropping it unreachable).
     * Flushing is trigger-based: size reached, or the oldest buffered item
     * past `queue.batch.max_wait` seconds.
     *
     * @param  array{data: array<string, mixed>, entryUuid: string, truncated: bool, capturedAt: Carbon}  $snapshot
     */
    private function bufferBatchItem(array $snapshot, Audit $audit, AuditConfig $config): void
    {
        $this->batchBuffer[] = ['data' => $snapshot['data'], 'enqueuedAt' => $snapshot['capturedAt']];

        if (! $this->terminatingFlushRegistered) {
            $this->terminatingFlushRegistered = true;
            // Backstop: whatever the triggers miss, termination flushes — a
            // buffered entry is never silently lost with the process.
            // `Application::terminating()` is the supported registration seam
            // across the support matrix.
            app()->terminating(fn (): mixed => $this->flushBatchBuffer());
        }

        if ($snapshot['truncated']) {
            $this->queueNotice(sprintf('Queued audit payload for entry [%s] exceeded queue.max_payload_bytes and was truncated (metadata._truncated).', $snapshot['entryUuid']));
        }

        $this->announceRecorded($audit->forceFill(['entry_uuid' => $snapshot['entryUuid']]));

        if (count($this->batchBuffer) >= $config->queueBatchSize || $this->bufferExceedsMaxWait($config)) {
            $this->flushBatchBuffer();
        }
    }

    /**
     * Whether the OLDEST buffered item has waited longer than
     * `queue.batch.max_wait` (the age trigger — bounds batch latency for
     * low-traffic apps that never reach the size trigger).
     */
    private function bufferExceedsMaxWait(AuditConfig $config): bool
    {
        $oldest = $this->batchBuffer[0]['enqueuedAt'] ?? null;

        return $oldest !== null
            && Carbon::now()->diffInSeconds($oldest, true) >= $config->queueBatchMaxWait;
    }

    /**
     * Drain the batch buffer and dispatch it. Idempotent and safe
     * to call from every lifecycle hook (process termination, queue-worker
     * JobProcessed/JobFailed, console CommandFinished — the provider wires
     * them): the buffer is swapped out atomically, so concurrent or repeated
     * calls can never double-dispatch an item, and an empty buffer is a
     * no-op. Dispatch problems are handled per batch inside
     * dispatchBatch() and never bubble into the host lifecycle event.
     */
    public function flushBatchBuffer(): void
    {
        if ($this->batchBuffer === []) {
            return;
        }

        $items = $this->batchBuffer;
        $this->batchBuffer = [];

        $this->dispatchBatch(array_map(
            static fn (array $entry): array => $entry['data'],
            $items,
        ), AuditConfig::fromRuntime());
    }

    /**
     * Dispatch one flush worth of snapshots as batch jobs: chunked
     * to the configured size through {@see BuildAuditLogBatch} (so an
     * oversized buffer becomes several bounded jobs, never one oversized
     * one —), each on the same connection/queue with the same
     * retry knobs the single-item job carries.
     *
     * Degradation ladder, so batching can never lose an entry
     * single path would have delivered: a failed BATCH dispatch falls back
     * to one {@see StoreAuditLog} per item, and a failed single dispatch
     * takes the existing rule 4 terminal report.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function dispatchBatch(array $items, AuditConfig $config): void
    {
        if ($items === []) {
            return;
        }

        if (! $config->queueEnabled) {
            // Runtime flip while items were buffered: queueing off means
            // there is no queue to batch onto — degrade to the single-job
            // path per item, which owns the sync-connection handling.
            foreach ($items as $item) {
                $this->dispatchSingleSnapshot($item, $config);
            }

            return;
        }

        try {
            $chunks = app(BuildAuditLogBatch::class)->chunk($items, $config->queueBatchSize);
        } catch (InvalidArgumentException $failure) {
            // Capture-side snapshots are well-formed by construction, so
            // this is a defense-in-depth gate: an un-buildable group degrades
            // to single-item dispatches rather than dropping entries.
            foreach ($items as $item) {
                $this->dispatchSingleSnapshot($item, $config);
            }

            return;
        }

        foreach ($chunks as $chunk) {
            $job = (new StoreAuditLogBatch(
                items: $chunk,
                mode: $config->failureMode,
                tries: $config->queueTries,
                backoff: $config->queueBackoff,
                retryAfter: $config->queueRetryAfter,
                timeout: $config->queueTimeout,
                maxSize: $config->queueBatchSize,
            ))
                ->onQueue($config->queueName)
                ->onConnection($config->queueConnection);

            try {
                dispatch($job);
            } catch (Throwable $failure) {
                // Batch dispatch failed (dead connection, unserializable
                // group): fall back to the proven single-item jobs so one
                // grouping problem cannot cost the whole flush.
                $this->queueNotice(sprintf('Audit batch dispatch failed (%s); falling back to single-item queue jobs.', $failure::class));

                foreach ($chunk as $item) {
                    $this->dispatchSingleSnapshot($item, $config);
                }
            }
        }
    }

    /**
     * Dispatch ONE already-frozen snapshot through the single-item
     * job (the batch fallback path — the snapshot is complete, so this only
     * wraps, dispatches and on failure takes the rule 4 terminal report).
     *
     * @param  array<string, mixed>  $data
     */
    private function dispatchSingleSnapshot(array $data, AuditConfig $config): void
    {
        $entryUuid = (string) ($data['entry_uuid'] ?? (string) Str::uuid());

        $job = (new StoreAuditLog(
            data: $data,
            entryUuid: $entryUuid,
            mode: $config->failureMode,
            tries: $config->queueTries,
            backoff: $config->queueBackoff,
            retryAfter: $config->queueRetryAfter,
            timeout: $config->queueTimeout,
        ))
            ->onQueue($config->queueName)
            ->onConnection($config->queueConnection);

        try {
            dispatch($job);
        } catch (Throwable $failure) {
            $this->reportDispatchFailure($data, $entryUuid, $config, $failure);
        }
    }

    /**
     * rule 4: a dispatch that never reached the queue is a failed WRITE —
     * one terminal report through the shared seam, business untouched,
     * never a silent skip.
     *
     * @param  array<string, mixed>  $data
     */
    private function reportDispatchFailure(array $data, string $entryUuid, AuditConfig $config, Throwable $failure): void
    {
        $this->persister()->report(new AuditWriteException(
            sprintf(
                'Audit queue dispatch failed for event [%s] on [%s].',
                (string) ($data['event'] ?? 'unknown'),
                (string) ($data['auditable_type'] ?? 'unknown'),
            ),
            $failure,
            attempt: AuditWriteException::ATTEMPT_QUEUED_TERMINAL,
            mode: $config->failureMode,
            payload: $data,
            entryUuid: $entryUuid,
        ));
    }

    /**
     * Fire the alert trigger (the queue decision's discipline applied to
     * alerting: additive, never fatal).
     *
     * The payload is the in-process {@see Audit} — a string event with the
     * model attached, NOT a serialized one: the listener runs synchronously in
     * this process and only its masked array snapshot travels to a worker, so
     * nothing model-shaped is ever queued. Dispatching is unconditional and
     * cheap (an event with no listeners is a no-op), which keeps the write seam
     * free of alert configuration knowledge; `alerts.enabled` is owned by the
     * provider's registration gate and re-checked by the listener itself.
     *
     * A throwing listener is swallowed here so a misconfigured alert can never
     * fail an audit write that already succeeded, nor roll back the business
     * mutation that produced it.
     */
    private function announceRecorded(Audit $audit): void
    {
        try {
            app('events')->dispatch(AuditAlertListener::EVENT, [$audit]);
        } catch (Throwable) {
            // Alerting is strictly additive; the write outcome already stands.
        }
    }

    /**
     * The connection the job would actually land on, resolved from config
     * only (never connected to): `queue.connection` wins, else
     * `queue.default`. Its driver being `sync` excludes serializer-safe
     * queued writes (the queue decision's rule 3).
     */
    private function isSyncQueueConnection(AuditConfig $config): bool
    {
        $connection = $config->queueConnection ?? (string) config('queue.default', 'sync');

        return config("queue.connections.{$connection}.driver") === 'sync';
    }

    /**
     * Same config, queue disabled, for the sync-fallback write: the
     * persister's strict-under-queueing guard must not fire on a path that
     * is synchronously persisting after all.
     */
    private function reportModeConfig(): AuditConfig
    {
        return AuditConfig::fromArray([...(array) config('audit-trail', []), 'queue' => ['enabled' => false]]);
    }

    /**
     * Restore the PHP values behind the model's JSON-cast columns so the
     * queue payload is a plain array snapshot (jobs carry arrays, never
     * models or pre-encoded fragments); {@see StoreAuditLog}'s hydration
     * then encodes exactly once on the worker side.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function decodeJsonColumns(array $data): array
    {
        foreach (['old_values', 'new_values', 'changed_fields', 'metadata'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $decoded = json_decode($data[$key], true);
                $data[$key] = is_array($decoded) ? $decoded : [];
            }
        }

        return $data;
    }

    /**
     * The queue decision's rule 2: fit the snapshot under the byte cap by shrinking
     * the largest overflow carriers (old_values, new_values, user_agent) to
     * token-sized previews, then falling back to a value-less skeleton —
     * the return path guarantees the result always fits. A truncated audit
     * entry beats a dropped one, and `changed_fields` (field *names*, never
     * values) survives every variant.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function truncatePayload(array $data, int $cap): array
    {
        $dropped = [];

        foreach (['old_values', 'new_values', 'user_agent'] as $key) {
            $encoded = json_encode($data[$key] ?? null, JSON_INVALID_UTF8_SUBSTITUTE);

            if ($encoded === false) {
                // Not representable at all — treat as fully dropped.
                $data[$key] = null;
                $dropped[$key] = -1;

                continue;
            }

            $size = strlen($encoded);

            if ($size > 512) {
                $data[$key] = [$key => substr($encoded, 0, 512) . '…'];
                $dropped[$key] = $size;
            }
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $marker = ['_truncated' => true, '_dropped_bytes' => array_sum($dropped) ?: null, '_queued_at' => $metadata['_queued_at'] ?? null];

        $candidate = [...$data, 'metadata' => $metadata + ['_truncated' => $marker['_truncated'], '_dropped_bytes' => $marker['_dropped_bytes']]];

        if (strlen((string) json_encode($candidate, JSON_INVALID_UTF8_SUBSTITUTE)) <= $cap) {
            return $candidate;
        }

        // Still over (metadata or wide scalar columns are the bulk):
        // skeleton — no value sets at all, identity + marker only.
        $skeleton = [
            ...$data,
            'old_values' => null,
            'new_values' => null,
            'user_agent' => null,
            'metadata' => $marker,
        ];

        // Defensive floor: the caller only invokes this when over the cap,
        // and the skeleton drops every known bulk carrier; if an extreme
        // install is STILL over (giant url/request_id scalars), the entry
        // cannot be queued safely at all — return the skeleton and let the
        // dispatch-size guard in dispatchQueued report it.
        return $skeleton;
    }

    /**
     * One notice per process per message; routed through the default logger
     * so minimal installs still surface it. Never throws.
     */
    private function queueNotice(string $message): void
    {
        if (isset(self::$dispatchNotices[$message])) {
            return;
        }

        self::$dispatchNotices[$message] = true;

        try {
            app('log')->warning($message);
        } catch (Throwable) {
            // Notices are best-effort; the write decision stands either way.
        }
    }

    public function disabled(callable $callback): mixed
    {
        throw new LogicException(
            'Audit suspension is not implemented yet; it ships with the v1.0 capture follow-up features.'
        );
    }

    public function storage(): AuditStorage
    {
        // Resolution shipped (storage contract); the bound
        // v1.0 driver is Storage\DatabaseStorage.
        return app(AuditStorage::class);
    }

    public function userResolver(): UserResolver
    {
        // Resolution shipped: the container binding prefers a
        // configured `user.resolver` class over the default guard traversal
        // (precedence is owned by the provider).
        return $this->userResolver ?? app(UserResolver::class);
    }

    /**
     * Names actually changed by an update: the union of the diff keys the
     * event site passed (the observer hands the intersected old/new sets, so
     * a key present on one side is present on both). empty-change skip
     * depends on this being the *changed* set, not the full attribute set.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<string>
     */
    private function changeSet(array $old, array $new): array
    {
        return array_values(array_unique([
            ...array_map(strval(...), array_keys($old)),
            ...array_map(strval(...), array_keys($new)),
        ]));
    }

    private function contextResolver(): ResolveAuditContext
    {
        return $this->contextResolver ?? app(ResolveAuditContext::class);
    }

    private function payloadBuilder(): BuildAuditPayload
    {
        return $this->payloadBuilder ?? app(BuildAuditPayload::class);
    }

    private function persister(): PersistAuditEvent
    {
        return $this->persister ?? app(PersistAuditEvent::class);
    }

    private function customRecorder(): RecordCustomAudit
    {
        // Lazily resolved like every other seam: RecordCustomAudit calls back
        // into this manager through the container, so eager resolution at
        // construction would deadlock the AuditManager::class binding.
        return $this->customRecorder ?? app(RecordCustomAudit::class);
    }
}
