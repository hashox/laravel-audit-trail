<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Actions\RestoreAuditVersion;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The dashboard restore action.
 *
 * Deliberately thin — one decision per layer, so the security-relevant logic
 * cannot drift between the route and the API seam:
 * - **authentication + permission** come from the route group (`web`, `auth`,
 * `audit-trail.guest`, `audit-trail.authorize:restore`). Because
 * method 3 lets a host mount this controller on its own route, the
 * gate seam is re-asserted here for the acting user (every dashboard
 * action checks permission); guests can never pass either way, as
 * `restore` is a destructive action under `read_only_for_guest`.
 * - **CSRF** is the `web` group's `VerifyCsrfToken`; this route is POST
 * only, so a safe-method guesser can never reach a write.
 * - **confirmation** is validated here as a required exact match of
 * `audit-trail.restore.confirm_phrase` — an absent or mismatched
 * value is a 422 validation failure, never a silent restore.
 * - **resolution, field whitelisting, conflict detection, the transaction and
 * the entry** belong to {@see RestoreAuditVersion}.
 *
 * Outcomes are surfaced as a flash status plus a generic message; no stored
 * value, ability name or configuration detail is echoed back (discipline
 * carried over from). Missing records throw ModelNotFoundException
 * (404); the action signals a concurrent-change conflict as a RuntimeException
 * coded 409 and every other refusal (disabled, non-restorable version,
 * unresolvable model) as one coded 422 — Laravel renders each, and neither
 * path has written anything.
 *
 * Updated by: every outcome additionally flashes a machine-readable
 * code under `audit_flash` (restore_ok / restore_missing / restore_conflict /
 * restore_refused) before aborting, so the themed detail page renders the
 * translated, accessible state when the browser lands back there after the
 * redirect a validation failure already performs. The HTTP codes themselves
 * are untouched — direct (non-HTML-flow) callers still see 404/409/422, and
 * the flashed strings are codes, never raw exception messages, so no field
 * name or internal detail leaks into the session.
 *
 * Bounded decision: the exception messages thrown by RestoreAuditVersion stay
 * English (they may name a field and belong in logs, not in a flash); the
 * dashboard shows only the translated generic state for that code.
 *
 * Updated by: the POST body may carry a `fields`
 * array selecting which captured fields to restore. Its absence keeps the
 * all-field restore, so existing callers and the direct POST contract
 * are unchanged; when present, the names are passed to the action, which
 * re-validates each against the restorable whitelist and fails closed (422
 * refusal) on any unknown, excluded, hidden or non-writable name — the client
 * list can never widen the write surface. An all-unchecked form still posts
 * `fields` (as an empty set) and is refused rather than silently restoring
 * everything.
 *
 * @internal Concrete controller (src/Http/Controllers/* — the
 * class and its action names are the reusable surface).
 */
final class RestoreAuditController
{
    public function __construct(
        private readonly AuditGate $gate,
    ) {}

    /**
     * POST /{audit}/restore — restore the subject to the version this entry
     * captured, then record a `restored` entry referencing it.
     */
    public function __invoke(Request $request, Audit $audit): RedirectResponse
    {
        $user = $request->user();

        // The route only registers while the switch, and the
        // action re-asserts it, so a stale route cache or a host-mounted route
        // cannot reach a disabled restore.
        abort_unless((bool) config('audit-trail.restore.enabled', false), 403, 'This action is unauthorized.');

        // belt-and-braces for host-mounted routes: the same AuditGate
        // seam the middleware used, evaluated for the current actor.
        abort_unless($this->gate->permits('restore', $user), 403, 'This action is unauthorized.');

        // (the API-and-tenant decision): restore reaches this action through
        // implicit model binding, not AuditListRequest, so the tenant verdict is
        // asserted here before any write. A cross-tenant entry is a 404 (never a
        // 403 — no existence oracle, and nothing is restored); a null-scope
        // caller on an isolated deployment is a 403. No-ops while tenancy is off.
        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();
        $tenants->assertRecordVisible($audit);

        $confirmed = $request->validate(
            [
                'confirm' => 'required|string',
                'comment' => 'nullable|string|max:500',
                // An optional selected-field list. Only
                // shallow string names are accepted here; whether each name is
                // actually restorable is decided by the action's whitelist.
                // `nullable` per item: the form's hidden placeholder submits an
                // empty value (null after ConvertEmptyStringsToNull) so an
                // all-unchecked post still carries `fields`; it is filtered to
                // an empty selection below and refused by the action, never
                // turned into a silent all-field restore.
                'fields' => 'nullable|array',
                'fields.*' => 'nullable|string|max:64',
            ],
            [
                // The message is translated so the theme renders the
                // same string from the same key either way (the errors bag
                // carries it back to the detail page on the redirect).
                'confirm.required' => trans('audit-trail::messages.restore_status_invalid'),
            ],
        );

        // An explicit, exact confirmation phrase — compared against
        // the configured value, never against a client-supplied expectation.
        $phrase = (string) config('audit-trail.restore.confirm_phrase', 'RESTORE');

        if (! hash_equals($phrase, (string) $confirmed['confirm'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'confirm' => trans('audit-trail::messages.restore_status_invalid'),
            ]);
        }

        $comment = isset($confirmed['comment']) && is_string($confirmed['comment']) ? trim($confirmed['comment']) : null;

        // `fields` present = a selected-field restore; absent = the
        // all-field default. The form always posts the key (a hidden
        // placeholder guarantees the array shape), so an all-unchecked submit
        // yields an empty selection the action refuses — never a silent
        // all-field restore. Names are re-validated authoritatively downstream.
        $only = null;

        if ($request->has('fields')) {
            $only = array_values(array_filter(
                array_map(static fn ($field): string => (string) $field, (array) ($confirmed['fields'] ?? [])),
                static fn (string $field): bool => $field !== '',
            ));
        }

        // Domain outcomes are translated to stable HTTP codes so no raw
        // exception (and no value/SQL detail) leaks to the client, and the
        // failure paths have already rolled back inside the action.
        try {
            app(RestoreAuditVersion::class)->handle($audit, $comment !== '' ? $comment : null, $only);
        } catch (ModelNotFoundException) {
            // Flash the coded state first so the themed detail page
            // can render it translated; the abort still answers this request
            // with the HTTP contract (404) unchanged.
            $request->session()->flash('audit_flash', 'restore_missing');
            abort(404, 'The audited record no longer exists.');
        } catch (RuntimeException $failure) {
            // The action carries the outcome on the exception code (409 conflict,
            // 422 refusal); an unexpected code fails closed to 422 rather than
            // leaking a 500 or a raw message. The flashed value is only the
            // coded state — the raw message names fields for logs, never for
            // the dashboard (a deliberate rule).
            $status = in_array($failure->getCode(), [RestoreAuditVersion::HTTP_CONFLICT, RestoreAuditVersion::HTTP_REJECTED], true)
                ? $failure->getCode()
                : RestoreAuditVersion::HTTP_REJECTED;

            $request->session()->flash('audit_flash', $status === RestoreAuditVersion::HTTP_CONFLICT
                ? 'restore_conflict'
                : 'restore_refused');

            abort($status, $failure->getMessage());
        }

        return redirect()->back()
            ->with('status', 'restore_ok')
            ->with('audit_flash', 'restore_ok');
    }
}
