<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Requests\Api;

use Hashox\AuditTrail\Http\Requests\AuditListRequest as BaseAuditListRequest;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\TenantContext;

/**
 * The JSON API validation request (the API-and-tenant decision).
 *
 * A thin subclass of the dashboard {@see BaseAuditListRequest}: it inherits the
 * *exact* filter/search/sort vocabulary and validation rules verbatim, so web
 * and API filter parity is structural — never a re-typed rule list, per the
 * API-and-tenant decision. Only two seams diverge, both by contract:
 *
 * - **Authorization (the API-and-tenant decision).** The dashboard guest relaxation
 * (`requires_login=false` + `allow_guest=true`) NEVER applies to the API:
 * every caller is an authenticated principal, so login is required
 * unconditionally here rather than through {@see \Hashox\AuditTrail\Support\AuditConfig::requiresAuthentication()}.
 * The `view` gate and the tenant readable-scope check are the same seams the
 * web request uses ("gate only when defined", the API-and-tenant decision's fail-closed).
 * - **Pagination (the API-and-tenant decision).** The default page size is
 * `api.pagination_limit` (50), not the dashboard's 25, and the hard ceiling
 * is `min(api.pagination_limit, AuditLogQuery::MAX_PER_PAGE)` — the API cap
 * can be lowered by config but never raised above the frozen query-seam
 * constant (100).
 *
 * The per-operation ability (`view`/`view_detail`/`export`) is enforced by the
 * `audit-trail.authorize:{action}` route middleware exactly as on the web
 * routes; this request re-asserts the `view` floor for the list-shaped surfaces
 * (list/model-history/user-activity/export), matching the web FormRequest.
 *
 * @internal Concrete FormRequest (src/Http/Requests/* — Internal);
 * the stable surface is the parameter vocabulary of
 * {@see AuditLogQuery::schema()} it validates against, identical to
 * the web request.
 */
class AuditListRequest extends BaseAuditListRequest
{
    /**
     * API authorization (the API-and-tenant decision): login is unconditional — the guest
     * seam is web-only — then the same `view` gate and tenant readable-scope
     * verdict the dashboard request applies.
     */
    public function authorize(): bool
    {
        if (! auth()->check()) {
            return false;
        }

        if (! app(AuditGate::class)->permits('view', auth()->user())) {
            return false;
        }

        // The API-and-tenant decision: a null-scope caller on an isolated deployment is
        // denied (403), fail-closed. A no-op while tenancy is disabled.
        return app(TenantContext::class)->hasReadableScope();
    }

    /**
     * The API page-size ceiling (the API-and-tenant decision): `api.pagination_limit`
     * clamped into `[1, MAX_PER_PAGE]`, so config can lower the cap but never
     * raise it above the frozen query-seam constant.
     */
    protected function maxPerPage(): int
    {
        return max(1, min((int) config('audit-trail.api.pagination_limit', 50), AuditLogQuery::MAX_PER_PAGE));
    }

    /**
     * The API default page size is the ceiling itself — `api.pagination_limit`
     * (50), not the dashboard's `items_per_page` (25).
     */
    protected function defaultPerPage(): int
    {
        return $this->maxPerPage();
    }
}
