<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Listeners;

use Hashox\AuditTrail\Actions\AuthAuditRecorder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * The package-side listener registered for the four native Laravel
 * authentication events (optional login/logout/failed events,
 * "login/authentication audit", v2.0).
 *
 * Registered by the provider as the string listener `AuthAuditListener@handle`
 * — the same container-resolved pattern {@see ApprovalAuditListener},
 * {@see CustomAuditListener} and the observer use — so the class stays
 * swappable per the public-API decision. It is attached only while BOTH `audit-trail.enabled`
 * and `audit-trail.auth.enabled`; with the shipped defaults no
 * listener exists at all, so a default install pays nothing.
 *
 * Behavior contract:
 * - the listener is a THIN translator: it maps the dispatched event class to
 * the one recorder type ({@see self::EVENT_MAP}) and hands off to the
 * single vocabulary/safety authority {@see AuthAuditRecorder}. It owns no
 * vocabulary, subject, tenant or queue logic of its own (all live
 * in the recorder + the shared write seam), exactly as
 * {@see ApprovalAuditListener} defers to its coordinator;
 * - SECRET SAFETY: the listener reads ONLY `$event->user` and
 * `$event->guard`. It NEVER touches `Failed::$credentials` (a
 * `#[SensitiveParameter]`) or any password/token/reset code — those fields are
 * not merely excluded downstream, they are never read here at all, which is
 * the first of the two secret floors (the recorder stores no old/new snapshot
 * as the second);
 * - ENUMERATION SAFETY: a `Failed` event for a nonexistent account carries
 * a null `$user`, and a non-Eloquent authenticatable is not a `Model`; either
 * is passed through as `null` so the recorder SKIPS the row rather than
 * inventing a subject or storing the attempted identifier. The listener never
 * inspects the credentials to reconstruct who was targeted;
 * - a capture failure never turns into an uncaught listener exception: the
 * recorder's storage failures are owned by the queue decision's report/strict
 * discipline inside the manager, and a programming error (unknown type) or a
 * thrown write is swallowed here so an authentication event can never break
 * the host's own login/logout dispatch loop.
 *
 * @internal Implementation detail (src/Listeners/*); the public
 * surface is the `audit-trail.auth.*` config keys and the four native
 * Laravel auth events the provider attaches this listener to.
 */
final class AuthAuditListener
{
    /**
     * The native Laravel auth event → recorder type map. Only these four
     * framework events are wired; the remaining three types
     * (password-changed, email-changed, two-factor-changed) have no native
     * Laravel event and are covered as documented extension events through the
     * `custom_events` / {@see \Hashox\AuditTrail\Contracts\AuditManager::logCustom}
     * seam, which the recorder accepts directly (config docblock).
     *
     * @var array<class-string, string>
     */
    public const EVENT_MAP = [
        Login::class => AuthAuditRecorder::TYPE_LOGIN,
        Logout::class => AuthAuditRecorder::TYPE_LOGOUT,
        Failed::class => AuthAuditRecorder::TYPE_LOGIN_FAILED,
        PasswordReset::class => AuthAuditRecorder::TYPE_PASSWORD_RESET,
    ];

    public function __construct(
        private readonly AuthAuditRecorder $recorder,
    ) {}

    /**
     * Laravel hands the dispatched event instance to the single-parameter
     * listener. Only the four mapped native events produce a record; anything
     * else is ignored.
     */
    public function handle(object $event): void
    {
        // Re-checked at call time, not only at registration: a runtime flip to
        // false silences the seam immediately (the approval/alerts/custom
        // listener precedent), and a stale registration can never record while
        // off. The recorder re-checks the same gates as the single authority.
        if (! (bool) config('audit-trail.enabled', true)
            || ! (bool) config('audit-trail.auth.enabled', false)) {
            return;
        }

        $type = self::EVENT_MAP[$event::class] ?? null;

        if ($type === null) {
            // Not one of the four mapped native events → nothing to translate.
            return;
        }

        // SECRET SAFETY: read ONLY the user and the guard name. The
        // `Failed::$credentials` array (a #[SensitiveParameter]) is never
        // accessed, so a password/token/reset code cannot even reach the
        // recorder. A null (nonexistent-account Failed) or non-Eloquent
        // authenticatable becomes null, which the recorder SKIPS rather than
        // fabricating a subject.
        $user = $event->user ?? null;
        $user = $user instanceof Model ? $user : null;

        // The guard name is a plain string on Login/Logout/Failed; PasswordReset
        // has no guard property, so `?? null` yields null there and the shared
        // resolver falls back to the actor's guard exactly as for any capture
        //
        $guard = $event->guard ?? null;
        $guard = is_string($guard) && $guard !== '' ? $guard : null;

        try {
            $this->recorder->record(
                $type,
                $user,
                $guard !== null ? ['guard' => $guard] : [],
            );
        } catch (Throwable) {
            // An unknown type (InvalidArgumentException) or a thrown write is a
            // programming error or a benign host-condition; it must not break
            // the host's authentication dispatch loop. Storage failures never
            // reach here — PersistAuditEvent owns them per the queue decision.
        }
    }
}
