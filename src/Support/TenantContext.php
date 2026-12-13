<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * The single tenant-isolation authority (the API-and-tenant decision,
 * `tenant_id`). One class owns every tenant decision — the capture-side
 * precedence chain, the read-side scope resolution, the null-scope denial and
 * the cross-tenant record verdict — so no read or write path can forget or
 * re-invent the rule (the named risk "a missed query path leaks
 * another tenant's history").
 *
 * Tenancy is **optional and off by default** (`tenant.enabled = false`,
 * The API-and-tenant decision): while off, `resolveForCapture` still honors an explicit
 * caller `context['tenant_id']` (the shipped passthrough — v1.1
 * behavior verbatim) but no resolver/subject chain runs, {@see self::scope()}
 * is a no-op and every record is visible. Turning it on activates capture
 * resolution and read scoping together.
 *
 * Config is read live per call (the `restore.*`/`custom_events` runtime-read
 * precedent), so a host flip or a stale route cache never leaves tenancy in a
 * half-applied state; the `tenant.*` defaults live in {@see AuditConfig::SPEC_DEFAULTS}
 * for the config-drift guard.
 *
 * Isolation is deliberately NOT an Eloquent global scope (the API-and-tenant decision): the
 * predicate composes on the {@see AuditLogQuery} seam via {@see self::scope()}
 * (and {@see AuditLogQuery::forTenant()}), so host code, console commands and
 * the tenant-agnostic privacy commands of keep their documented
 * cross-cutting behavior and the scoping stays visible in one place.
 *
 * @internal Implementation detail (src/Support/*): replaceable in
 * any release; the public surface is the `audit-trail.tenant.*`
 * config keys and the {@see TenantResolver} contract.
 */
final class TenantContext
{
    /**
     * Fallback for the `tenant.column` key (named in the API-and-tenant decision). The
     * column is configurable only for hosts that renamed its *semantics*; it
     * is validated to a bare SQL identifier before it ever reaches a builder,
     * so a malformed config value degrades to the shipped default rather than
     * injecting into a predicate.
     */
    private const DEFAULT_COLUMN = 'tenant_id';

    /** Conservative identifier shape for the configurable column name. */
    private const COLUMN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    /**
     * Master switch (the API-and-tenant decision). Off = no capture resolution, no read
     * scoping, `tenant_id` stays a plain nullable column.
     */
    public function enabled(): bool
    {
        return (bool) config('audit-trail.tenant.enabled', false);
    }

    /**
     * The tenant column name (`tenant.column`), identifier-validated.
     */
    public function column(): string
    {
        $column = config('audit-trail.tenant.column', self::DEFAULT_COLUMN);

        return is_string($column) && preg_match(self::COLUMN_PATTERN, $column) === 1
            ? $column
            : self::DEFAULT_COLUMN;
    }

    /**
     * Whether null-tenant rows are re-admitted to a tenant-scoped reader
     * (`tenant.include_null`, the API-and-tenant decision). Owner-confirmed default: hidden.
     */
    public function includeNull(): bool
    {
        return (bool) config('audit-trail.tenant.include_null', false);
    }

    // ------------------------------------------------------------------
    // Capture side (the API-and-tenant decision's precedence)
    // ------------------------------------------------------------------

    /**
     * Resolve the tenant to STORE on a captured row, using the owner-confirmed
     * The API-and-tenant decision's precedence:
     *
     * 1. **explicit caller context** `context['tenant_id']` — the shipped
     * passthrough, honored even while tenancy is off (v1.1
     * behavior); a host that passes a tenant always gets it stored.
     * 2. **`tenant.resolver`** (only while enabled, non-null) — the
     * host-central rule for observers, queue jobs and console events that
     * pass no context.
     * 3. **subject model attribute** — the audited model's own `tenant_id`
     * read via `getAttribute()` (never a magic-property side effect).
     * 4. **null** — a valid stored value (the API-and-tenant decision decides its exposure).
     *
     * A resolver that throws degrades to "no tenant" (null), mirroring the
     * actor resolver's fail-safe: a null-tenant row is hidden under
     * isolation, so a broken resolver never mis-attributes history to the
     * wrong tenant (the console/backfill risk).
     *
     * @param  array<string, mixed>  $context  the caller-supplied log()/logCustom() context
     */
    public function resolveForCapture(array $context, Model|string|null $subject): int|string|null
    {
        // 1. Explicit caller context always wins — passthrough, enabled or not.
        $caller = $context['tenant_id'] ?? null;

        if ($this->usable($caller)) {
            return $caller;
        }

        // Steps 2–4 only apply while tenancy is enabled (the API-and-tenant decision: off
        // leaves tenant_id a plain nullable column resolved by the caller only).
        if (! $this->enabled()) {
            return null;
        }

        // 2. Host resolver.
        $resolved = $this->resolveCurrent();

        if ($resolved !== null) {
            return $resolved;
        }

        // 3. Subject model attribute (read-only, never a side effect).
        if ($subject instanceof Model) {
            $attribute = $subject->getAttribute($this->column());

            if ($this->usable($attribute)) {
                return $attribute;
            }
        }

        // 4. No tenant.
        return null;
    }

    // ------------------------------------------------------------------
    // Read side (the API-and-tenant decision the one rule, denial)
    // ------------------------------------------------------------------

    /**
     * The current tenant for a READ, resolved through the host resolver only
     * (the API-and-tenant decision: request-context passthrough is a write-path affordance).
     * Null when tenancy is off, no resolver is usable, or it resolves to null —
     * a null answer while isolation is on makes the caller null-scoped and
     * package reads fail closed.
     */
    public function resolveCurrent(): int|string|null
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $value = app(TenantResolver::class)->resolve();
        } catch (Throwable) {
            // The queue decision's failure semantics: a throwing resolver never takes down
            // a read; it degrades to null-scope (fail-closed via).
            return null;
        }

        return $this->usable($value) ? $value : null;
    }

    /**
     * Whether the current caller may read at all while isolation is on
     * (the API-and-tenant decision): true when tenancy is off, or the caller resolves to a
     * concrete tenant. A null-scope caller while enabled is denied (403 on the
     * API, deny on web) rather than silently shown null-tenant rows only.
     */
    public function hasReadableScope(): bool
    {
        return ! $this->enabled() || $this->resolveCurrent() !== null;
    }

    /**
     * Fail-closed guard for the record-bound web routes (show/diff/restore),
     * which reach their action through implicit model binding rather than
     * {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest}: aborts 403 when
     * a null-scope caller hits an isolated deployment (the API-and-tenant decision).
     */
    public function assertReadableScope(): void
    {
        if (! $this->hasReadableScope()) {
            abort(403, 'This action is unauthorized.');
        }
    }

    /**
     * Whether a record carrying `$recordTenant` is visible to the current
     * scope (the API-and-tenant decision): everything when tenancy is off; otherwise a
     * matching concrete tenant, or a null-tenant row only while `include_null`
     * is on. Compared as stored strings, with the case-sensitivity caveat that
     * hosts must store tenant values consistently.
     */
    public function recordVisible(int|string|null $recordTenant): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $current = $this->resolveCurrent();

        if ($current === null) {
            // A null-scope caller sees nothing; assertReadableScope() runs
            // first on every record route, so this is the defensive floor.
            return false;
        }

        if ($recordTenant === null) {
            return $this->includeNull();
        }

        return (string) $recordTenant === (string) $current;
    }

    /**
     * Cross-tenant record guard for the record-bound routes: a record outside
     * the caller's scope is a **404, never a 403** (the API-and-tenant decision — the
     * existence of another tenant's row is not disclosed, no 403 oracle).
     */
    public function assertRecordVisible(Audit $audit): void
    {
        if (! $this->recordVisible($audit->tenant_id)) {
            abort(404);
        }
    }

    /**
     * Compose the tenant predicate onto the shared query seam, the rule the
     * API-and-tenant decision calls "the one rule": a no-op while tenancy is
     * off, otherwise ANDs {@see AuditLogQuery::forTenant()} onto the same
     * builder the search, filters, sort, record scope and actor scope already
     * compose on. Called by
     * {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest::auditQuery()}, so
     * the list, model-history, user-activity, export and (future) API surfaces
     * all inherit it structurally and none can forget it.
     */
    public function scope(AuditLogQuery $query): AuditLogQuery
    {
        if (! $this->enabled()) {
            return $query;
        }

        $tenant = $this->resolveCurrent();

        if ($tenant === null) {
            // authorize() already denied a null-scope caller on the FormRequest
            // paths; re-assert so a direct query-factory consumer fails closed.
            $this->assertReadableScope();
        }

        return $query->forTenant((string) $tenant, $this->includeNull(), $this->column());
    }

    /**
     * A storable/comparable tenant identifier: a non-empty string or an int.
     */
    private function usable(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && $value !== '');
    }
}
