<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;

/**
 * Public write entry point for the package (the public-API decision).
 *
 * Single seam used by the Auditable trait, observers, queue jobs, custom
 * logging and console commands. Frozen signature set — additive
 * changes only in minors, breaking changes only in majors (the public-API decision).
 *
 * Implementations are internal (Hashox\AuditTrail\Managers\AuditManagerImpl);
 * always depend on this interface, never on the concrete class.
 */
interface AuditManager
{
    /**
     * Write one audit entry from event data. Returns null when the write is
     * skipped (package disabled, model/event excluded, or empty change set).
     *
     * @param  array<string, mixed>  $old  pre-change attribute values
     * @param  array<string, mixed>  $new  post-change attribute values
     * @param  array<string, mixed>  $context  keys: ip, user_agent, url, method, source, guard, request_id, tenant_id, metadata
     */
    public function log(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit;

    /**
     * Manual/custom action logging — the custom seam.
     * Reuses the full log() pipeline (context resolution, sanitization,
     * failure semantics); `old`, `new` and `metadata` travel as context
     * keys alongside the set. Because makes `auditable_type`
     * and `auditable_id` required, `$subject` must be a **persisted Eloquent
     * model** — a null, class-name-string or unsaved model is rejected.
     * Invalid names, payload shapes or subjects throw InvalidArgumentException
     * before any persistence attempt.
     *
     * @param  array<string, mixed>  $context
     */
    public function logCustom(string $event, array $context = [], Model|string|null $subject = null): ?Audit;

    /**
     * Write one custom entry through the SAME pipeline as log
     * (additive minor per the public-API decision): identical context,
     * sanitization, clock-stamp, queue skip and failure behavior — only the
     * model-registration gate does not apply, so any model may be
     * the subject of a manual action. The subject must still be a persisted
     * model (required columns). Consumers normally call logCustom,
     * which validates and lands here.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $context
     */
    public function recordCustom(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit;

    /**
     * Run $callback with auditing suspended for the current process;
     * returns the callback result.
     */
    public function disabled(callable $callback): mixed;

    public function storage(): AuditStorage;

    public function userResolver(): UserResolver;
}
