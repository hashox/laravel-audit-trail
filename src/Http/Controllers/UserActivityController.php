<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditTypeResolver;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * User activity page (`/user/{id}/audit-activity`
 * concept, `audit-trail.user-activity`, v1.1).
 *
 * "All changes made by one user" — every audit entry captured for one actor
 * identity — rendered in the resolved theme through the same query
 * seam, pagination, detail and diff contracts the global list uses. It
 * is the actor-scoped sibling of {@see AuditLogController::index()} and of
 * {@see ModelHistoryController} (record-scoped), and shares their
 * theme/layout cascade via {@see RendersThemedAuditViews} (the theming decision), so
 * all dashboard pages resolve the theme, the custom namespace, the embedded
 * host layout and dark mode identically — one dashboard, one theme.
 *
 * Identity scoping (known risk "identity ambiguity across guards"):
 * example URI carries only `{id}`, but a bare numeric id is NOT an
 * identity — stores user id *and* user type, and spreads equal
 * ids across guards. The route therefore scopes on `/user/{type}/{id}`
 * (bounded decision, owner-confirmed: mirrors the `/model/{type}/{id}`
 * shape established) and ANDs the resolved `user_type` + `user_id`
 * pair — plus the optional `guard` query parameter when present — onto the
 * builder through {@see AuditLogQuery::forUser()}. Equal ids of different
 * user models are different pages by construction, and `?guard=` keeps equal
 * ids of the same model authenticated through different guards apart. The
 * scoping also settles for free: guest/system actors are stored with a
 * null `user_id` (the labels are presentation of an *absent*
 * identity), so they can never satisfy `user_id = {id}` and are never
 * treated as authenticated user identities.
 *
 * Authorization is enforced before a row is read: the route carries
 * `audit-trail.authorize:view` and {@see AuditListRequest}
 * re-checks login + the `view` gate, exactly as the list and model-history
 * pages do. A host that mounts this action itself must
 * attach the same alias — it is public for that reuse.
 *
 * Safe type resolution: like {@see ModelHistoryController}, the `{type}`
 * segment resolves to a concrete class ONLY through a real `class_exists()`
 * name or a registered morph alias, and it must be an Eloquent model — a
 * non-existent class, a non-model or a malformed `{id}` aborts with one
 * generic 404 that never echoes the supplied values (a deliberate rule). The
 * audited-model allow-list does NOT apply here (a bounded decision): the user
 * type is an *actor* class, not an audited subject — hosts authenticate with
 * models they never audit, and the config even allows a resolver-backed identity;
 * requiring audited-ness would hide real activity.
 *
 * Deleted users are the known risk here ("deleted users lose useful audit
 * context"): rows denormalize `user_name`/`user_email` at capture time,
 * so the page never loads the user row — the heading label is read from the
 * most recent matching entry and stays usable after the user is deleted,
 * exactly like model history preserves a deleted record's history. An
 * identity with no entries renders the empty state, not a 404.
 *
 * @internal Concrete controller (src/Http/Controllers/*);
 * Public for method-3 host reuse, but the observable surface
 * is the `audit-trail.user-activity` route and its rendered page,
 * not this class.
 */
final class UserActivityController
{
    /**
     * The theme / layout render cascade the theming decision defines, shared with
     * {@see AuditLogController} and {@see ModelHistoryController}.
     */
    use RendersThemedAuditViews;

    /**
     * User activity (`/user/{type}/{id}` concept): the
     * identity's audit entries, validated/filtered/sorted/paginated through
     * the shared seam and scoped to the exact resolved user type + id
     * (+ optional guard).
     *
     * `user_id` is an unsigned big-int column; a route id outside that
     * shape can never match a stored identity and 404s generically (the same
     * digit vocabulary {@see AuditLogQuery}'s `user_id` filter accepts). This
     * is also what settles at the door: the label words "guest" and
     * "system" are not numeric, so a `/user/guest` or `/user/system` URL can
     * never be read as an authenticated user identity. The pattern itself
     * lives in {@see AuditTypeResolver} — one authority for web and API.
     */
    public function userActivity(AuditListRequest $request, string $type, string $id): View
    {
        try {
            $class = AuditTypeResolver::resolveUserType($type);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        if (! AuditTypeResolver::isValidUserId($id)) {
            abort(404);
        }

        // The optional guard narrowing is the validated `guard` filter
        // value (already shape-checked by AuditListRequest), never raw input.
        $guardValue = $request->validated('guard');
        $guard = is_string($guardValue) && trim($guardValue) !== '' ? trim($guardValue) : null;

        // Scope first, then paginate: forUser() ANDs the identity onto the
        // same builder search/filters/sort already compose, so the
        // count and the page are both identity-bounded.
        $query = $request->auditQuery()->forUser($class, $id, $guard);
        $page = $query->paginate((int) $request->validated('page'));

        // The cached actor label + email, read from the identity's
        // most recent entry so they survive deletion of the related user row.
        [$label, $email] = $this->cachedActor($class, $id, $guard);

        return $this->render('user-activity', [
            'title' => (string) trans('audit-trail::messages.user_activity'),
            'heading' => (string) trans('audit-trail::messages.user_activity_heading', [
                'user' => $label ?? '#' . $id,
            ]),
            'userType' => $class,
            'userId' => $id,
            'userLabel' => $label,
            'userEmail' => $email,
            'guard' => $guard,
            'paginator' => $page,
            'schema' => AuditLogQuery::schema(),
            'filters' => $request->filters() + [
                'search' => $request->input('search'),
            ],
            'sort' => (string) ($request->input('sort') ?? 'newest'),
            'perPage' => (int) $page->perPage(),
        ], $request->all());
    }

    /**
     * The cached actor identity — the `user_name`/`user_email`
     * denormalized onto the identity's most recent entry — so the heading and
     * identity line stay meaningful after the related user row is deleted.
     * Deliberately reads the stored columns only, never resolves the user
     * model. Because the scope requires a concrete `user_id`, every candidate
     * row is an authenticated identity by construction (guest/system
     * rows carry a null `user_id` and can never match), so the most recent
     * cached name is always a real actor label — no label-word filtering is
     * needed. Returns [null, null] when the identity has no cached display
     * fields (the heading then falls back to `#id`).
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function cachedActor(string $userType, string $userId, ?string $guard): array
    {
        // (the API-and-tenant decision): the cached label must be read through the same
        // tenant-scoped seam as the page itself. A direct Audit::query() here
        // would let another tenant's row for the same user id leak a name/email
        // into this heading. forUser() + sort('newest') reproduce the prior
        // ordering exactly (created_at desc, id desc — SORTS['newest']); scope()
        // is a no-op while tenancy is off, so single-tenant behavior is unchanged.
        $query = (new AuditLogQuery())->forUser($userType, $userId, $guard)->sort('newest');
        app(TenantContext::class)->scope($query);

        /** @var Audit|null $row */
        $row = $query->toBase()->first(['user_name', 'user_email']);

        if ($row === null) {
            return [null, null];
        }

        $name = $row->user_name;
        $email = $row->user_email;

        return [
            is_string($name) && $name !== '' ? $name : null,
            is_string($email) && $email !== '' ? $email : null,
        ];
    }
}
