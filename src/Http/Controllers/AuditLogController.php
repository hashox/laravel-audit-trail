<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/**
 * Read-only dashboard controller (Public
 * method 3 reuse: hosts may mount these actions in their own routes, even
 * with `register_routes = false`).
 *
 * v1.0 MVP actions: list, detail and diff. Export/restore are v1.1
 * features and deliberately have NO action here — no unfinished
 * surface may be routable. Model history is the
 * v1.1 read-and-render sibling of these actions; it lives in its own
 * {@see ModelHistoryController} but shares this controller's theme/layout
 * cascade through {@see RendersThemedAuditViews}, so every themed page
 * resolves identically.
 *
 * Response contract (supersedes the interim JSON): every
 * action renders the resolved theme's Blade view through the cascade the
 * theming decision defines, on top of the unchanged query seam and the Audit
 * model's sanitized display methods (`rawJson()`/`diffView()`), so
 * hidden fields are removed and the exclusion floor never
 * reaches a page). Routes, middleware, permissions and the data pipeline
 * asserted by the routing tests are untouched — only the response type
 * changed. {@see self::json()} keeps the interim payload available for
 * hosts that mounted the actions while the views were pending (a
 * convenience for method-3 reuse; the v1.0 API surface per is
 * still inert and lands with its own).
 *
 * Authorization is NOT this controller's concern: package routes enforce it
 * through the group middleware (`audit-trail.guest` + `audit-trail.authorize`),
 * and the list action additionally through {@see AuditListRequest}.
 * Hosts reusing the actions directly must mount equivalent middleware —
 * that is exactly why the route aliases are part of the public surface.
 */
final class AuditLogController
{
    /**
     * Session key for the dashboard list state (owner decision 2026-12-12,
     * "without get method"): the filter form POSTs to
     * {@see self::storeFilters()}, which persists the validated
     * {@see AuditListRequest::STATE_KEYS} vocabulary here and redirects
     * (PRG) to the clean index URL — filter params never linger in the
     * address bar. Explicit GET query parameters are still honored as
     * overrides on {@see self::index()} and sync back into the session, so
     * shared/bookmarked filtered links keep working. `page` is never
     * persisted: applying filters always restarts pagination.
     */
    private const LIST_STATE_KEY = 'audit-trail:list-state';

    /**
     * The theme / layout render cascade the theming decision defines, shared verbatim with the
     * model-history controller (see {@see RendersThemedAuditViews}
     * for why a `final` controller shares it as a trait rather than a base
     * class). Provides `render()` and the `THEMES` allow-list.
     */
    use RendersThemedAuditViews;

    /**
     * Dashboard list (`/`): validated filters,
     * search, sort and bounded pagination through the shared seam,
     * plus {@see AuditLogQuery::schema()} so both themes render their
     * controls from one definition (no client re-encodes
     * query logic).
     *
     * State source (owner decision 2026-12-12): the session-carried state
     * written by {@see self::storeFilters()}, overridden by any explicit
     * query parameters on the wire (which also sync back into the session).
     * A clean `/audit-trail` GET therefore renders the visitor's last
     * applied filters without a query string.
     */
    public function index(AuditListRequest $request): View
    {
        $state = $this->resolveListState($request);
        $query = $request->auditQueryForState($state);
        $page = $query->paginate((int) $request->validated('page'));
        $transport = $this->filterTransport($request);

        return $this->render('index', [
            'title' => (string) trans('audit-trail::messages.audit_log'),
            'paginator' => $page,
            'schema' => AuditLogQuery::schema(),
            'filters' => array_intersect_key($state, array_flip(AuditLogQuery::FILTER_KEYS)) + [
                'search' => $state['search'] ?? null,
            ],
            'sort' => (string) ($state['sort'] ?? 'newest'),
            'perPage' => (int) $page->perPage(),
            'filterMethod' => $transport['method'],
            'filterCarry' => $transport['carry'],
        ], $request->all());
    }

    /**
     * Filter apply (owner decision 2026-12-12): POST-only PRG target for
     * both themes' filter forms. The body is validated by the exact same
     * {@see AuditListRequest} vocabulary as the GET surface, narrowed to
     * {@see AuditListRequest::STATE_KEYS}, persisted in the session, and
     * answered with a redirect to the clean index URL — so the address bar
     * never carries filter parameters. A body carrying `at_action=clear`
     * (the Clear controls) resets the session state instead; a body carrying
     * `at_clear_search=1` (the search field's x-mark, which submits the whole
     * form) drops only the search term. CSRF rides the web group like the
     * restore POST; validation failures redirect back with the standard
     * error bag the views already render.
     */
    public function storeFilters(AuditListRequest $request): RedirectResponse
    {
        if (! $request->hasSession()) {
            return $this->redirectToList();
        }

        if ($request->input('at_action') === 'clear') {
            $request->session()->put(self::LIST_STATE_KEY, []);

            return $this->redirectToList();
        }

        $state = array_intersect_key($request->validated(), array_flip(AuditListRequest::STATE_KEYS));

        if ($request->input('at_clear_search') === '1') {
            unset($state['search']);
        }

        $request->session()->put(self::LIST_STATE_KEY, $state);

        return $this->redirectToList();
    }

