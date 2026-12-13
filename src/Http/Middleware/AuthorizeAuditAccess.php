<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Middleware;

use Closure;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permission enforcement middleware for the dashboard route group
 *
 *
 * Complements — never replaces — the `auth` middleware: login is enforced by
 * the effective route middleware (default `web, auth`; the
 * AuditConfig::routeMiddleware() relaxation drops `auth` only for the
 * conservative guest pair). This middleware adds the per-action permission
 * check on top, so every dashboard action — list, detail, export, restore,
 * delete, settings — is gated by its ability whether or not the host
 * uses a permission package.
 *
 * Usage (routes, or any host route):
 * `middleware('audit-trail.authorize:view')`, `...:export`, `...:delete`, …
 * Unknown action names fail closed for guests and map to an ability of the
 * same name for users ({@see AuditGate::permits()}).
 *
 * Denied requests abort 403 with Laravel's generic authorization message —
 * never the ability list, configured tokens, or record content.
 *
 * @internal Concrete middleware (src/Http/Middleware/* —
 * Internal); the alias `audit-trail.authorize` and its behavior are
 * the documented surface.
 */
final class AuthorizeAuditAccess
{
    public function __construct(
        private readonly AuditGate $gate,
        private readonly AuditConfig $config,
    ) {}

    /**
     * @param string $action canonical action key (default: view)
     */
    public function handle(Request $request, Closure $next, string $action = 'view'): Response
    {
        $user = $request->user();

        // belt-and-braces: login is normally enforced by the
        // effective group middleware, but a route that mounts only this
        // alias must not silently open to guests. Under the conservative
        // guest pair the request legitimately continues unauthenticated —
        // ValidateGuestAccess has already run (group order) and AuditGate
        // keeps the caller read-only from here.
        if ($user === null && $this->config->requiresAuthentication()) {
            abort(403, 'This action is unauthorized.');
        }

        // Unknown action names are not seams: deny rather than guess.
        if (! in_array($action, AuditGate::ACTIONS, true)) {
            abort(403, 'This action is unauthorized.');
        }

        if (! $this->gate->permits($action, $user)) {
            abort(403);
        }

        return $next($request);
    }
}
