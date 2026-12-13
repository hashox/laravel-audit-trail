<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Listeners;

use Hashox\AuditTrail\Actions\RecordCustomAudit;
use Hashox\AuditTrail\Contracts\ProvidesAuditPayload;
use Throwable;

/**
 * The package-side listener registered for every application event class in
 * `audit-trail.custom_events` ("developers can register custom
 * audit events").
 *
 * Registered by the service provider as the string listener
 * `CustomAuditListener@handle` — the same container-resolved pattern the
 * observer uses — so the class stays swappable per the public-API decision.
 *
 * Behavior contract (docs/custom-events.md):
 * - the schema makes `auditable_type` **and** `auditable_id` required,
 * so every custom record must point at a persisted model subject. Only an
 * event implementing {@see ProvidesAuditPayload} can declare that subject
 * (and its old/new/metadata); the package deliberately never reflects into
 * host event properties, so a registered event without the contract is
 * **skipped** rather than fabricated with a made-up subject (known RISK:
 * secret leaks / invented requirements);
 * - the recorded name is the value configured for the event class in
 * `audit-trail.custom_events`; when a class is registered without a name
 * the event's own {@see ProvidesAuditPayload::auditEventName()} is used;
 * - delivery is at-least-once per dispatch: each `event(X)` call produces
 * one record, re-dispatching the same instance included (no dedupe until
 * the `entry_uuid` queueing, the queue decision);
 * - a capture failure never turns into an uncaught listener exception:
 * The queue decision owns storage failures inside the manager, and a validation
 * programming error (missing subject / invalid declared name) is swallowed
 * here so a listener can never break the host's own event dispatch loop —
 * the manual {@see \Hashox\AuditTrail\Contracts\AuditManager::logCustom()}
 * path is where the same error surfaces loudly to the caller.
 *
 * @internal Implementation detail (src/Listeners/*); the public
 * surface is the `audit-trail.custom_events` config map and the
 * {@see ProvidesAuditPayload} contract.
 */
final class CustomAuditListener
{
    public function __construct(
        private readonly RecordCustomAudit $recorder,
    ) {}

    /**
     * Laravel hands the dispatched event instance to the single-parameter
     * listener. Only payload-declaring events can produce a schema-valid
     * (subject-carrying) record; everything else is ignored.
     */
    public function handle(object $event): void
    {
        if (! $event instanceof ProvidesAuditPayload) {
            // No declared subject → cannot satisfy the required subject
            // columns without inventing data; skip rather than fabricate.
            return;
        }

        $name = $this->configuredName($event::class) ?? $event->auditEventName();

        try {
            $this->recorder->handle($name, [], null, $event);
        } catch (Throwable) {
            // A missing subject or invalid declared name is a host
            // programming error; it must not break the host's dispatch loop.
            // Storage failures never reach here — PersistAuditEvent owns them
            // per the queue decision.
        }
    }

    /**
     * The audit name the host mapped to this event class in
     * `audit-trail.custom_events`, when present and non-empty.
     */
    private function configuredName(string $eventClass): ?string
    {
        /** @var array<string, mixed> $map */
        $map = config('audit-trail.custom_events', []);
        $name = $map[$eventClass] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }
}
