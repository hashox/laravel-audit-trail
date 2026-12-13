<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers\Api;

use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\Http\Requests\Api\AuditListRequest;
use Hashox\AuditTrail\Http\Resources\AuditResource;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\AuditTypeResolver;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The read-only JSON API controller (the API-and-tenant decision).
 *
 * Five operations mirror the web dashboard one-for-one — list, detail, model
 * history, user activity and filtered export — and every one **reuses** the
 * existing seams rather than re-implementing a business rule, following the
 * API-and-tenant decision's "reused, never reimplemented" rule:
 * - the query/filter/sort/pagination predicate is {@see AuditListRequest::auditQuery()}
 * (the shared query seam), which already composes the tenant isolation
 * predicate, so the API can never drift from the dashboard row set;
 * - `{type}`/`{id}` resolution goes through {@see AuditTypeResolver}, the one
 * authority the web controllers use, so an unresolvable or
 * non-audited type is the same generic 404 that never echoes the input;
 * - authorization is the `audit-trail.authorize:{action}` route middleware plus
 * the FormRequest's own gate re-check — the identical {@see AuditGate} seam
 * (the API-and-tenant decision), never an API-only permission vocabulary;
 * - export delegates to {@see ExportAuditLogs} unchanged, keeping the
 * frozen artifact shape, headers, row cap and privacy floor.
 *
 * There is deliberately **no diff operation** (the detail payload carries
 * sanitized `old_values`/`new_values`/`changed_fields`) and **no write
 * operation** — restore/delete stay web-only (the API-and-tenant decision). The API group
 * carries no `web` middleware, so every operation is a safe GET and CSRF is
 * structurally impossible.
 *
 * Responses use the uniform `{data, meta, links}` envelope (the API-and-tenant decision);
 * the export operation is the sole, documented exception — it streams the
 * frozen `{meta, data[]}` document because it is a file artifact, not a
 * paginated resource.
 *
 * Disabled-API safety (the API-and-tenant decision): the routes register only while
 * `api.enabled` is on, and every action re-checks the switch at request time so
 * a stale route cache cannot keep a disabled API reachable — the export/restore
 * precedent. A disabled API is a generic 404 that reveals nothing.
 *
 * @internal Concrete controller (src/Http/Controllers/*); the
 * observable surface is the `audit-trail.api.*` routes and their
 * The API-and-tenant decision schemas, not this class.
 */
final class AuditLogController
{
    public function __construct(
        private readonly AuditGate $gate,
        private readonly ExportAuditLogs $export,
    ) {}

    /**
     * List logs (the API-and-tenant decision #1, `audit-trail.api.index`, ability
     * `permissions.view`): the full audit log, tenant-scoped,
     * filter/sort/pagination vocabulary.
     */
    public function index(AuditListRequest $request): JsonResponse
    {
        $this->assertApiEnabled();

        return $this->collection(
            $request->auditQuery()->paginate((int) $request->validated('page')),
        );
    }

    /**
     * Log detail (the API-and-tenant decision #2, `audit-trail.api.show`, ability
     * `permissions.view_detail`): one entry by numeric id with sanitized
     * old/new/changed values.
     *
     * The record is fetched manually inside the tenant verdict rather than
     * through implicit binding, so a missing id AND a cross-tenant id both
     * produce one generic 404 (`abort(404)`) — never the framework's
     * "No query results for model […]" body, which would echo the FQCN and id
     * (the API-and-tenant decision). A null-scope caller on an isolated deployment is a
     * 403, asserted before the row is read.
     */
    public function show(string $id): JsonResponse
    {
        $this->assertApiEnabled();

        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();

        $audit = Audit::query()->find($id);

        if (! $audit instanceof Audit) {
            abort(404);
        }

        $tenants->assertRecordVisible($audit);

        return new JsonResponse([
            'data' => (new AuditResource($audit))->resolve(),
            'links' => ['self' => request()->url()],
        ]);
    }

    /**
     * Model history (the API-and-tenant decision #3, `audit-trail.api.model-history`, ability
     * `permissions.view`): every entry for one `auditable_type`+`auditable_id`
     * pair (web parity). `{type}` resolves only to an audited Eloquent
     * class; anything else is a generic 404 that never echoes the value.
     */
    public function modelHistory(AuditListRequest $request, string $type, string $id): JsonResponse
    {
        $this->assertApiEnabled();

        try {
            $class = AuditTypeResolver::resolveAuditableType($type);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        $page = $request->auditQuery()
            ->forRecord($class, $id)
            ->paginate((int) $request->validated('page'));

        return $this->collection($page);
    }

    /**
     * User activity (the API-and-tenant decision #4, `audit-trail.api.user-activity`, ability
     * `permissions.view`): every entry for one actor `user_type`+`user_id` pair
     * (web parity), optionally narrowed by the validated `guard` filter.
     * `{type}` resolves to any Eloquent model; a non-model type or a non-digit
     * `{id}` is a generic 404 (the `guest`/`system` label words can never
     * resolve as an identity).
     */
    public function userActivity(AuditListRequest $request, string $type, string $id): JsonResponse
    {
        $this->assertApiEnabled();

        try {
            $class = AuditTypeResolver::resolveUserType($type);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        if (! AuditTypeResolver::isValidUserId($id)) {
            abort(404);
        }

        // The optional guard narrowing is the validated `guard` value,
        // never raw input (parity).
        $guardValue = $request->validated('guard');
        $guard = is_string($guardValue) && trim($guardValue) !== '' ? trim($guardValue) : null;

        $page = $request->auditQuery()
            ->forUser($class, $id, $guard)
            ->paginate((int) $request->validated('page'));

        return $this->collection($page);
    }

    /**
     * Filtered export (the API-and-tenant decision #5 /, `audit-trail.api.export`,
     * ability `permissions.export`, falling back to `view` when
     * `export.permission_required = false`): the artifact over the same
     * predicate as the list. Delegates to {@see ExportAuditLogs} unchanged —
     * same formats, `rows` budget that only lowers the cap, streaming response,
     * `X-Audit-Export-*` headers and per-row privacy floor. The feature switch
     * and the ability are re-asserted here for host-mounted routes (the web
     * {@see \Hashox\AuditTrail\Http\Controllers\ExportAuditController} discipline).
     */
    public function export(AuditListRequest $request): StreamedResponse
    {
        $this->assertApiEnabled();

        abort_unless($this->export->enabled(), 403, 'This action is unauthorized.');

        $action = (bool) config('audit-trail.export.permission_required', true) ? 'export' : 'view';
        abort_unless($this->gate->permits($action, $request->user()), 403, 'This action is unauthorized.');

        $format = (string) $request->input('format', 'csv');
        $rows = $request->input('rows');

        return $this->export->handle(
            $request->auditQuery(),
            $format,
            $request->filters(),
            is_scalar($rows) && $rows !== '' ? (int) $rows : null,
        );
    }

    /**
     * The uniform paginated envelope (the API-and-tenant decision): `data` is the resource
     * array, `meta` carries the {@see LengthAwarePaginator} facts (plus
     * `tenant_id` when isolation is on, so a client can verify the scope it
     * read), and `links` the navigational URLs. Built explicitly rather than
     * through Laravel's default resource-collection envelope so the meta/links
     * keys match the OpenAPI schema exactly.
     */
    private function collection(LengthAwarePaginator $page): JsonResponse
    {
        $meta = [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ];

        $tenants = app(TenantContext::class);

        if ($tenants->enabled()) {
            $meta['tenant_id'] = $tenants->resolveCurrent();
        }

        return new JsonResponse([
            'data' => AuditResource::collection($page->items())->resolve(),
            'meta' => $meta,
            'links' => [
                'self' => $page->url($page->currentPage()),
                'first' => $page->url(1),
                'last' => $page->url($page->lastPage()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
        ]);
    }

    /**
     * The API-and-tenant decision: re-check the activation switch at request time so a stale
     * route cache cannot keep a disabled API reachable. A disabled API answers
     * with the same generic 404 as an unknown route — no capability is
     * disclosed.
     */
    private function assertApiEnabled(): void
    {
        abort_unless((bool) config('audit-trail.api.enabled', false), 404);
    }
}
