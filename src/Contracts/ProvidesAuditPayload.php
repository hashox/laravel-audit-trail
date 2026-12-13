<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

/**
 * Optional payload contract for application events registered in
 * `audit-trail.custom_events` (additive minor,
 * The public-API decision).
 *
 * A registered event that implements this interface declares exactly what
 * the package may record; a registered event that does not implement it is
 * still audited, but as a name-only record (subject/context from the live
 * request, empty value sets). The package never reflects into a host
 * event's properties — an opt-in contract is the only way event data reaches
 * the audit trail, so an accidental registration cannot leak payload values
 * (known RISK: custom payloads leak secrets; the sanitizer still
 * runs over whatever IS declared).
 *
 * Host event classes implement this; the package listens for them and hands
 * the payload to {@see AuditManager::logCustom()} through the shared
 * capture pipeline (context resolution, sanitization, the queue decision's failure
 * semantics — there is no second logging path).
 */
interface ProvidesAuditPayload
{
    /**
     * Audit event name this occurrence is recorded under. The caller-side
     * validation rules are documented in docs/custom-events.md (non-empty,
     * ≤255 chars, no whitespace/control characters); an invalid name fails
     * fast with {@see \InvalidArgumentException} before any persistence
     * attempt.
     */
    public function auditEventName(): string;

    /**
     * Optional payload map. Recognized keys:
     * - `subject` Model|string|null → `auditable_type`/`auditable_id`
     * - `old`      array<string, mixed> → `old_values`
     * - `new`      array<string, mixed> → `new_values`
     * - `metadata` array<string, mixed> → `metadata` (sanitized pre-write)
     * - `context` array<string, mixed> → context keys merged
     * UNDER the resolved request/actor context (detected values win)
     *
     * Unknown keys are ignored; non-array `old`/`new`/`metadata` values and
     * a `subject` that is neither Model, string nor null are rejected with
     * {@see \InvalidArgumentException} before persistence.
     *
     * @return array<string, mixed>
     */
    public function auditPayload(): array;
}
