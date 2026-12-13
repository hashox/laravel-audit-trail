<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Policies;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditGate;

/**
 * Laravel Policy for the Audit model.
 *
 * Hosts integrate authorization either through the string abilities resolved
 * by {@see AuditGate} (`Gate::allows('audit-trail.view')`) or through this
 * policy (`Gate::allows('view', $audit)`, `$user->can(...)`, route `can:`
 * middleware) — both paths funnel into the same permission names, so a
 * permission package, plain gates and policies all see one consistent answer.
 * The provider registers it via `Gate::policy(Audit::class, self::class)`.
 *
 * Every method denies by default and only grants through the configured
 * ability: requires a permission check on view list, view detail,
 * export, restore, delete and manage settings — an unchecked surface is a
 * bug, not a shortcut. Guests (null user) can never pass a destructive
 * check while `read_only_for_guest`.
 *
 * @internal Concrete policy (src/Policies/* — Internal); the
 * Public surface is the permission-name config keys.
 */
final class AuditLogPolicy
{
    /**
     * The list dashboard (audit-trail.index) and any "can I see anything at
     * all" check maps onto `permissions.view`.
     */
    public function viewAny(?object $user): bool
    {
        return $this->check('view', $user);
    }

    /**
     * Single-record detail view; the dashboard detail route also uses this
     * after viewAny (`permissions.view` unless the host configures a
     * distinct view_detail ability — both are honored).
     */
    public function view(?object $user, Audit $audit): bool
    {
        return $this->check('view', $user)
            && $this->check('view_detail', $user);
    }

    /**
     * Read-only diffs inherit the detail permission (they expose the same
     * values through a narrower projection).
     */
    public function viewDiff(?object $user, Audit $audit): bool
    {
        return $this->view($user, $audit);
    }

    /**
     * Export is gated by `permissions.export`, on top of the
     * list permission — an export-capable user must be able to see the list.
     */
    public function export(?object $user): bool
    {
        return $this->check('view', $user) && $this->check('export', $user);
    }

    /**
     * Restore (v1.1 seam) requires `permissions.restore`; never
     * reachable by guests while read-only mode.
     */
    public function restore(?object $user, Audit $audit): bool
    {
        return $this->check('restore', $user);
    }

    /**
     * Delete/anonymize seams require `permissions.delete`; never
     * reachable by guests while read-only mode.
     */
    public function delete(?object $user, Audit $audit): bool
    {
        return $this->check('delete', $user);
    }

    /**
     * Canonical write abilities stay denied outright: audit rows are
     * write-once — there is no legitimate update/create
     * through a policy, whatever permissions the user holds.
     */
    public function create(?object $user): bool
    {
        return false;
    }

    public function update(?object $user, Audit $audit): bool
    {
        return false;
    }

    /**
     * Manage settings (v1.1 seam) maps `permissions.settings`.
     */
    public function manageSettings(?object $user): bool
    {
        return $this->check('settings', $user);
    }

    /**
     * One decision path: the shared AuditGate seam, so the policy and the
     * string-ability consumers can never diverge.
     */
    private function check(string $action, ?object $user): bool
    {
        return app(AuditGate::class)->permits($action, $user);
    }
}
