<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;

/**
 * The optional approval-workflow seam ("approval workflow
 * connection", v2.0).
 *
 * Shape rationale (a bounded decision): asks only that the audit
 * trail "can connect with approval plugin" and names the state chain
 * `Change requested -> Pending approval -> Approved -> Applied`. The package
 * therefore ships NO approval product and assumes NO third-party package
 * (out-of-scope item 6 "complex approval workflow", item 7 "external
 * third-party integrations unless optional"): this contract is the narrow,
 * OPTIONAL sync seam a host's own approval plugin implements, and the single
 * authority for the state machine, ordering, idempotency and
 * tenant-safe metadata is the internal coordinator
 * (`Actions\ApprovalAuditCoordinator`) — an adapter can never widen it.
 *
 * Wiring (opt-in on three levels): `audit-trail.approval.enabled` must
 * be true, `approval.adapter` must name a class implementing this contract
 * (or the host rebinds the contract in the container — the
 * `user.resolver`/`tenant.resolver` binding precedent), and the coordinator
 * only ever calls the adapter AFTER an audit entry was recorded. With the
 * shipped defaults no adapter is resolved and nothing is notified.
 *
 * Failure contract (the queue decision's discipline applied to the seam): the audit
 * write already stands when `onTransition()` runs, so an implementation must
 * NOT throw to veto a transition — a throwable is caught by the coordinator
 * and reported once as a warning through the application log (never as an
 * audit-write failure, never into the host's business action). An adapter
 * that must reliably drive the external workflow should queue its own retry.
 *
 * SAFEGUARD: the entry's metadata is already sanitized by the write pipeline
 * (excluded names never survive it), but an implementation must still
 * never log or persist credentials, tokens or other secrets it receives.
 *
 * Public API per (`src/Contracts/*`); adding methods is additive,
 * removal is major-only (the public-API decision).
 */
interface ApprovalWorkflowAdapter
{
    /**
     * Notify the external workflow that one approval state transition was
     * recorded as a tenant-safe audit entry.
     *
     * Called once per newly recorded transition — never for a duplicate or
     * refused one (the coordinator's idempotency/ordering gates run first),
     * and never while `queue.enabled` defers the write (bounded decision,
     * A queued entry is not yet persisted, so there is no adopted row
     * to sync; the audit metadata itself still travels through the queue).
     *
     * @param  Audit  $audit  the persisted entry carrying the approval metadata (`approval_reference`, `approval_state`, `approval_history`, …)
     * @param  string  $state  the newly recorded state (coordinator `STATES` vocabulary)
     * @param  string  $reference  the workflow reference correlating the transition chain
     */
    public function onTransition(Audit $audit, string $state, string $reference): void;
}

/**
 * Declaration contract for host application events that represent one
 * approval-workflow callback.
 *
 * The `audit-trail.approval.events` config map lists event classes the
 * package listener (`Listeners\ApprovalAuditListener`) attaches to at boot —
 * the `custom_events` registration precedent. Like
 * {@see ProvidesAuditPayload} contract, the package deliberately NEVER
 * reflects into host event properties (secret-leak risk): only an event
 * declaring its transition through this contract is recorded, any other
 * dispatched instance is skipped.
 *
 * The returned values are validated by the coordinator before anything is
 * persisted: an unknown state, a blank reference or an unpersisted subject is
 * a host programming error (InvalidArgumentException) on the manual
 * `coordinator->record()` path, and is swallowed on the listener path so a
 * bad callback can never break the host's own event dispatch loop.
 *
 * Public API per (`src/Contracts/*`).
 */
interface ProvidesApprovalTransition
{
    /**
     * The workflow reference correlating this callback with its transition
     * chain (e.g. the approval plugin's request id). Non-empty string.
     */
    public function approvalReference(): string;

    /**
     * The declared target state. Must be one of the coordinator's
     * vocabulary: `requested`, `pending`, `approved`, `applied`, plus the
     * bounded-decision terminal `rejected` (the QA note rejection path).
     */
    public function approvalState(): string;

    /**
     * The audited change's subject — MUST be a persisted Eloquent model
     * (requires `auditable_type` and `auditable_id`; the package never
     * fabricates a subject, the established precedent).
     */
    public function approvalSubject(): Model;

    /**
     * The external workflow's own delivery/callback identifier, when it has
     * one. A redelivered callback carrying the same id is recognized as a
     * replay and answered with the already-recorded entry.
     */
    public function approvalCallbackId(): ?string;

    /**
     * The proposed change values the approval chain is about, as
     * `['old' => [...], 'new' => [...], 'metadata' => [...]]` — every key
     * optional. An optional `context` key may add keys (e.g.
     * `tenant_id`); a `context['metadata']` value wins over the top-level
     * `metadata` key. Values travel through the standard write pipeline, so
     * sensitive names are stripped before persistence.
     *
     * @return array<string, mixed>
     */
    public function approvalPayload(): array;
}
