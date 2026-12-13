<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\ApprovalWorkflowAdapter;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The approval-workflow coordinator ("approval workflow
 * connection", v2.0).
 *
 * ONE class owns the whole state machine — the vocabulary, the
 * ordering rule ("an audited change cannot be marked applied before
 * approval"), the duplicate/replay idempotency, the tenant-safe
 * metadata shape and the optional adapter notification — so no
 * caller, listener or host adapter can re-invent or widen a rule (the
 * TenantContext single-authority precedent).
 *
 * Recording reuses the custom-write seam
 * ({@see AuditManager::recordCustom()}): there is deliberately NO second
 * write path, so actor/request-context resolution, sensitive-field
 * sanitization, the tenant capture precedence from the API-and-tenant
 * decision, the queued-write mode and the queue decision's report/strict
 * failure semantics all stay owned by the manager. An
 * approval transition is stored as one audit entry per state change, event
 * name `{approval.event_prefix}.{state}` (default `approval.requested`,
 * `approval.pending`, `approval.approved`, `approval.applied`,
 * `approval.rejected`), with the correlation data in `metadata`:
 *
 * approval_reference  the workflow chain id (host-supplied)
 * approval_state      the state this entry records
 * approval_callback_id  the external delivery id when one was supplied
 * approval_history    cumulative [{state, callback_id, recorded_at}, …] so
 * the chain reconstructs from the newest entry alone
 *
 * State machine (bounded decision, names only the happy
 * chain; the QA note requires a rejection path, and out-of-scope item 6
 * forbids growing a full approval product):
 *
 * requested → (chain start; any prior state refuses it — a replayed
 * "requested" callback is refused, never re-recorded)
 * pending   → requested|pending   (optional re-notify step)
 * approved → requested|pending (pending is skippable: the chain
 * is an example, not a mandatory stop)
 * applied → approved (the ONLY predecessor; anything
 * else, including a missing chain, refuses)
 * rejected  → requested|pending   (terminal)
 *
 * `applied` and `rejected` are terminal: any different later state is
 * refused. Re-recording the state a chain is already in is the duplicate /
 * replayed-callback case: it is idempotent — the existing entry is
 * returned, no second row is written and the adapter is NOT notified again.
 * A redelivered callback carrying an `approval_callback_id` already present
 * in the chain history is likewise answered with the entry that recorded it.
 *
 * Ordering/idempotency reads use the shared query seam ({@see AuditLogQuery})
 * with `created_at,id` chronological order plus the deterministic
 * an explicit `id` tiebreaker — the same-second-rows discipline —
 * so a replay immediately after the original still sees the prior state.
 * Bounded decision: the in-flight window of `queue.enabled` mode
 * keeps the package's documented at-least-once, no-idempotency-window
 * semantics — a replay that arrives before the worker
 * persisted the original is a storage-level duplicate, deduped only by
 * `entry_uuid` delivery, not by this history read.
 *
 * Tenant safety (the API-and-tenant decision): the stored `tenant_id` follows the standard
 * capture precedence, and while `tenant.enabled` is on the history read is
 * restricted to rows carrying the SAME resolved tenant — a callback arriving
 * in another tenant's scope can neither see nor extend this tenant's chain
 * (no cross-tenant interference, no existence leak: the foreign row is
 * treated as absent). A null-scope caller on an isolated deployment is
 * refused outright (the fail-closed precedent).
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is the {@see ApprovalWorkflowAdapter} and
 * {@see \Hashox\AuditTrail\Contracts\ProvidesApprovalTransition}
 * contracts plus the `audit-trail.approval.*` config keys.
 */
final class ApprovalAuditCoordinator
{
    /** The chain states plus the bounded-decision terminal `rejected`. */
    public const STATE_REQUESTED = 'requested';

    public const STATE_PENDING = 'pending';

    public const STATE_APPROVED = 'approved';

    public const STATE_APPLIED = 'applied';

    public const STATE_REJECTED = 'rejected';

    /** @var list<string> */
    public const STATES = [
        self::STATE_REQUESTED,
        self::STATE_PENDING,
        self::STATE_APPROVED,
        self::STATE_APPLIED,
        self::STATE_REJECTED,
    ];

    /**
     * Allowed predecessor states per target state (see the class docblock).
     * An empty list means "starts the chain" (no prior state may exist).
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_FROM = [
        self::STATE_REQUESTED => [],
        self::STATE_PENDING => [self::STATE_REQUESTED, self::STATE_PENDING],
        self::STATE_APPROVED => [self::STATE_REQUESTED, self::STATE_PENDING],
        self::STATE_APPLIED => [self::STATE_APPROVED],
        self::STATE_REJECTED => [self::STATE_REQUESTED, self::STATE_PENDING],
    ];

    /**
     * Bounds for the host-supplied correlation strings: a reference/callback
     * id is an identifier, not free text — floored so a chain can never carry
     * an unbounded blob into `metadata` (the queue.max_payload_bytes carrier
     * discipline), and short enough for any JSON column on every supported
     * driver.
     */
    private const MAX_REFERENCE_LENGTH = 190;

    /**
     * Cap for the cumulative `approval_history` list (newest kept): bounds
     * the metadata of a long-lived chain so each entry stays a fixed-size
     * carrier regardless of how many transitions the workflow ran.
     */
    private const MAX_HISTORY_ENTRIES = 100;

    /**
     * Record one approval state transition for a persisted subject.
     *
     * @param  string  $state  one of {@see self::STATES}
     * @param Model $subject the audited change's persisted subject (required columns)
     * @param  string  $reference  the workflow chain reference (non-empty)
     * @param string|null $callbackId the external delivery id for replay detection, optional
     * @param  array<string, mixed>  $old  proposed-change values before the approval subject (sanitized by the pipeline)
     * @param  array<string, mixed>  $new  proposed-change values after
     * @param array<string, mixed> $context keys; `metadata` and `tenant_id` are additionally recognized
     * @return Audit|null  the newly written entry, the existing entry for a
     * duplicate/replay, or null when the write was
     * skipped (feature off — fail-closed — or queued mode,
     * the recordCustom contract)
     *
     * @throws InvalidArgumentException for an invalid state, reference or subject (programming error, before any read/write)
     * @throws LogicException for a refused transition: ordering violation, replayed chain start, or a null-scope caller while tenancy is on
     */
    public function record(
        string $state,
        Model $subject,
        string $reference,
        ?string $callbackId = null,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit {
        $state = $this->validateState($state);
        $reference = $this->validateReference($reference);
        $callbackId = $this->validateCallbackId($callbackId);

        // requires auditable_type AND auditable_id — the package never
        // fabricates a subject (the RecordCustomAudit rule, enforced
        // here so the refusal precedes any read).
        if ($subject->getKey() === null) {
            throw new InvalidArgumentException(
                'An approval transition must reference a persisted Eloquent model as its subject ( requires auditable_type and auditable_id).'
            );
        }

        // fail-closed gates: a disabled package or a disabled feature
        // records nothing at all (the alerts listener re-check precedent — a
        // runtime flip silences the seam immediately).
        if (! (bool) config('audit-trail.enabled', true)
            || ! (bool) config('audit-trail.approval.enabled', false)) {
            return null;
        }

        $tenants = app(TenantContext::class);

        // Per the API-and-tenant decision: while isolation is on, a caller that
        // resolves to no tenant is refused — never silently allowed to write
        // null-scoped approval metadata into an isolated deployment.
        if ($tenants->enabled() && ! $tenants->hasReadableScope()) {
            throw new LogicException(
                'An approval transition requires a resolvable tenant scope while audit-trail tenant isolation is enabled (fail-closed, the API-and-tenant decision).'
            );
        }

        // The tenant this chain stores, resolved through the ONE authority and
        // the API-and-tenant decision's precedence, passed explicitly so the
        // history read below and the stored row can never disagree.
        $tenantId = $tenants->resolveForCapture($context, $subject);
        [$history, $priorRow] = $this->readChain($subject, $reference, $tenantId, $tenants);

        // A redelivered callback id, or a re-sent state the chain is
        // already in, is answered with the existing entry — no second row, no
        // second adapter notification.
        if ($priorRow !== null) {
            $last = $history === [] ? null : $history[count($history) - 1];
            $replayedCallback = $callbackId !== null && $this->historyHasCallback($history, $callbackId);

            if ($replayedCallback || ($last !== null && ($last['state'] ?? null) === $state)) {
                return $priorRow;
            }
        }

        $this->assertTransitionAllowed($state, $history);

        $hostMetadata = $context['metadata'] ?? [];
        $metadata = $this->buildMetadata($state, $reference, $callbackId, $history, is_array($hostMetadata) ? $hostMetadata : []);

        $entry = app(AuditManager::class)->recordCustom(
            $this->eventName($state),
            $subject,
            $old,
            $new,
            [
                ...$context,
                'metadata' => $metadata,
                // Explicit passthrough of the authoritatively resolved tenant:
                // resolveForCapture() precedence step 1 returns it unchanged,
                // so the stored row always matches the scope the chain was
                // read.
                'tenant_id' => $tenantId,
            ],
        );

        // Queued mode: recordCustom dispatched the snapshot and
        // returned null — nothing adopted yet, so the adapter is not notified
        // (bounded decision, see the contract docblock). The audit metadata
        // itself still travels through the queue untouched.
        if ($entry !== null && $entry->getKey() !== null) {
            $this->notifyAdapter($entry, $state, $reference);
        }

        return $entry;
    }

    /**
     * The audit event name for a state: `{approval.event_prefix}.{state}`
     * (default prefix `approval`, the docs/custom-events.md namespacing
     * convention). The prefix is validated to the custom-event name floor so
     * a malformed config value can never produce an unrecordable name.
     */
    private function eventName(string $state): string
    {
        $prefix = config('audit-trail.approval.event_prefix', 'approval');
        $prefix = is_string($prefix) ? trim($prefix) : '';

        if ($prefix === '' || preg_match('/^[^\s\p{C}][^\s\p{C}]{0,200}$/u', $prefix) !== 1) {
            $prefix = 'approval';
        }

        return $prefix . '.' . $state;
    }

    // ------------------------------------------------------------------
    // Chain history read (ordering + idempotency evidence)
    // ------------------------------------------------------------------

    /**
     * Read the transition chain for one subject + reference.
     *
     * Uses the shared query seam: `forRecord()` ANDs the subject predicate
     * onto the same builder every package read composes on (indexed
     * auditable_type+auditable_id prefix), and `chronological(oldest)`
     * gives the deterministic `created_at,id` ordering the timeline
     * froze — so "the newest entry" is unambiguous even for same-second rows.
     * The event-name filter and the reference match are decoded in PHP from
     * the JSON-cast metadata rather than through driver-specific JSON SQL
     * (for the portability the support decision asks for); the candidate set is one record's approval
     * events, bounded by the table's index.
     *
     * Tenant scoping: while isolation is on, only rows carrying the
     * chain's resolved tenant count — a row written under another tenant is
     * treated as absent, so a cross-tenant replay can neither extend nor
     * restart this chain and learns nothing about the foreign row.
     *
     * @return array{0: list<array<string, mixed>>, 1: Audit|null}  cumulative history (chain order) and the newest chain entry
     */
    private function readChain(Model $subject, string $reference, int|string|null $tenantId, TenantContext $tenants): array
    {
        $rows = (new AuditLogQuery())
            ->forRecord($subject::class, (string) $subject->getKey())
            ->chronological('oldest')
            ->toBase()
            ->whereIn('event', array_map(fn (string $state): string => $this->eventName($state), self::STATES))
            ->get();

        $history = [];
        $priorRow = null;

        foreach ($rows as $row) {
            if (! $row instanceof Audit) {
                continue;
            }

            if ($tenants->enabled() && ! $this->sameTenant($row->tenant_id, $tenantId)) {
                continue;
            }

            $metadata = is_array($row->metadata) ? $row->metadata : [];

            if ((string) ($metadata['approval_reference'] ?? '') !== $reference) {
                continue;
            }

            $priorRow = $row;
            $rowHistory = $metadata['approval_history'] ?? null;

            if (is_array($rowHistory) && $rowHistory !== []) {
                // Each entry carries the cumulative history, so the newest
                // matching row is the whole chain; the fallback below covers
                // rows whose history was truncated away by the queue payload
                // cap (metadata._truncated).
                $history = array_values(array_filter(
                    $rowHistory,
                    static fn (mixed $item): bool => is_array($item),
                ));
            } else {
                $history[] = [
                    'state' => (string) ($metadata['approval_state'] ?? ''),
                    'callback_id' => isset($metadata['approval_callback_id']) ? (string) $metadata['approval_callback_id'] : null,
                    'recorded_at' => $row->created_at?->toDateTimeString(),
                ];
            }
        }

        return [$history, $priorRow];
    }

    /**
     * Tenant equality as stored strings (the TenantContext::recordVisible
     * comparison discipline); null matches only null.
     */
    private function sameTenant(int|string|null $rowTenant, int|string|null $chainTenant): bool
    {
        if ($rowTenant === null || $chainTenant === null) {
            return $rowTenant === $chainTenant;
        }

        return (string) $rowTenant === (string) $chainTenant;
    }

    /**
     * Whether a callback id was already delivered anywhere in the chain (replay
     * evidence — an external workflow re-sending one delivery under a different
     * state is still the same replayed callback).
     *
     * @param  list<array<string, mixed>>  $history
     */
    private function historyHasCallback(array $history, string $callbackId): bool
    {
        foreach ($history as $item) {
            if ((string) ($item['callback_id'] ?? '') === $callbackId) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // State machine (ordering, duplicate semantics)
    // ------------------------------------------------------------------

    /**
     * Refuse every transition the state machine does not allow. The rule
     * is the `applied` arm: its only predecessor is `approved`, and a chain
     * with no prior state can only ever start at `requested` — so "applied
     * before approval" is unreachable through this seam, whatever the
     * external workflow claims.
     *
     * @param  list<array<string, mixed>>  $history
     *
     * @throws LogicException
     */
    private function assertTransitionAllowed(string $state, array $history): void
    {
        $last = $history === [] ? null : (string) ($history[count($history) - 1]['state'] ?? '');

        if ($last === null) {
            if ($state !== self::STATE_REQUESTED) {
                throw new LogicException(
                    "Approval transition [{$state}] was refused: the chain has no recorded [requested] state yet (ordering)."
                );
            }

            return;
        }

        if (! in_array($last, self::ALLOWED_FROM[$state], true)) {
            $expected = self::ALLOWED_FROM[$state] === []
                ? 'no prior state'
                : 'a prior [' . implode('] or [', self::ALLOWED_FROM[$state]) . '] state';

            throw new LogicException(
                "Approval transition [{$last} -> {$state}] was refused: [{$state}] requires {$expected} (ordering)."
            );
        }
    }

    /**
     * The metadata block for a new chain entry: the cumulative history plus
     * this transition appended (tail-capped, newest kept), joined UNDER the
     * host-supplied metadata so the package keys always win — a caller can
     * never forge `approval_state`/`approval_history` values past the state
     * machine. Everything travels through the manager's sanitizer pass
     * (in host metadata are stripped before persistence).
     *
     * @param  list<array<string, mixed>>  $history
     * @param  array<string, mixed>  $hostMetadata
     * @return array<string, mixed>
     */
    private function buildMetadata(string $state, string $reference, ?string $callbackId, array $history, array $hostMetadata): array
    {
        $full = [...$history, [
            'state' => $state,
            'callback_id' => $callbackId,
            'recorded_at' => now()->toDateTimeString(),
        ]];

        if (count($full) > self::MAX_HISTORY_ENTRIES) {
            $full = array_slice($full, -self::MAX_HISTORY_ENTRIES);
        }

        return [
            ...$hostMetadata,
            'approval_reference' => $reference,
            'approval_state' => $state,
            'approval_callback_id' => $callbackId,
            'approval_history' => $full,
        ];
    }

    // ------------------------------------------------------------------
    // Adapter notification (opt-in, additive failure discipline)
    // ------------------------------------------------------------------

    /**
     * Notify the configured adapter AFTER the entry was adopted. Strictly
     * additive (the announceRecorded discipline): a missing, disabled or
     * throwing adapter can never fail the recorded transition — a throwable
     * is caught and reported once as an application-log warning, never as an
     * audit-write failure and never into the host's business action.
     */
    private function notifyAdapter(Audit $entry, string $state, string $reference): void
    {
        $adapter = $this->resolveAdapter();

        if ($adapter === null) {
            return;
        }

        try {
            $adapter->onTransition($entry, $state, $reference);
        } catch (Throwable $failure) {
            try {
                app('log')->warning(sprintf(
                    'Approval workflow adapter [%s] failed to sync the recorded [%s] transition (%s); the audit entry stands.',
                    $adapter::class,
                    $state,
                    $failure::class,
                ));
            } catch (Throwable) {
                // Reporting is best-effort; the write outcome stands either way.
            }
        }
    }

    /**
     * The live adapter instance, or null while the seam has none: the
     * container binding (installed by the provider from `approval.adapter`,
     * the tenant.resolver precedent) always resolves — a disabled feature, an
     * absent/unusable configured class or a throwing constructor degrades to
     * the binding's inert no-op, so notification is skipped rather than
     * crashing (fail-safe, never fail-loud).
     */
    private function resolveAdapter(): ?ApprovalWorkflowAdapter
    {
        try {
            $adapter = app(ApprovalWorkflowAdapter::class);
        } catch (Throwable) {
            return null;
        }

        return $adapter instanceof ApprovalWorkflowAdapter ? $adapter : null;
    }

    // ------------------------------------------------------------------
    // Input validation (programming errors, before any read/write)
    // ------------------------------------------------------------------

    private function validateState(string $state): string
    {
        $state = trim($state);

        if (! in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException(
                'Unknown approval state [' . $state . ']; expected one of: ' . implode(', ', self::STATES) . '.'
            );
        }

        return $state;
    }

    private function validateReference(string $reference): string
    {
        $reference = trim($reference);

        if ($reference === '' || strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            throw new InvalidArgumentException(
                'The approval reference must be a non-empty string of at most ' . self::MAX_REFERENCE_LENGTH . ' characters.'
            );
        }

        return $reference;
    }

    private function validateCallbackId(?string $callbackId): ?string
    {
        if ($callbackId === null) {
            return null;
        }

        $callbackId = trim($callbackId);

        if ($callbackId === '') {
            return null;
        }

        if (strlen($callbackId) > self::MAX_REFERENCE_LENGTH) {
            throw new InvalidArgumentException(
                'The approval callback id must be at most ' . self::MAX_REFERENCE_LENGTH . ' characters when provided.'
            );
        }

        return $callbackId;
    }
}
