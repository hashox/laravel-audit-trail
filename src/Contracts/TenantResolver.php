<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

/**
 * Public tenant-resolution seam (the API-and-tenant decision multi-tenant support,
 * `tenant_id`).
 *
 * Frozen signature — additive changes only in minors (the public-API decision). Consumers
 * activate it by pointing `audit-trail.tenant.resolver` at their own class;
 * the service provider container-binds that class when it implements this
 * contract (the `user.resolver` precedent). While `tenant.enabled` is
 * false the binding is never consulted.
 *
 * Implementations MUST be read-only (the API-and-tenant decision, the UserResolver::resolve
 * rules): resolving a tenant must never trigger authentication,
 * database writes or other side effects — the resolver runs inside audit
 * capture (write path) and inside every scoped read (request path).
 *
 * A resolver that throws is handled by the queue decision's failure semantics, never a
 * tenant-specific mechanism: on capture the write proceeds with a null tenant
 * and the failure is reported (strict mode surfaces it as
 * {@see \Hashox\AuditTrail\Exceptions\AuditWriteException}); on reads the
 * caller ends up null-scoped and package reads fail closed (the API-and-tenant decision).
 */
interface TenantResolver
{
    /**
     * The tenant identifier for the current execution context, or null when
     * there is none (an untenantable principal, a console/queue/system process
     * without tenant context). Null is a valid answer, never an error —
     * The API-and-tenant decision decides its exposure.
     */
    public function resolve(): int|string|null;
}
