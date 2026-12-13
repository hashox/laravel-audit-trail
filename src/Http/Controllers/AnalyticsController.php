<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Hashox\AuditTrail\Actions\BuildAuditAnalytics;
use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Illuminate\Contracts\View\View;

/**
 * Analytics dashboard page (widgets, bulk change
 * detection, anomaly rules, v2.0).
 *
 * One optional, DISABLED-by-default read surface rendering the bounded
 * aggregate widgets — most active users, most changed models, changes per
 * day, failed events, top IP addresses — plus the explainable anomaly
 * signals, all built by {@see BuildAuditAnalytics} so the numbers and their
 * window/tenant scope can never drift from each other. The page claims no
 * SIEM, no real-time streaming and no machine learning (out-of-scope):
 * it renders stored-row counters and the rule parameters behind them.
 *
 * Authorization is enforced before a row is read, twice over: the route
 * carries `audit-trail.authorize:view` and the request reaches
 * this action through {@see AuditListRequest}, which re-checks login, the
 * `view` gate through the shared AuditGate seam and the tenant readable-scope
 * (the API-and-tenant decision's fail-closed) exactly as the list/model-history/user-activity
 * pages do. The feature switch is re-checked at REQUEST time (the
 * export/restore precedent), so a route cached while
 * `analytics.enabled` was on cannot keep a disabled feature reachable.
 *
 * Tenant isolation is structural, never re-typed here: every aggregate
 * the action runs composes {@see \Hashox\AuditTrail\Support\TenantContext::scope()}
 * on the shared {@see AuditLogQuery} seam, including the correlated lookback
 * subqueries of the anomaly rules.
 *
 * Bounded date ranges: the validated `date_from`/`date_to`
 * pair narrows the analysis window; absent dates default to the last
 * `analytics.default_window_days` days and any span wider than
 * `analytics.max_window_days` is rejected with a field error by the action —
 * an aggregate can never be pointed at unbounded history through the URL.
 *
 * Theme/layout cascade via {@see RendersThemedAuditViews} (the theming decision), so
 * the page resolves the theme, the custom namespace, the embedded host layout
 * and dark mode identically to every other dashboard page.
 *
 * @internal Concrete controller (src/Http/Controllers/*);
 * Public for method-3 host reuse, but the observable surface
 * is the `audit-trail.analytics` route and its rendered page, not
 * this class.
 */
final class AnalyticsController
{
    /**
     * The theme / layout render cascade the theming decision defines, shared with every other
     * themed dashboard controller.
     */
    use RendersThemedAuditViews;

    /**
     * The analytics page: widgets + signals for the bounded window, rendered
     * in the resolved theme. `AuditListRequest` supplies the validated filter
     * vocabulary (and with it the login/gate/tenant authorization); the
     * aggregates themselves are built by the action, never by this controller.
     */
    public function analytics(AuditListRequest $request): View
    {
        // Request-time re-check: mirrors the export/restore switch
        // discipline — a stale route cache or a host-mounted route
        // method 3) cannot expose a feature the config has turned off.
        abort_unless(BuildAuditAnalytics::enabled(), 404);

        $action = app(BuildAuditAnalytics::class);
        $report = $action->build($request->validated());

        return $this->render('analytics', [
            'title' => (string) trans('audit-trail::messages.analytics'),
            'heading' => (string) trans('audit-trail::messages.analytics'),
            'report' => $report,
            'schema' => AuditLogQuery::schema(),
            'filters' => $request->filters(),
        ], $request->all());
    }
}
