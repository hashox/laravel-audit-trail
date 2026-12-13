<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Listeners;

use Hashox\AuditTrail\Actions\ApprovalAuditCoordinator;
use Hashox\AuditTrail\Contracts\ProvidesApprovalTransition;
use Throwable;

/**
 * The package-side listener registered for every application event class in
 * `audit-trail.approval.events` ("approval workflow
 * connection", v2.0).
 *
 * Registered by the provider as the string listener
 * `ApprovalAuditListener@handle` — the same container-resolved pattern
 * {@see CustomAuditListener} and the observer use — so the class stays
 * swappable per the public-API decision. It is attached only while BOTH `audit-trail.enabled`
 * and `audit-trail.approval.enabled`; with the shipped defaults
 * no listener exists at all, so a default install pays nothing.
 *
 * Behavior contract:
 * - like the {@see CustomAuditListener}, the package NEVER reflects
 * into host event properties (secret-leak risk): only an event implementing
 * {@see ProvidesApprovalTransition} can declare its transition, so a
 * registered event without the contract is **skipped** rather than
 * fabricated;
 * - every declared transition funnels through the ONE state-machine authority
 * {@see ApprovalAuditCoordinator} — this listener owns no ordering,
 * idempotency or tenant logic of its own (all live there);
 * - a capture failure never turns into an uncaught listener exception: the
 * coordinator's storage failures are owned by the queue decision's report/strict
 * discipline inside the manager, and a validation/ordering programming
 * error (unknown state, blank reference, unpersisted subject, applied
 * before approval) is swallowed here so a replayed or out-of-order
 * callback can never break the host's own event dispatch loop. The manual
 * `coordinator->record()` path is where the same error surfaces loudly to
 * the caller (the CustomAuditListener split).
 *
 * @internal Implementation detail (src/Listeners/*); the public
 * surface is the `audit-trail.approval.*` config keys and the
 * {@see ProvidesApprovalTransition} /
 * {@see \Hashox\AuditTrail\Contracts\ApprovalWorkflowAdapter}
 * contracts.
 */
final class ApprovalAuditListener
{
    public function __construct(
        private readonly ApprovalAuditCoordinator $coordinator,
    ) {}

    /**
     * Laravel hands the dispatched event instance to the single-parameter
     * listener. Only transition-declaring events can produce a schema-valid,
     * ordering-checked record; everything else is ignored.
     */
    public function handle(object $event): void
    {
        // Re-checked at call time, not only at registration: a runtime flip to
        // false silences the seam immediately (the alerts/custom listener
        // precedent), and a stale registration can never record while off.
        if (! (bool) config('audit-trail.enabled', true)
            || ! (bool) config('audit-trail.approval.enabled', false)) {
            return;
        }

        if (! $event instanceof ProvidesApprovalTransition) {
            // No declared transition → cannot satisfy the required
            // subject columns or the state machine without inventing data;
            // skip rather than fabricate.
            return;
        }

        $payload = $event->approvalPayload();
        $payload = is_array($payload) ? $payload : [];

        // The declared payload carries `old`/`new`/`metadata` (the contract
        // shape); an optional `context` key may add keys such as
        // `tenant_id`. Declared metadata joins UNDER any context-supplied
        // metadata so an explicit context value wins, mirroring
        // RecordCustomAudit merge order.
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        $metadata = $context['metadata'] ?? $payload['metadata'] ?? [];
        $context['metadata'] = is_array($metadata) ? $metadata : [];

        try {
            $this->coordinator->record(
                state: $event->approvalState(),
                subject: $event->approvalSubject(),
                reference: $event->approvalReference(),
                callbackId: $event->approvalCallbackId(),
                old: is_array($payload['old'] ?? null) ? $payload['old'] : [],
                new: is_array($payload['new'] ?? null) ? $payload['new'] : [],
                context: $context,
            );
        } catch (Throwable) {
            // An unknown state, blank reference, unpersisted subject or an
            // out-of-order/replayed transition (LogicException) is a host
            // programming error or a benign replay; it must not break the
            // host's dispatch loop. Storage failures never reach here —
            // PersistAuditEvent owns them per the queue decision.
        }
    }
}
