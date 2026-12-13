<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Models\Audit;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The authentication-audit recorder (optional login/logout/failed
 * events, "login/authentication audit", v2.0).
 *
 * ONE class owns the whole vocabulary and its two safety rules — the
 * secret-exclusion floor and the failed-login enumeration-safe subject
 * rule — so no listener, host event or caller can re-invent or widen them
 * (the ApprovalAuditCoordinator / TenantContext single-authority precedent).
 *
 * Recording reuses the custom-write seam
 * ({@see AuditManager::recordCustom()}): there is deliberately NO second write
 * path, so actor/request-context resolution, sensitive-field
 * sanitization, the tenant capture precedence from the API-and-tenant
 * decision, the queued-write mode and the queue decision's report/strict
 * failure semantics all stay owned by the manager. An authentication event
 * is stored as ONE audit entry, event name `{auth.event_prefix}.{type}` (default
 * `auth.login`, `auth.login-failed`, `auth.logout`, `auth.password-reset`,
 * `auth.password-changed`, `auth.email-changed`, `auth.two-factor-changed`),
 * with the acting/targeted user as the subject.
 *
 * SECRET SAFETY: an auth entry carries NO old/new value snapshots at all
 * — the event NAME is the whole record of what happened. Credentials, tokens and
 * reset codes therefore have nowhere to land even if a caller hands them in, and
 * the manager's sanitizer is a second floor over any host metadata. The
 * {@see \Hashox\AuditTrail\Listeners\AuthAuditListener} never reads
 * `Failed::$credentials` in the first place.
 *
 * ENUMERATION SAFETY (a bounded decision): makes
 * `auditable_type` AND `auditable_id` NOT NULL and the package never fabricates
 * a subject (the RecordCustomAudit rule). A failed login for a NONEXISTENT
 * account has no persisted user to anchor to, so it is SKIPPED (no row) rather
 * than inventing a subject; a failed login whose identifier resolved to a real
 * account records against that account. Neither path ever stores the attempted
 * identifier, so the trail cannot be read as an account-enumeration oracle.
 *
 * ACTOR TIMING (a bounded decision): Laravel fires `Login` before the
 * session guard holds the user, so the shared resolver captures no actor at that
 * instant (exactly what normal capture would see); the authentic/targeted user is
 * always preserved through the SUBJECT columns. `Logout` fires while the guard
 * still holds the user, so its actor columns resolve normally.
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is the `audit-trail.auth.*` config keys and the native
 * Laravel auth events the package listener attaches to.
 */
final class AuthAuditRecorder
{
    /** The seven authentication-event types. */
    public const TYPE_LOGIN = 'login';

    public const TYPE_LOGIN_FAILED = 'login-failed';

    public const TYPE_LOGOUT = 'logout';

    public const TYPE_PASSWORD_RESET = 'password-reset';

    public const TYPE_PASSWORD_CHANGED = 'password-changed';

    public const TYPE_EMAIL_CHANGED = 'email-changed';

    public const TYPE_TWO_FACTOR_CHANGED = 'two-factor-changed';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_LOGIN,
        self::TYPE_LOGIN_FAILED,
        self::TYPE_LOGOUT,
        self::TYPE_PASSWORD_RESET,
        self::TYPE_PASSWORD_CHANGED,
        self::TYPE_EMAIL_CHANGED,
        self::TYPE_TWO_FACTOR_CHANGED,
    ];

    /**
     * Record one authentication event for a persisted user.
     *
     * @param  string  $type  one of {@see self::TYPES}
     * @param  Model|null  $user  the acting/targeted user; null (or an unpersisted
     * model) is SKIPPED, never fabricated into a subject
     * (the failed-login-for-nonexistent-account case)
     * @param array<string, mixed> $context keys; only `guard` and
     * `metadata` are supplied by the package
     * listener, everything else (ip, source,
     * actor, tenant) is resolved by the shared
     * seam exactly as for any other capture
     * @return Audit|null  the written entry, or null when the write was skipped
     * (module/feature off, the type is opted out via
     * `auth.events`, no persisted subject, or queued mode — the
     * recordCustom contract)
     *
     * @throws InvalidArgumentException for an unknown type (a programming error, before any read/write)
     */
    public function record(string $type, ?Model $user, array $context = []): ?Audit
    {
        $type = $this->validateType($type);

        // fail-closed gates: a disabled package or a disabled module
        // records nothing at all (the alerts/approval listener re-check
        // precedent — a runtime flip silences the seam immediately).
        if (! (bool) config('audit-trail.enabled', true)
            || ! (bool) config('audit-trail.auth.enabled', false)) {
            return null;
        }

        // Per-type opt-out (`auth.events`): a host may drop e.g. `login-failed`.
        if (! $this->typeEnabled($type)) {
            return null;
        }

        // requires auditable_type AND auditable_id and the package never
        // fabricates a subject. A failed login for a nonexistent account (and a
        // non-Eloquent authenticatable) has no persisted user, so it is skipped
        // rather than inventing an anchor (bounded decision, class docblock).
        if ($user === null || $user->getKey() === null) {
            return null;
        }

        $hostMetadata = $context['metadata'] ?? [];
        $hostMetadata = is_array($hostMetadata) ? $hostMetadata : [];

        // The package key always wins, so a caller can never forge `auth_type`
        // past the vocabulary. Host metadata still travels through the manager's
        // sanitizer pass before persistence.
        $metadata = [...$hostMetadata, 'auth_type' => $type];

        // old/new are EMPTY by design: an auth entry stores no value
        // snapshots, so no credential/PII can ride along in a diff.
        return app(AuditManager::class)->recordCustom(
            $this->eventName($type),
            $user,
            [],
            [],
            [...$context, 'metadata' => $metadata],
        );
    }

    /**
     * The audit event name for a type: `{auth.event_prefix}.{type}` (default
     * prefix `auth`, the docs/custom-events.md namespacing convention). The
     * prefix is validated to the custom-event name floor so a malformed config
     * value can never produce an unrecordable name (the approval-coordinator
     * eventName precedent).
     */
    private function eventName(string $type): string
    {
        $prefix = config('audit-trail.auth.event_prefix', 'auth');
        $prefix = is_string($prefix) ? trim($prefix) : '';

        if ($prefix === '' || preg_match('/^[^\s\p{C}][^\s\p{C}]{0,200}$/u', $prefix) !== 1) {
            $prefix = 'auth';
        }

        return $prefix . '.' . $type;
    }

    /**
     * Whether `auth.events` admits this type while the module is on. A missing
     * key falls back to the full vocabulary; an explicit empty list records
     * nothing (fail-toward-off, never "all types" from a blank config).
     */
    private function typeEnabled(string $type): bool
    {
        $events = config('audit-trail.auth.events');
        $events = is_array($events) ? $events : self::TYPES;

        return in_array($type, $events, true);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateType(string $type): string
    {
        $type = trim($type);

        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(
                'Unknown authentication audit type [' . $type . ']; expected one of: ' . implode(', ', self::TYPES) . '.'
            );
        }

        return $type;
    }
}