    /**
     * Effective list state for the current index request: session state ∩
     * the vocabulary, overridden by the query keys actually SENT on the
     * wire — {@see AuditListRequest::sentQueryKeys()}, never
     * `$request->query()`, because prepareForValidation merges the
     * normalized defaults into the GET query bag and those injected
     * defaults would otherwise shadow the session on every clean GET.
     * Wire overrides sync back into the session so later clean pagination
     * continues the shared-link state.
     *
     * @return array<string, mixed>
     */
    private function resolveListState(AuditListRequest $request): array
    {
        $keys = array_flip(AuditListRequest::STATE_KEYS);

        // A read-only guest holds no state at all — the session is included,
        // since writing one would be a state change the floor
        // exists to prevent. Such a visitor is served purely by the explicit
        // query parameters below.
        $readOnlyGuest = $this->isReadOnlyGuest($request);
        $useSession = ! $readOnlyGuest && $request->hasSession();

        $session = $useSession
            ? array_intersect_key((array) $request->session()->get(self::LIST_STATE_KEY, []), $keys)
            : [];

        $present = array_intersect_key(array_flip($request->sentQueryKeys()), $keys);
        $wire = array_intersect_key($request->validated(), $present);

        $state = array_merge($session, $wire);

        // The search field's x-mark submits the whole form, so on the GET
        // transport (a read-only guest) the index action has to honor it too —
        // there is no {@see self::storeFilters()} body to inspect.
        if ($request->input('at_clear_search') === '1') {
            unset($state['search']);
        }

        if ($useSession && ($wire !== [] || $request->input('at_clear_search') === '1')) {
            $request->session()->put(self::LIST_STATE_KEY, $state);
        }

        return $state;
    }

    /**
     * Whether this visitor is a guest under the read-only floor:
     * unauthenticated, admitted through the relaxation pair, with
     * `dashboard.read_only_for_guest` on — the state
     * {@see \Hashox\AuditTrail\Http\Middleware\ValidateGuestAccess} answers with
     * one generic 403 for every non-safe method.
     */
    private function isReadOnlyGuest(AuditListRequest $request): bool
    {
        if ($request->user() !== null) {
            return false;
        }

        $config = AuditConfig::fromRuntime();

        return ! $config->requiresAuthentication() && $config->readOnlyForGuest;
    }

    /**
     * Filter-form transport for this visitor (owner decision 2026-12-12).
     *
     * POST + session is the dashboard default. A read-only guest gets the
     * original GET form back: every POST is a generic 403 for them, so a POST
     * filter bar would be dead on arrival on a guest dashboard, and the query
     * string is the only transport a visitor with no writable state has.
     *
     * `carry` lists the parameters the visitor arrived with that are not
     * filters themselves — above all the guest `access_token` — because a form
     * submission replaces the query string wholesale and would otherwise drop
     * them. Only what the client itself presented in the query is ever carried;
     * a header-presented token is never reflected into markup (the family
     * safeguard {@see \Hashox\AuditTrail\Http\Middleware\ValidateGuestAccess}
     * documents).
     *
     * @return array{method: string, carry: array<string, mixed>}
     */
    private function filterTransport(AuditListRequest $request): array
    {
        if (! $this->isReadOnlyGuest($request)) {
            return ['method' => 'post', 'carry' => []];
        }

        $sent = array_intersect_key($request->query(), array_flip($request->sentQueryKeys()));

        $carry = array_diff_key($sent, array_flip(AuditListRequest::STATE_KEYS), ['page' => true]);

        return [
            'method' => 'get',
            'carry' => array_filter($carry, static fn (mixed $value): bool => is_scalar($value)),
        ];
    }

    /**
     * PRG target for {@see self::storeFilters()}: the clean index URL. The
     * registered `<prefix>.index` name wins; with `register_routes = false`
     * the host owns the URIs, so the redirect degrades to the configured
     * dashboard.path — the same fallback the theme views' `$url()` helpers
     * apply.
     */
    private function redirectToList(): RedirectResponse
    {
        $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
        $indexName = $prefix . '.index';

        if (Route::has($indexName)) {
            return redirect()->route($indexName);
        }

        return redirect()->to('/' . trim((string) config('audit-trail.dashboard.path', 'audit-trail'), '/'));
    }

    /**
     * Detail page (`/{audit}`): the
     * sanitized full record. Missing records 404 through implicit model
     * binding before this action runs — an id that does not exist never
     * reaches a query here.
     *
     * (the API-and-tenant decision): this record-bound route reaches the action
     * through implicit binding, NOT {@see AuditListRequest}, so the tenant
     * verdict is asserted here. A record outside the caller's tenant is a 404
     * (never a 403 — no existence oracle); a null-scope caller on an isolated
     * deployment is a 403. Both are no-ops while tenancy is disabled.
     */
    public function show(Audit $audit): View
    {
        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();
        $tenants->assertRecordVisible($audit);

        return $this->render('show', [
            'title' => trans('audit-trail::messages.audit_log') . ' #' . (string) $audit->id,
            'audit' => $audit,
        ]);
    }

    /**
     * Old/new diff page (`/{audit}/diff`):
     * per-field old/new pairs restricted to the visible changed fields
     * rendered by the shared diff component in detail mode.
     *
     * Same record-bound tenant verdict as {@see self::show} — a
     * cross-tenant diff is a 404, a null-scope caller a 403.
     */
    public function diff(Audit $audit): View
    {
        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();
        $tenants->assertRecordVisible($audit);

        return $this->render('diff', [
            'title' => trans('audit-trail::messages.diff') . ' · ' . trans('audit-trail::messages.audit_log')
                . ' #' . (string) $audit->id,
            'audit' => $audit,
        ]);
    }

    /**
     * Interim JSON payload, kept for host reuse and
     * the future API resource. Not routed by the package in v1.0.
     *
     * @return array<string, mixed>
     */
    public function json(AuditListRequest $request): JsonResponse
    {
        $page = $request->auditQuery()->paginate((int) $request->validated('page'));

        return new JsonResponse([
            'data' => array_map(
                static fn (Audit $audit): array => $audit->rawJson(),
                $page->items(),
            ),
            'meta' => [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ],
            'schema' => AuditLogQuery::schema(),
        ]);
    }
}
