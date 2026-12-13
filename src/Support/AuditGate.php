<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Gate;

/**
 * The single place every dashboard action asks "is this allowed?".
 *
 * It turns a canonical action name (view, view_detail, export, restore, delete,
 * settings, annotate) into the matching permission name from config and asks the
 * application's Gate. That is how spatie/laravel-permission, custom roles and
 * plain Gate::define() all plug in: the package never requires a permission
 * package and never defines these abilities itself, so the host keeps full
 * control of the decision.
 *
 * The rules are:
 * - When permissions are disabled, any logged-in user is allowed. Whether someone
 * is logged in is still handled by the route and auth middleware.
 * - When an ability is not defined anywhere, it is allowed. A fresh install with
 * no permission package should never lock itself out.
 * - When an ability is defined, its answer is final, no matter what defined it
 * (Gate::define, a policy through a before callback, or a permission package).
 * - Guests never reach a permission check. While read-only mode is on, destructive
 * actions are refused outright, regardless of any ability the host may have
 * registered.
 *
 * This class is an internal detail and can change in any release. The stable
 * surface is the permission config keys and the behaviour they control.
 */
final class AuditGate
{
    /** Action names, matching the `permissions.*` config keys. */
    public const ACTIONS = ['view', 'view_detail', 'export', 'restore', 'delete', 'settings', 'annotate'];

    /** Actions a guest is never allowed to run while read-only mode is on. */
    public const DESTRUCTIVE_ACTIONS = ['export', 'restore', 'delete', 'settings', 'annotate'];

    private AuditConfig $config;

    public function __construct(?AuditConfig $config = null)
    {
        $this->config = $config ?? AuditConfig::fromRuntime();
    }

    /**
     * The permission name configured for an action. The name comes straight from
     * config, and any Gate that can answer it will work.
     */
    public function abilityFor(string $action): string
    {
        return (string) ($this->config->permissions[$action] ?? $action);
    }

    /**
     * Whether the given user may run the action. Every dashboard action checks
     * here. A null user counts as a guest and can only pass non-destructive
     * checks.
     */
    public function permits(string $action, mixed $user = null): bool
    {
        if (! in_array($action, self::ACTIONS, true)) {
            // Unknown action: deny for guests, and for logged-in users fall back
            // to a Gate check using the action name itself as the ability.
            if ($user === null) {
                return false;
            }
        } elseif ($user === null && $this->config->readOnlyForGuest && in_array($action, self::DESTRUCTIVE_ACTIONS, true)) {
            return false;
        }

        if (! $this->config->permissionsEnabled) {
            return true;
        }

        $ability = $this->abilityFor($action);

        if (! $this->defines($ability)) {
            return true;
        }

        return Gate::allows($ability);
    }

    /**
     * Whether the Gate actually knows this ability, either through an explicit
     * Gate::define() or a before callback bound to it (permission packages use
     * both paths). Model policies are deliberately not checked here: they answer
     * Gate::allows($ability, $model), which the audit policy handles directly.
     * Anything else, including unusual gate implementations, counts as unknown
     * and is treated as "not gated", leaving access to the auth check alone.
     */
    public function defines(string $ability): bool
    {
        $gate = app(GateContract::class);

        if (! $gate instanceof \Illuminate\Auth\Access\Gate) {
            return false;
        }

        return (bool) (fn (string $name): bool => isset($this->abilities[$name])
            || isset($this->beforeCallbacks[$name])
        )->call($gate, $ability);
    }
}
