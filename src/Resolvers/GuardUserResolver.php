<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Resolvers;

use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Data\AuditUser;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditValueSanitizer;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Default actor resolver.
 *
 * Walks `audit-trail.user.guards` (array — wins over the earlier
 * singular `user.guard` drift) in configured order and returns the first
 * authenticated identity, so multi-guard apps keep deterministic ordering
 * and the same numeric id under two guards stays distinguishable via
 * `type` + `guard`.
 *
 * Side-effect policy (known risk "guard checks introduce unexpected side
 * effects"): a guard is consulted only through its hydrated-state accessors —
 * `hasUser()`, then `user()` solely when a user is already held (which then
 * short-circuits to the cached instance) — never `authenticate()`/`validate()`,
 * cannot be triggered from audit plumbing. A misconfigured guard name is
 * skipped silently instead of breaking the audited business operation
 * (the queue decision's fail-open for capture *inputs*).
 *
 * `audit-trail.user.model` additionally restricts accepted
 * actor classes; `user.resolver` replaces this whole class
 * via the container binding — that precedence is owned by the provider.
 *
 * @internal Concrete implementation, replaceable per the public-API decision. The public
 * contract is {@see UserResolver}; consumers override through
 * config, never by type-hinting this class.
 */
final class GuardUserResolver implements UserResolver
{
    /**
     * Display fields beyond id/type that the DTO has a column for
     * ("track user display fields"; `user_name`,
     * `user_email`). Anything else in `user.display_fields` is ignored at
     * capture time — the frozen schema carries no other actor column.
     */
    private const DTO_DISPLAY_FIELDS = ['name', 'email'];

    private ?AuditConfig $config;

    public function __construct(
        ?AuditConfig $config = null,
        private readonly ?AuthFactory $auth = null,
    ) {
        $this->config = $config;
    }

    public function resolve(): ?AuditUser
    {
        $config = $this->config ??= AuditConfig::fromRuntime();

        // Tracking disabled → no identity is resolved or stored.
        if (! $config->userEnabled) {
            return null;
        }

        foreach ($config->userGuards as $guardName) {
            $user = $this->userFromGuard($guardName);

            if ($user === null) {
                continue;
            }

            $auditUser = $this->toAuditUser($user, $guardName, $config);

            if ($auditUser !== null) {
                return $auditUser;
            }
        }

        return null;
    }

    /**
     * Read the guard's currently held user without triggering authentication
     * side effects (see class docblock). Null when the guard is unknown,
     * broken, or holds no user.
     */
    private function userFromGuard(string $guardName): ?Authenticatable
    {
        try {
            $guard = ($this->auth ?? app(AuthFactory::class))->guard($guardName);
        } catch (Throwable) {
            // Unconfigured guard name (lets ops trim the list without a
            // code deploy): skip it, never disturb the audited operation.
            return null;
        }

        if (! $guard instanceof Guard) {
            return null;
        }

        // Side-effect-free read: `hasUser()` (framework GuardHelpers trait)
        // only inspects the already-hydrated property, and `user()` is called
        // solely when it holds a user — where it short-circuits to the cached
        // instance before any session, cookie or provider I/O and before any
        // auth event can fire. Guards without hydrated state are *not* asked
        // to `user()`, so audit plumbing can never trigger a re-authentication.
        if (! method_exists($guard, 'hasUser') || ! $guard->hasUser()) {
            return null;
        }

        $user = $guard->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * Snapshot the identity: key + morph type always, display fields
     * only when configured, `user.model` as an accepted
     * class filter.
     */
    private function toAuditUser(Authenticatable $user, string $guardName, AuditConfig $config): ?AuditUser
    {
        if (! $user instanceof Model) {
            // Non-Eloquent authenticatables have no stable key/morph type;
            // storing a partial identity would be fabrication-adjacent.
            return null;
        }

        $key = $user->getKey();

        if ($key === null) {
            return null;
        }

        $model = $config->userModel;

        if ($model !== null && ! $user instanceof $model) {
            return null;
        }

        $name = null;
        $email = null;
        $policy = null;

        foreach ($config->userDisplayFields as $field) {
            if (! in_array($field, self::DTO_DISPLAY_FIELDS, true)) {
                continue;
            }

            $value = $this->displayValue($user, $field);

            if ($value === null) {
                continue;
            }

            // Captured display values obey the masking config —
            // a masked `email` never lands raw in `user_email`.
            $policy ??= SensitiveFieldPolicy::for();

            if ($this->isMasked($policy, $field)) {
                $value = (string) (new AuditValueSanitizer($policy))->mask($value, $policy->maskStrategy($field));
            }

            if ($field === 'name') {
                $name = $value;
            } else {
                $email = $value;
            }
        }

        return new AuditUser(
            id: is_int($key) || is_string($key) ? $key : (string) $key,
            type: $user->getMorphClass(),
            name: $name,
            email: $email,
            guard: $guardName,
        );
    }

    /**
     * Whether the display name falls inside the configured masked set
     * (patterns; same whole-name glob semantics as the policy).
     */
    private function isMasked(SensitiveFieldPolicy $policy, string $field): bool
    {
        foreach ($policy->masked as $pattern) {
            if ($policy->matches($field, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Attribute value as a displayable string, trimmed; empty/missing → null
     * so absent fields stay absent instead of becoming empty columns.
     */
    private function displayValue(Model $user, string $field): ?string
    {
        $value = $user->getAttribute($field);

        if (! is_scalar($value) && ! (is_object($value) && method_exists($value, '__toString'))) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
