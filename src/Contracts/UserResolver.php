<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Data\AuditUser;

/**
 * Resolves the user who is currently acting, for use in audit entries.
 *
 * The default implementation reads the configured guards (see
 * {@see \Hashox\AuditTrail\Resolvers\GuardUserResolver}). To take over completely,
 * point `audit-trail.user.resolver` at your own class; once set, it replaces the
 * built-in guard lookup, which is handy for impersonation, multi-tenancy, API
 * tokens or custom session handling.
 *
 * This interface is part of the public API: new methods may be added in minor
 * releases, but existing ones will not change in a way that breaks your
 * implementation.
 *
 * Implementations must return the AuditUser value object or null, never a model
 * instance, so queue payloads stay predictable. They must also avoid inventing a
 * user record for a guest or system action; those labels are added later by the
 * context resolver.
 */
interface UserResolver
{
    /**
     * The current actor, or null for a guest or system action.
     *
     * Fields beyond id and type are only filled when user tracking is enabled
     * (audit-trail.user.enabled / user.display_fields). When tracking is off, the
     * resolver returns null and no identity is stored.
     */
    public function resolve(): ?AuditUser;
}
