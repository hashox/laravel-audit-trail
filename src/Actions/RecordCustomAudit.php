<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\ProvidesAuditPayload;
use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The manual/custom audit action seam.
 *
 * This is WHAT `AuditManager::logCustom()` and the registered-event listener
 * both funnel through: name/payload validation, then the shared
 * {@see \Hashox\AuditTrail\Contracts\AuditManager::recordCustom()} write seam
 * (the same pipeline body as `log()` — only the model-registration gate is
 * bypassed, being a lifecycle concept). There is deliberately no
 * second logging pipeline — actor/request-context resolution,
 * sensitive-field sanitization, the column mapping
 * and the queue decision's failure/queue semantics all stay owned by the manager,
 * so a custom record behaves exactly like a lifecycle record apart from its
 * event name.
 *
 * Validation split (bounded decision, docs/custom-events.md):
 * - an invalid event name or payload SHAPE is a caller programming error →
 * {@see InvalidArgumentException}, thrown before anything is built or
 * persisted (no row, no failure report, nothing queued);
 * - a write-time storage failure is NOT handled here — it keeps following
 * the queue decision`report`/`strict` semantics inside `log`.
 *
 * Delivery (registered events): one dispatch, one record. Laravel dispatches
 * an event instance once per registered listener, so re-dispatching the
 * SAME instance (or a fresh one) produces a second entry — at-least-once
 * semantics, dedupe only arrives with the `entry_uuid` queueing work
 * (the queue decision).
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is {@see AuditManager::logCustom()}, the
 * {@see ProvidesAuditPayload} contract and the
 * `audit-trail.custom_events` config key.
 */
final class RecordCustomAudit
{
    /**
     * `event` is a 255-char string column; the pattern rejects empty
     * names, whitespace and control characters so one documented rule covers
     * both the column floor and dashboard-filter sanity. Namespacing
     * (`module.action`) against cross-host collisions is a documented
     * convention, not an enforced prefix (spec is silent).
     */
    private const NAME_PATTERN = '/^[^\s\p{C}][^\s\p{C}]{0,254}$/u';

    /**
     * @param array<string, mixed> $context keys; `old`, `new`
     * and `metadata` are additionally
     * recognized custom payloads
     * @return Audit|null  whatever the shared `log()` seam returns (null =
     * skipped: disabled package or queue mode)
     *
     * @throws InvalidArgumentException for an invalid name or payload shape
     * (before any persistence attempt)
     */
    public function handle(
        string $event,
        array $context = [],
        Model|string|null $subject = null,
        ?ProvidesAuditPayload $source = null,
    ): ?Audit {
        $name = trim($event);

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(
                'Custom audit event name must be a non-empty, whitespace- and control-character-free string of at most 255 characters (docs/custom-events.md ).'
            );
        }

        $payload = $source instanceof ProvidesAuditPayload ? $source->auditPayload() : [];

        if (! is_array($payload)) {
            throw new InvalidArgumentException(
                'Custom audit payload must be an array (ProvidesAuditPayload::auditPayload()).'
            );
        }

        $subject = $payload['subject'] ?? $subject;

        // makes `auditable_type` **and** `auditable_id` required, so a
        // custom record must point at a persisted model — the package never
        // fabricates a subject. A null/class-name-only/un-saved subject is a
        // caller programming error rejected here before any build/persist
        // attempt (docs/custom-events.md).
        if (! $subject instanceof Model || $subject->getKey() === null) {
            throw new InvalidArgumentException(
                'A custom audit record must reference a persisted Eloquent model as its subject ( requires auditable_type and auditable_id; docs/custom-events.md).'
            );
        }

        foreach (['old', 'new', 'metadata'] as $key) {
            $value = $payload[$key] ?? $context[$key] ?? null;

            if ($value !== null && ! is_array($value)) {
                throw new InvalidArgumentException(
                    "Custom audit payload key [{$key}] must be an array when present."
                );
            }
        }

        // Payload context joins UNDER the caller context, which itself joins
        // UNDER what ResolveAuditContext detects inside log() — detected
        // request/actor data always wins over hand-passed values.
        $merged = [
            ...$payload['context'] ?? [],
            ...$context,
            'old' => $payload['old'] ?? $context['old'] ?? [],
            'new' => $payload['new'] ?? $context['new'] ?? [],
            'metadata' => $payload['metadata'] ?? $context['metadata'] ?? [],
        ];

        return $this->manager()->recordCustom($name, $subject, $merged['old'], $merged['new'], $merged);
    }

    private function manager(): AuditManager
    {
        // Resolved at call time, never injected: AuditManagerImpl is the only
        // caller of this action, so constructor injection would be a real
        // container circular dependency.
        return app(AuditManager::class);
    }
}
