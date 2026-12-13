<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Http\Controllers\AuditLogController;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Tests real export controls in both dashboard themes
 * (wires the route into the list pages).
 *
 * The control appears only when the feature AND the permission allow
 * it: a denied user, a read-only guest, a disabled switch or a
 * permission_required=false install with a denied view ability all see
 * the page WITHOUT the control (decided server-side, no hidden markup).
 * The form submits the current search, filters and sort: the hidden
 * inputs are the schema-vocabulary parameters of the live request, and
 * the rendered form's own action URL downloads exactly the rows the
 * filtered dashboard page shows (known risk: browser form state can
 * never differ from the server query because the server renders it).
 * Only enabled CSV/JSON options render; an unimplemented or disabled
 * format never becomes an advertised option.
 * The empty result set renders a clear, accessible status instead of
 * the form, and a tampered format fails visibly through the page's
 * error alert.
 * No inert prototype export button remains: every shipped control is a
 * real submit inside the export form, with no FontAwesome/onclick/CDN
 * artifact from ui/*.html.
 *
 * Browser-level QA (downloading from a real browser in both
 * themes) is not automatable here; the equivalent server-side evidence is
 * form-action round-trip, and the manual pass is reported as not-run.
 */
final class ExportDashboardTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The dashboard reads the real table, so the publishable consumer
        // stub is executed exactly as `migrate` would after publishing.
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: start from the shipped
        // defaults, then opt in per test (AuditExportTest precedent).
        $this->packageConfig([
            'export.enabled' => true,
            'export.formats' => ['csv', 'json'],
            'export.max_rows' => 5000,
            'export.permission_required' => true,
            'permissions.export' => 'audit-trail.export',
            'permissions.view' => 'audit-trail.view',
            'models' => [],
            'restore.enabled' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Visible exactly when feature + permission allow
    // ------------------------------------------------------------------

    public function test_permitted_users_see_a_working_export_control_in_both_themes(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        $tailwind = $this->indexHtml('tailwind');
        self::assertStringContainsString('data-at-export="form"', $tailwind);
        self::assertStringContainsString('<form method="get" action="http://localhost/audit-trail/export"', $tailwind, 'The form targets the registered route.');
        self::assertStringContainsString('aria-label="Export audit log entries"', $tailwind, 'The form has an accessible name.');
        self::assertStringContainsString('id="at-export-format" name="format"', $tailwind);
        // Owner decision 2026-12-12: the Tailwind variant is the prototype's
        // accent Export button (Play-CDN utilities + FA glyph), still a real
        // submit — holds, the surface classes changed.
        self::assertStringContainsString('rounded-lg bg-accent', $tailwind, 'Prototype accent Export button.');
        self::assertMatchesRegularExpression('/<button[^>]*type="submit">.*?Export/s', $tailwind, 'A real submit, not an inert prototype button.');
        self::assertStringNotContainsString(' total="', $tailwind, 'Component props never leak into the markup.');

        $bootstrap = $this->indexHtml('bootstrap');
        self::assertStringContainsString('data-at-export="form"', $bootstrap);
        self::assertStringContainsString('<form method="get" action="http://localhost/audit-trail/export"', $bootstrap);
        self::assertStringContainsString('form-select form-select-sm', $bootstrap, 'Bootstrap form vocabulary is layered on.');
        self::assertMatchesRegularExpression('/<button class="at-btn at-btn-primary btn btn-sm btn-primary" type="submit">.*?Export/s', $bootstrap);
    }

    public function test_the_control_disappears_when_the_feature_is_disabled(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        // Runtime flip only: the route was registered at boot (ships
        // on), but the control reads the switch at render time and hides.
        $this->packageConfig(['export.enabled' => false]);

        foreach (['tailwind', 'bootstrap'] as $theme) {
            $html = $this->indexHtml($theme);
            self::assertStringNotContainsString('data-at-export', $html, "{$theme}: no export control while the feature is off.");
            self::assertStringNotContainsString('name="format"', $html, "{$theme}: no format picker while the feature is off.");
        }
    }

    public function test_a_user_denied_the_export_ability_sees_no_control_and_gets_403(): void
    {
        $this->seedAudit();

        Gate::define('audit-trail.export', static fn (): bool => false);
        Gate::define('audit-trail.view', static fn (): bool => true);
        $this->actingAsUser();

        foreach (['tailwind', 'bootstrap'] as $theme) {
            self::assertStringNotContainsString('data-at-export', $this->indexHtml($theme), "{$theme}: denied users see no control.");
        }

        // The hidden UI and the server verdict agree.
        $this->get('/audit-trail/export?format=csv')->assertForbidden();
    }

    public function test_permission_required_false_hides_the_control_when_view_is_denied(): void
    {
        $this->seedAudit();

        // The alias falls back to `view` (docs/export.md bounded
        // decision), so the control must follow the same seam.
        $this->bootRoutes(['export.permission_required' => false]);

        Gate::define('audit-trail.view', static fn (): bool => false);
        Gate::define('audit-trail.export', static fn (): bool => true);
        $this->actingAsUser();

        $this->get('/audit-trail')->assertForbidden();
        $this->get('/audit-trail/export?format=csv')->assertForbidden();

        Gate::define('audit-trail.view', static fn (): bool => true);

        self::assertStringContainsString('data-at-export="form"', $this->indexHtml('tailwind'));
        $this->get('/audit-trail/export?format=csv')->assertOk();
    }

    public function test_a_read_only_guest_dashboard_renders_no_export_control(): void
    {
        $this->seedAudit();

        // The conservative guest pair opens the list pages (AUTH/), but
        // export is a destructive action under read_only_for_guest.
        $this->bootRoutes([
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['127.0.0.1'],
            'dashboard.read_only_for_guest' => true,
        ]);
        $this->asGuest();

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/audit-trail');
        $response->assertOk();
        self::assertStringNotContainsString('data-at-export', $response->getContent(), 'A guest never sees the control.');

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get('/audit-trail/export?format=csv')
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Only enabled CSV or JSON options render
    // ------------------------------------------------------------------

    public function test_only_enabled_formats_render_and_unimplemented_ones_never_do(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        $this->packageConfig(['export.formats' => ['csv']]);
        $html = $this->indexHtml('tailwind');
        self::assertStringContainsString('<input type="hidden" name="format" value="csv">', $html, 'A single format is a hidden input, not a choice of one.');
        self::assertStringNotContainsString('at-export-format', $html);
        self::assertStringNotContainsString('JSON', $html);

        $this->packageConfig(['export.formats' => ['json']]);
        $html = $this->indexHtml('bootstrap');
        self::assertStringContainsString('<input type="hidden" name="format" value="json">', $html);
        self::assertStringNotContainsString('at-export-format', $html);

        // A configured-but-unimplemented format is never advertised:
        // ['csv','xlsx'] collapses to the single usable format 'csv', so the
        // hidden input stands in for the select and 'xlsx' never reaches the
        // page.
        $this->packageConfig(['export.formats' => ['csv', 'xlsx']]);
        $html = $this->indexHtml('tailwind');
        self::assertStringContainsString('<input type="hidden" name="format" value="csv">', $html, 'Xlsx dropped, one usable format left.');
        self::assertStringNotContainsString('at-export-format', $html);
        self::assertStringNotContainsString('xlsx', $html);

        // Two usable formats alongside junk: the select renders exactly the
        // implemented ones, in configured order.
        $this->packageConfig(['export.formats' => ['json', 'xlsx', 'csv']]);
        $html = $this->indexHtml('tailwind');
        self::assertStringContainsString('<option value="json">', $html);
        self::assertStringContainsString('>JSON<', $html);
        self::assertStringContainsString('<option value="csv">', $html);
        self::assertStringContainsString('>CSV<', $html);
        self::assertStringNotContainsString('xlsx', $html);
        self::assertStringNotContainsString('<input type="hidden" name="format"', $html);

        $this->packageConfig(['export.formats' => ['xlsx']]);
        self::assertStringNotContainsString('data-at-export', $this->indexHtml('tailwind'));
    }

    // ------------------------------------------------------------------
    // The form submits the current search, filters and sort
    // ------------------------------------------------------------------

    public function test_the_form_carries_the_current_state_and_downloads_the_filtered_rows(): void
    {
        $this->seedAudit(['auditable_id' => 'INV-1', 'auditable_type' => 'App\\Model\\Invoice', 'created_at' => '2026-01-03 10:00:00']);
        $this->seedAudit(['auditable_id' => 'INV-2', 'auditable_type' => 'App\\Model\\Invoice', 'created_at' => '2026-01-05 10:00:00']);
        $this->seedAudit(['auditable_id' => 'PRJ-1', 'auditable_type' => 'App\\Model\\Project', 'created_at' => '2026-01-04 10:00:00']);
        $this->actingAsUser();

        $query = 'search=Invoice&date_from=2026-01-01&date_to=2026-01-31&events%5B0%5D=updated&sort=oldest&page=2&per_page=50';

        foreach (['tailwind', 'bootstrap'] as $theme) {
            $form = $this->exportForm($this->indexHtml($theme, $query));

            // The schema vocabulary of the live request, echoed as hidden
            // inputs — page/per_page deliberately not carried (the export
            // row budget is export.max_rows, not the HTML page size).
            self::assertStringContainsString('<input type="hidden" name="search" value="Invoice">', $form);
            self::assertStringContainsString('<input type="hidden" name="date_from" value="2026-01-01">', $form);
            self::assertStringContainsString('<input type="hidden" name="date_to" value="2026-01-31">', $form);
            self::assertStringContainsString('<input type="hidden" name="events[]" value="updated">', $form);
            self::assertStringContainsString('<input type="hidden" name="sort" value="oldest">', $form);
            self::assertStringNotContainsString('name="page"', $form);
            self::assertStringNotContainsString('name="per_page"', $form);
        }

        // The rendered form's own action URL, submitted with exactly the
        // state the form carries, downloads the filtered dashboard rows —
        // the server-side equivalent of the browser QA.
        $response = $this->get('/audit-trail/export?search=Invoice&date_from=2026-01-01&date_to=2026-01-31&events%5B0%5D=updated&sort=oldest&format=csv');
        $response->assertOk();
        self::assertSame('text/csv; charset=UTF-8', (string) $response->headers->get('Content-Type'));
        self::assertSame('2', (string) $response->headers->get('X-Audit-Export-Rows'), 'The export respects the filtered result set.');

        $body = (string) $response->streamedContent();
        self::assertStringContainsString('INV-1', $body);
        self::assertStringContainsString('INV-2', $body);
        self::assertStringNotContainsString('PRJ-1', $body);
    }

    public function test_a_host_mounted_dashboard_still_renders_the_control(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        // method 3: register_routes off, the host mounts the list
        // action; the export route name is absent, so the form degrades to
        // the configured dashboard path instead of throwing.
        $this->bootRoutes(['register_routes' => false]);

        $router = $this->app['router'];
        $router->middleware(['web', 'auth'])->get('/host/audit', [AuditLogController::class, 'index'])->name('host.audit.index');
        $router->getRoutes()->refreshNameLookups();

        $response = $this->get('/host/audit');
        $response->assertOk();
        self::assertStringContainsString('<form method="get" action="/audit-trail/export"', $response->getContent());
    }

    // ------------------------------------------------------------------
    // Empty, denied and failed states are clear and accessible
    // ------------------------------------------------------------------

    public function test_an_empty_result_set_renders_the_status_not_the_form(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        $html = $this->indexHtml('tailwind', 'search=nothing-matches-this');

        self::assertStringContainsString('data-at-export="empty"', $html);
        self::assertStringContainsString('data-at-state="export-empty"', $html);
        self::assertStringContainsString('role="status"', $html, 'The empty state is announced.');
        self::assertStringContainsString('Nothing to export: no entries match the current filters.', $html);
        self::assertStringNotContainsString('<form method="get" action="http://localhost/audit-trail/export"', $html, 'No form for an empty set.');
    }

    public function test_a_tampered_format_fails_visibly_through_the_page_error_alert(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        // Guard first: a format value in the page query never leaks into
        // the rendered control (the vocabulary is the server's, not the URL's).
        $form = $this->exportForm($this->indexHtml('tailwind', 'format=xlsx'));
        self::assertStringNotContainsString('xlsx', $form);

        // Failed state: a hand-crafted request outside the rendered
        // options is rejected with no body bytes and the failure is visible
        // on the dashboard through the error alert (the validation
        // error rides the session back over redirect()->back()).
        $this->get('/audit-trail/export?format=xlsx')->assertSessionHasErrors('format');

        $html = $this->indexHtml('tailwind');
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('The requested export format is not supported.', $html);
    }

    // ------------------------------------------------------------------
    // No inert prototype export button remains
    // ------------------------------------------------------------------

    public function test_no_prototype_artifact_or_inert_control_remains(): void
    {
        $this->seedAudit();
        $this->actingAsUser();

        foreach (['tailwind', 'bootstrap'] as $theme) {
            $html = $this->indexHtml($theme);
            $region = $this->exportRegion($html);

            // ui/*.html shipped `<i class="fa-solid fa-download">` inside an
            // inert <button>; owner decision 2026-12-12 re-adopts the glyph
            // for the Tailwind theme — but only ever inside the real,
            // submitting control. Bootstrap keeps the icon-free at-* skin.
            if ($theme === 'tailwind') {
                self::assertStringContainsString('fa-solid fa-download', $region, 'Tailwind ships the prototype accent Export glyph.');
            } else {
                self::assertStringNotContainsString('fa-solid', $region, "{$theme}: FontAwesome artifact.");
            }
            self::assertStringNotContainsString('onclick', $region, "{$theme}: inline handler artifact.");
            self::assertStringNotContainsString('href="#"', $region, "{$theme}: dead-link artifact.");
            self::assertSame(1, substr_count($region, '<button'), "{$theme}: exactly one button ships.");
            self::assertStringContainsString('type="submit"', $region, "{$theme}: the button submits the real form.");
            self::assertStringNotContainsString('//cdn.', $region, "{$theme}: the theming decision ships self-hosted assets only.");
        }
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * The rendered list page for a theme, optionally with a query string.
     */
    private function indexHtml(string $theme, string $query = ''): string
    {
        $this->packageConfig(['ui.theme' => $theme]);

        return $this->get('/audit-trail' . ($query === '' ? '' : '?' . $query))->assertOk()->getContent();
    }

    /**
     * The export <section> as rendered — assertions scope to it so a
     * NotContains check can never be satisfied by the filter form alone.
     */
    private function exportRegion(string $html): string
    {
        $start = strpos($html, '<section class="at-export');
        self::assertNotFalse($start, 'the export control must render for this scenario');
        $end = strpos($html, '</section>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /**
     * The export <form> inside the rendered region (assertions).
     */
    private function exportForm(string $html): string
    {
        $region = $this->exportRegion($html);
        $start = strpos($region, '<form method="get"');
        self::assertNotFalse($start, 'the export form must render for this scenario');
        $end = strpos($region, '</form>', $start);
        self::assertNotFalse($end);

        return substr($region, $start, $end - $start);
    }

    /**
     * Dot-key config writes plus the snapshot resets every consumer needs
     * (AuditExportTest precedent).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('audit-trail.' . $key, $value);
        }

        $this->app->forgetInstance(AuditConfig::class);
        $this->app->forgetInstance(AuditGate::class);
    }

    /**
     * Re-register the package routes after a boot-gated config flip (the
     * export route and its authorize alias are decided at boot
     * reboot pattern, refreshNameLookups included).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function bootRoutes(array $overrides = []): void
    {
        $this->packageConfig($overrides);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedAudit(array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Article',
            'auditable_id' => 'article-' . $sequence,
            'old_values' => ['title' => 'old-title'],
            'new_values' => ['title' => 'Alpha'],
            'changed_fields' => ['title'],
            'user_name' => 'Harness Actor',
            'user_email' => 'actor@example.test',
            'ip_address' => '203.0.113.1',
            'url' => '/articles/' . $sequence,
            'method' => 'POST',
            'source' => 'http',
            'guard' => 'web',
            'created_at' => '2026-11-25 09:00:00',
        ], $attributes));

        $audit->save();

        return $audit;
    }
}
