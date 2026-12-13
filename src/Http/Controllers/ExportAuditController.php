<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Support\AuditGate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The dashboard export action.
 *
 * Deliberately thin — one decision per layer, mirroring the restore
 * controller so security-relevant logic cannot drift between the route and a
 * host-mounted copy:
 * - **the query** comes from {@see AuditListRequest::auditQuery()}, the exact
 * seam the list page uses, so an export of `?search=…&events[]=updated` is
 * the same row set the user is looking. No filter, sort or
 * search parameter is re-interpreted here.
 * - **authentication** is the route group's (`web`, `auth`,
 * `audit-trail.guest`) and the FormRequest's (`authorize()`); **permission**
 * is the `audit-trail.authorize:{export|view}` alias. Because
 * method 3 lets a host mount this action on its own route, the gate
 * seam is re-asserted here for the acting user — and a guest can never pass,
 * since `export` is a destructive action under `read_only_for_guest`
 *
 * - **the feature switch** is re-checked at request time, so a stale route
 * cache cannot keep a disabled export reachable (same rule the restore
 * seam follows).
 * - **formats, row budget, sanitization and the download headers** belong to
 * {@see ExportAuditLogs}; this class adds no serialization of its own.
 *
 * Bounded decision — `export.permission_required = false` ("Require
 * export permission") does **not** open exports to every logged-in user: the
 * action then requires the configured *view* ability instead, so disabling the
 * dedicated export permission never grants access the dashboard itself would
 * deny. The strictest-secure reading; documented in docs/export.md.
 *
 * Validation failures (an unconfigured or unimplemented `format`) surface
 * as a 422 from {@see ExportAuditLogs} through the framework's normal
 * ValidationException handling — nothing is written to the client first,
 * because the action computes the count and the format verdict before
 * emitting any byte.
 *
 * @internal Concrete controller (src/Http/Controllers/* — the class
 * and its action name are the reusable surface).
 */
final class ExportAuditController
{
    public function __construct(
        private readonly AuditGate $gate,
        private readonly ExportAuditLogs $export,
    ) {}

    /**
     * GET /audit-trail/export?format=csv|json — the filtered, authorized,
     * bounded download.
     */
    public function __invoke(AuditListRequest $request): StreamedResponse
    {
        // The route only registers while the switch, and the
        // action re-asserts it for host-mounted routes.
        abort_unless($this->export->enabled(), 403, 'This action is unauthorized.');

        // belt-and-braces: the same AuditGate seam the middleware used,
        // evaluated for the current actor.
        $action = $this->permissionRequired() ? 'export' : 'view';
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
     * `export.permission_required` (default true).
     */
    private function permissionRequired(): bool
    {
        return (bool) config('audit-trail.export.permission_required', true);
    }
}
