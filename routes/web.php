<?php

declare(strict_types=1);

use Hashox\AuditTrail\Http\Controllers\AnalyticsController;
use Hashox\AuditTrail\Http\Controllers\AuditLogController;
use Hashox\AuditTrail\Http\Controllers\ExportAuditController;
use Hashox\AuditTrail\Http\Controllers\ModelHistoryController;
use Hashox\AuditTrail\Http\Controllers\RestoreAuditController;
use Hashox\AuditTrail\Http\Controllers\UserActivityController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Package dashboard routes (MVP: list/detail/diff,
|  v1.1 additions: export, restore, model history)
|--------------------------------------------------------------------------
|
| Loaded by AuditTrailServiceProvider::registerPackageRoutes() inside a
| group that already carries every configured attribute: prefix
| (dashboard.path), optional domain (dashboard.domain), the
| effective middleware stack (via AuditConfig::routeMiddleware plus
| the audit-trail.guest access seam) and the name prefix (route_name_prefix).
| The group exists only when enabled AND dashboard.enabled AND
| register_routes are all on; this file is never
| included otherwise, so no route here needs its own registration guard.
|
| Per-route additions below are limited to the action each route
| enforces through the audit-trail.authorize alias.
|
| Deliberately absent (still un-built, so an unfinished surface must not be
| routable): the API endpoints. Model history landed in v1.1
| and user activity in v1.1; both register unconditionally, like
| index/show/diff — are reads of the same view-gated data scoped to
| one record / one actor identity, not switch-bound features. The two
| switch-bound v1.1 features are export (registers only while
| `export.enabled` was, default true) and restore (only while
| `restore.enabled` was, opt-in, default false); both actions re-check
| their switch at request time, so a stale route cache cannot keep a disabled
| feature reachable.
|
| Static segments are declared before the {audit} parameter routes; those carry
| a whereNumber constraint, so `/export`, `/model/{type}/{id}` and
| `/user/{type}/{id}` can never be read as an audit id.
 */

// List — through the seam; permissions.view.
Route::get('/', [AuditLogController::class, 'index'])
    ->middleware('audit-trail.authorize:view')
    ->name('index');

// Filter apply (owner decision 2026-12-12, "without get method"): the
// dashboard filter forms POST here; AuditLogController::storeFilters()
// persists the validated list state in the session and redirects (PRG) to
// the clean index URL, so filter parameters never appear in the address
// bar. POST-only + CSRF via the web group (same discipline as the restore
// route); the ability is the identical `view` gate the list enforces
// — applying a filter is still a read. Static `filters` segment can never
// collide with the numeric {audit} routes below (method + shape both differ).
Route::post('/filters', [AuditLogController::class, 'storeFilters'])
    ->middleware('audit-trail.authorize:view')
    ->name('filters');

// Filtered CSV/JSON export (v1.1) — a read
// whose rows leave the application, so it carries its own ability through
// the same alias. The query is the list page's own: the request reaches
// ExportAuditController through AuditListRequest, so search/filters/sort are
// identical to the dashboard. `export.permission_required = false` falls the
// alias back to `view` rather than dropping authorization (docs/export.md).
if ((bool) config('audit-trail.export.enabled', true)) {
    $exportAction = (bool) config('audit-trail.export.permission_required', true) ? 'export' : 'view';

    Route::get('/export', ExportAuditController::class)
        ->middleware('audit-trail.authorize:' . $exportAction)
        ->name('export');
}

// Model record history (v1.1, `/model/{type}/{id}`)
// — "all changes for one record". Carries the same view permission as the list
// and reaches the controller through AuditListRequest, so login + the
// `view` gate are enforced identically. The {type} segment is resolved against
// the audited-model allow-list inside ModelHistoryController (never trusted as a
// class name), so an unknown or non-audited type 404s without leaking class
// details; {id} stays unconstrained because a primary key may be a UUID or
// other string. The leading static `model` segment plus the two extra path parts
// can never collide with the numeric {audit} routes below.
Route::get('/model/{type}/{id}', [ModelHistoryController::class, 'modelHistory'])
    ->middleware('audit-trail.authorize:view')
    ->name('model-history');

// User activity (v1.1, `/user/{id}/audit-activity` concept) — "all changes
// made by one user". Same view permission and same
// AuditListRequest enforcement as the list and model-history routes. The
// identity is the {type}+{id} pair, because a bare id would merge equal ids of
// different user models. It is resolved against class_exists()/the morph map inside
// UserActivityController — never trusted as a class name, an unknown or
// non-model type 404s without leaking details; the optional guard narrowing
// rides the validated `guard` query parameter. {id} stays
// digit-constrained in the controller (unsigned big-int column). The
// leading static `user` segment can never collide with the numeric {audit}
// routes below.
Route::get('/user/{type}/{id}', [UserActivityController::class, 'userActivity'])
    ->middleware('audit-trail.authorize:view')
    ->name('user-activity');

// Analytics (widgets, anomaly signals; v2.0) — an opt-in READ of the same
// view-gated data as the list, so it
// carries the same `view` ability through the alias and reaches the
// controller through AuditListRequest (login + gate + tenant readable-scope,
// identical to index). Registered only while `analytics.enabled` was on at
// boot (default false), so the default-boot route inventory is
// unchanged, and the action re-checks the switch at request time so a stale
// route cache cannot keep a disabled feature reachable. The leading static
// `analytics` segment can never collide with the numeric {audit} routes below.
if ((bool) config('audit-trail.analytics.enabled', false)) {
    Route::get('/analytics', [AnalyticsController::class, 'analytics'])
        ->middleware('audit-trail.authorize:view')
        ->name('analytics');
}

// Detail — permissions.view_detail; {audit} is numeric-constrained so a
// future static segment under the prefix can never collide with the
// parameter route (known risk note).
Route::get('/{audit}', [AuditLogController::class, 'show'])
    ->whereNumber('audit')
    ->middleware('audit-trail.authorize:view_detail')
    ->name('show');

// Old/new diff view — same detail permission.
Route::get('/{audit}/diff', [AuditLogController::class, 'diff'])
    ->whereNumber('audit')
    ->middleware('audit-trail.authorize:view_detail')
    ->name('diff');

// Version restore (v1.1) — a write, so POST only (CSRF
// via the web group), gated by permissions.restore, and registered only
// when the opt-in switch is on so a default install keeps the read-only
// surface plus export.
if ((bool) config('audit-trail.restore.enabled', false)) {
    Route::post('/{audit}/restore', RestoreAuditController::class)
        ->whereNumber('audit')
        ->middleware('audit-trail.authorize:restore')
        ->name('restore');
}
