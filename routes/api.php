<?php

declare(strict_types=1);

use Hashox\AuditTrail\Http\Controllers\Api\AuditAnnotationController;
use Hashox\AuditTrail\Http\Controllers\Api\AuditLogController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Package JSON API routes (v1.2; the API-and-tenant decision)
|--------------------------------------------------------------------------
|
| Loaded by AuditTrailServiceProvider::registerApiRoutes() inside a group that
| already carries every configured attribute: prefix (api.prefix), the
| api.middleware stack (default ['auth', 'api']) and the name prefix
| `route_name_prefix` + '.api.' (names audit-trail.api.*, the API-and-tenant decision). The
| group exists ONLY when `enabled` AND `api.enabled` are both on — this file is
| never included otherwise, so the default-boot route inventory stays
| byte-identical and the frozen route-inventory guard tests are untouched while
| api.enabled is false (the API-and-tenant decision).
|
| The API is independent of dashboard.enabled / register_routes (the API-and-tenant decision):
| a host may serve the JSON surface without the HTML dashboard. It also
| carries NO `web` middleware — no session, no CSRF — and the dashboard guest
| seam never applies, so every caller is an authenticated principal of the
| host's `auth`/token stack.
|
| Per-route additions below are limited to the ability each route
| enforces through the audit-trail.authorize alias, exactly like
| routes/web.php. Every action additionally re-checks api.enabled at request
| time so a stale route cache cannot keep a disabled API reachable.
|
| Static segments are declared before the /logs/{id} parameter route, which
| carries a whereNumber constraint, so `/model/{type}/{id}`, `/user/{type}/{id}`
| and `/export` can never be read as an audit id.
 */

// List — full audit log over the seam; permissions.view.
Route::get('/logs', [AuditLogController::class, 'index'])
    ->middleware('audit-trail.authorize:view')
    ->name('index');

// Model record history (web parity with audit-trail.model-history); the
// {type} segment resolves only to an audited Eloquent class inside the
// controller (never trusted as a class name), so an unknown/non-audited type
// 404s without leaking class details. {id} stays unconstrained (UUID-safe key).
Route::get('/model/{type}/{id}', [AuditLogController::class, 'modelHistory'])
    ->middleware('audit-trail.authorize:view')
    ->name('model-history');

// User activity (web parity with audit-trail.user-activity); the identity is
// the {type}+{id} pair, {id} digit-constrained in the controller.
Route::get('/user/{type}/{id}', [AuditLogController::class, 'userActivity'])
    ->middleware('audit-trail.authorize:view')
    ->name('user-activity');

// Filtered CSV/JSON export (web parity with audit-trail.export, per the
// API-and-tenant decision). Registered only while export.enabled; the action
// re-checks the switch plus the export/view ability at request time.
if ((bool) config('audit-trail.export.enabled', true)) {
    $exportAction = (bool) config('audit-trail.export.permission_required', true) ? 'export' : 'view';

    Route::get('/export', [AuditLogController::class, 'export'])
        ->middleware('audit-trail.authorize:' . $exportAction)
        ->name('export');
}

// Detail — permissions.view_detail; {id} numeric-constrained. Fetched inside
// the tenant verdict in the controller, so a missing or cross-tenant id is one
// generic 404 (never an existence oracle, the API-and-tenant decision).
Route::get('/logs/{id}', [AuditLogController::class, 'show'])
    ->whereNumber('id')
    ->middleware('audit-trail.authorize:view_detail')
    ->name('show');

// Annotations — comments and tags, v2.0. Registered
// ONLY while annotations.enabled, so with the shipped default (false) no
// annotation route exists and the default-boot inventory is unchanged. The
// whole block also lives inside the api.enabled group, so annotations require
// BOTH switches; every action re-checks them at request time (stale-route-cache
// guard). These are the API's only non-GET operations — safe without CSRF
// because the group carries no `web` middleware (token/session-bearer auth).
//
// Reads reuse permissions.view_detail; writes (create comment, attach/detach
// tag) reuse the dedicated permissions.annotate ability through
// AuditGate seam. {id} stays numeric-constrained; the parent audit record is
// tenant-gated in the controller before any annotation row is touched, so a
// cross-tenant annotation attempt is one generic 404 (the API-and-tenant decision).
if ((bool) config('audit-trail.annotations.enabled', false)) {
    Route::get('/logs/{id}/comments', [AuditAnnotationController::class, 'listComments'])
        ->whereNumber('id')
        ->middleware('audit-trail.authorize:view_detail')
        ->name('comments.index');

    Route::post('/logs/{id}/comments', [AuditAnnotationController::class, 'storeComment'])
        ->whereNumber('id')
        ->middleware('audit-trail.authorize:annotate')
        ->name('comments.store');

    Route::get('/logs/{id}/tags', [AuditAnnotationController::class, 'listTags'])
        ->whereNumber('id')
        ->middleware('audit-trail.authorize:view_detail')
        ->name('tags.index');

    Route::post('/logs/{id}/tags', [AuditAnnotationController::class, 'attachTag'])
        ->whereNumber('id')
        ->middleware('audit-trail.authorize:annotate')
        ->name('tags.attach');

    // {tag} is a taxonomy value (a plain segment); detach is not
    // taxonomy-restricted so a value dropped from the taxonomy after attaching
    // can still be removed.
    Route::delete('/logs/{id}/tags/{tag}', [AuditAnnotationController::class, 'detachTag'])
        ->whereNumber('id')
        ->middleware('audit-trail.authorize:annotate')
        ->name('tags.detach');
}
