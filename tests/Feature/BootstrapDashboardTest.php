<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\SoftNote;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * Tests the Bootstrap list, detail and diff dashboard.
 *
 * The Bootstrap theme renders the agreed palette tokens through the
 * wrapper contract, uses Bootstrap class vocabulary and honors
 * ui.dark_mode = auto|on|off with data-bs-theme on <html> (standalone)
 * and data-at-dark on the wrapper (the theming decision).
 * Desktop tables (Bootstrap table/table-hover) and mobile cards
 * (d-none d-md-block / d-md-none) carry every column and both
 * quick actions.
 * Search, filters, sorting, pagination, result counts and the empty
 * state are server-driven via the seam.
 * Detail and diff show event, user, request, values, changed fields
 * and the optional raw JSON.
 * Offcanvas drawer markup present with correct a11y attributes; direct
 * diff route works as a standalone page; keyboard-accessible native
 * controls throughout.
 * No prototype demo records, no inert Export/Restore buttons, no CDN,
 * no Bootstrap JS bundle dependency (the theming decision).
 *
 * Browser-level scenarios (375/768/1440px, keyboard-only nav, dark mode) are
 * not automatable here; the markup contract they depend on is asserted below
 * and the manual pass is reported as not-run in the handoff.
 */
final class BootstrapDashboardTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Force bootstrap theme for all tests in this class.
        config(['audit-trail.ui.theme' => 'bootstrap']);
        $this->app->forgetInstance(AuditConfig::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    // ------------------------------------------------------------------
    // Theme, wrapper contract, dark mode, Bootstrap class vocabulary
    // ------------------------------------------------------------------

    public function test_index_renders_bootstrap_theme_on_the_wrapper_contract(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        self::assertStringContainsString('<!doctype html>', $html);
        self::assertStringContainsString('data-at-theme="bootstrap"', $html, 'Wrapper must declare bootstrap theme.');
        self::assertStringContainsString('id="audit-trail"', $html);
        self::assertStringContainsString('data-at-dark="auto"', $html, 'ui.dark_mode default is auto.');
        self::assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
        self::assertStringContainsString('noindex', $html, 'Audit log must never be crawled.');
        // Base CSS loaded exactly once from the package route.
        self::assertSame(1, substr_count($html, 'audit-trail-base.css'), 'CSS linked exactly once.');
        self::assertStringContainsString('/audit-trail/assets/audit-trail-base.css', $html);
    }

    public function test_bootstrap_classes_present_on_components(): void
    {
        $this->actingAsUser();
        $this->seedAudit();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Bootstrap table, card, badge, button classes.
        self::assertStringContainsString('class="at-list table table-hover table-sm', $html, 'Bootstrap table classes.');
        self::assertStringContainsString('class="at-card card', $html, 'Bootstrap card classes (mobile).');
        self::assertStringContainsString('class="at-badge badge', $html, 'Bootstrap badge classes.');
        self::assertStringContainsString('btn btn-sm btn-outline-primary', $html, 'Bootstrap button classes.');
        self::assertStringContainsString('form-control form-control-sm', $html, 'Bootstrap form-control.');
        self::assertStringContainsString('form-select form-select-sm', $html, 'Bootstrap form-select.');
    }

    public function test_dark_mode_setting_drives_wrapper_and_data_bs_theme(): void
    {
        $this->actingAsUser();

        $on = $this->withConfig(['ui.dark_mode' => 'on'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="on"', $on);
        self::assertStringContainsString('data-bs-theme="dark"', $on, 'Standalone <html> carries data-bs-theme=dark.');
        self::assertStringNotContainsString('data-at-toggle', $on, 'No toggle when mode is static.');

        $off = $this->withConfig(['ui.dark_mode' => 'off'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="off"', $off);
        self::assertStringContainsString('data-bs-theme="light"', $off, 'Off means light.');
        self::assertStringNotContainsString('data-at-toggle', $off);

        $auto = $this->withConfig(['ui.dark_mode' => 'auto'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="auto"', $auto);
        self::assertStringContainsString('aria-label="Toggle dark mode"', $auto);
        self::assertStringContainsString('audit-trail:dark-mode', $auto, 'Namespaced storage key.');
        self::assertStringNotContainsString("'audit-dark'", $auto, 'Prototype global key never ships.');
    }

    public function test_embedded_layout_bootstrap_wrapper_holds(): void
    {
        $this->actingAsUser();
        $this->app['view']->getFinder()->prependLocation(__DIR__ . '/../Fixtures/views');
        config(['audit-trail.ui.layout' => 'host.layout']);
        $this->app->forgetInstance(AuditConfig::class);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        self::assertStringContainsString('class="host-body"', $html, 'Host layout wraps the region.');
        self::assertStringNotContainsString('noindex', $html, 'Package owns no <head> in embedded mode.');
        self::assertStringNotContainsString('documentElement', $html, 'Host <html> never stamped.');
        self::assertStringContainsString('data-at-theme="bootstrap"', $html, 'Wrapper contract holds in embedded mode.');
        self::assertSame(1, substr_count($html, 'audit-trail-base.css'), 'CSS linked once inside region.');
    }

    // ------------------------------------------------------------------
    // Columns in Bootstrap table and mobile cards
    // ------------------------------------------------------------------

    public function test_list_renders_every_dp1_column_in_the_bootstrap_table(): void
    {
        $user = $this->actingAsUser();
        $this->seedAudit(['user_id' => $user->id, 'user_name' => $user->name, 'user_email' => $user->email]);

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        $head = $this->thead($html);

        foreach (['ID', 'Date', 'User', 'Action', 'Model', 'Record', 'Changed fields', 'IP Address', 'URL', 'Actions'] as $column) {
            self::assertStringContainsString($column, $head, "column '{$column}' missing from Bootstrap table head.");
        }

        self::assertStringContainsString('<caption', $html, 'Table names itself.');
        self::assertStringContainsString('<th scope="col"', $head);
        self::assertStringContainsString('<th scope="row"', $html, 'Record id is a row header.');
        // Desktop table visible from md up: Bootstrap utility d-none d-md-block.
        self::assertStringContainsString('d-none d-md-block', $html);
    }

    public function test_list_renders_mobile_cards_with_bootstrap_card_classes(): void
    {
        $user = $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'changed_fields' => ['title', 'body', 'status', 'author'],
        ]);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Mobile cards: d-md-none (hidden at md+), using Bootstrap card.
        self::assertStringContainsString('<ul class="at-cards d-md-none', $html);
        self::assertStringContainsString('at-card card mb-3', $html, 'Bootstrap card on each mobile item.');
        self::assertStringContainsString('card-body', $html);
        self::assertStringContainsString('at-card-label', $html);
        self::assertStringContainsString('+1 more', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
        self::assertStringContainsString($this->route('diff', $audit->id), $html);
    }

    public function test_event_badge_carries_text_and_marker_not_color_only(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['event' => 'created']);
        $this->seedAudit(['event' => 'deleted']);
        $this->seedAudit(['event' => 'custom.action']);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        self::assertStringContainsString('at-badge badge at-badge-created', $html);
        self::assertStringContainsString('at-badge badge at-badge-deleted', $html);
        self::assertStringContainsString('at-badge badge at-badge-neutral', $html);
        self::assertStringContainsString('at-badge-dot', $html);
        // Color is never the only signal.
        self::assertMatchesRegularExpression('/<span class="at-badge badge at-badge-created">.*?\bCreated\b/s', $html);
        // Custom event is data, not a UI string.
        self::assertStringContainsString('custom.action', $html);
    }

    // ------------------------------------------------------------------
    // Search, filters, sorting, pagination, counts, empty state
    // ------------------------------------------------------------------

    public function test_filter_controls_render_from_the_query_schema(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        foreach (AuditLogQuery::FILTER_KEYS as $key) {
            $element = $key === 'events' ? 'name="events[]"' : 'name="' . $key . '"';
            self::assertStringContainsString($element, $html, "schema filter '{$key}' has no control.");
            self::assertStringContainsString('at-input-' . $key, $html, "filter '{$key}' has no label target.");
        }

        self::assertStringContainsString('name="search"', $html);
        self::assertStringContainsString('name="sort"', $html);
        // Owner decision 2026-12-12 ("without get method"): filters POST to
        // the session-state apply route (PRG to the clean index URL); the
        // Apply submit button keeps the flow working with JS disabled.
        self::assertStringContainsString('<form method="post" action="http://localhost/audit-trail/filters" class="at-toolbar-form', $html, 'Filters work with JS disabled.');
        self::assertStringContainsString('name="_token"', $html, 'The POST form carries the CSRF token.');
        self::assertStringContainsString('aria-label="Filter audit log entries"', $html);
    }

    public function test_active_filters_sort_and_per_page_echo_back(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice', 'ip_address' => '203.0.113.7', 'changed_fields' => ['title']]);
        $this->seedAudit(['user_name' => 'Bob', 'ip_address' => '198.51.100.4']);

        $html = $this->get('/audit-trail?' . http_build_query([
            'search' => 'Alice',
            'events' => ['updated'],
            'ip' => '203.0.113',
            'sort' => 'user',
            'per_page' => '10',
        ]))->assertOk()->getContent();

        self::assertStringContainsString('value="Alice"', $html);
        self::assertStringContainsString('value="203.0.113"', $html);
        self::assertStringContainsString('<option value="user" selected>', $html);
        self::assertStringContainsString('name="events[]" value="updated"', $html);
        self::assertStringContainsString('Alice', $html);
        self::assertStringNotContainsString('Bob', $html, 'narrowing happened server-side.');
        self::assertStringContainsString('aria-sort="ascending"', $this->thead($html));
    }

    public function test_pagination_uses_bootstrap_pagination_component(): void
    {
        $this->actingAsUser();

        for ($index = 1; $index <= 3; $index++) {
            $this->seedAudit(['url' => '/post/' . $index]);
        }

        $html = $this->get('/audit-trail?search=post&per_page=2')->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 2 of 3 entries', $html);
        // Bootstrap pagination classes
        self::assertStringContainsString('class="pagination pagination-sm', $html);
        self::assertStringContainsString('page-item', $html);
        self::assertStringContainsString('page-link', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('rel="next"', $html);
        // withQueryString(): pager link carries active params.
        self::assertMatchesRegularExpression('/href="[^"]*search=post[^"]*page=2/', $html);
    }

    public function test_empty_state_is_server_driven_with_bootstrap_classes(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail?search=nothing-matches-this')->assertOk()->getContent();

        self::assertStringContainsString('No records found', $html);
        self::assertStringContainsString('Try adjusting your search or filters.', $html);
        self::assertStringContainsString('at-empty card-body', $html, 'Bootstrap card class on empty state.');
        self::assertStringNotContainsString('<table class="at-list', $html);
    }

    // ------------------------------------------------------------------
    // Detail and diff content
    // ------------------------------------------------------------------

    public function test_detail_page_shows_all_dp2_regions(): void
    {
        $user = $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'ip_address' => '203.0.113.9',
            'url' => '/articles/7',
            'method' => 'PUT',
            'user_agent' => 'BootstrapAgent/1.0',
            'request_id' => 'req-bs-456',
            'guard' => 'web',
            'source' => 'http',
            'metadata' => ['queue' => 'default'],
        ]);

        $html = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();

        foreach (['Event summary', 'User information', 'Request information', 'Values', 'Diff', 'Metadata', 'Raw JSON', 'View JSON'] as $region) {
            self::assertStringContainsString($region, $html, "region '{$region}' missing.");
        }

        // Bootstrap card classes on detail panels.
        self::assertStringContainsString('at-panel card', $html, 'Bootstrap card on detail panels.');
        self::assertStringContainsString('card-header', $html);
        self::assertStringContainsString('card-body', $html);

        // field values.
        self::assertStringContainsString($user->name, $html);
        self::assertStringContainsString('203.0.113.9', $html);
        self::assertStringContainsString('/articles/7', $html);
        self::assertStringContainsString('PUT', $html);
        self::assertStringContainsString('BootstrapAgent/1.0', $html);
        self::assertStringContainsString('req-bs-456', $html);

        // Old/new values, changed keys highlighted.
        self::assertStringContainsString('old-title', $html);
        self::assertStringContainsString('Alpha', $html);
        self::assertStringContainsString('at-value-changed', $html);

        // Diff component.
        self::assertStringContainsString('<table class="at-diff"', $html);
    }

    public function test_diff_page_stands_alone_with_context(): void
    {
        $user = $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'ip_address' => '203.0.113.10',
            'url' => '/articles/7',
            'method' => 'PUT',
            'old_values' => ['title' => 'old-title', 'body' => 'gone'],
            'new_values' => ['title' => 'Alpha', 'body' => null],
            'changed_fields' => ['title', 'body'],
        ]);

        $html = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();

        self::assertStringContainsString('Event summary', $html);
        self::assertStringContainsString($user->name, $html);
        self::assertStringContainsString('203.0.113.10', $html);
        self::assertStringContainsString('Changed fields', $html);
        self::assertStringContainsString('<table class="at-diff"', $html);
        self::assertStringContainsString('Back to audit log', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
        self::assertStringContainsString('<details class="at-json">', $html);
    }

    public function test_diff_page_empty_case(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit([
            'event' => 'created',
            'old_values' => [],
            'new_values' => [],
            'changed_fields' => [],
        ]);

        $html = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();

        self::assertStringContainsString('No records found', $html);
        self::assertStringNotContainsString('<th scope="col">Field</th>', $html);
    }

    // ------------------------------------------------------------------
    // Offcanvas drawer, keyboard accessibility, direct diff route
    // ------------------------------------------------------------------

    public function test_offcanvas_drawer_markup_is_present_and_accessible(): void
    {
        $this->actingAsUser();
        $this->seedAudit();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Offcanvas shell with correct ARIA and Bootstrap classes.
        self::assertStringContainsString('class="offcanvas offcanvas-end at-drawer"', $html, 'Offcanvas markup present.');
        self::assertStringContainsString('tabindex="-1"', $html, 'Drawer is focusable for keyboard trap.');
        self::assertStringContainsString('aria-labelledby="at-drawer-title"', $html);
        self::assertStringContainsString('aria-hidden="true"', $html, 'Invisible until activated.');
        // Close button has accessible label.
        self::assertStringContainsString('data-at-drawer-close', $html);
        self::assertStringContainsString('aria-label="Close"', $html);
        // Drawer triggers carry data attribute and real href (progressive enhancement).
        self::assertStringContainsString('data-at-drawer="true"', $html);
    }

    public function test_direct_diff_route_is_a_full_page(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        // Without JS, clicking the link navigates to the full diff page.
        $html = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();

        self::assertStringContainsString('<!doctype html>', $html, 'Direct diff is a complete document.');
        self::assertStringContainsString('data-at-theme="bootstrap"', $html);
        self::assertStringContainsString('<table class="at-diff"', $html);
    }

    public function test_every_control_is_native_labelled_and_keyboard_reachable(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();
        $this->seedAudit();

        $list = $this->get('/audit-trail?per_page=1')->assertOk()->getContent();

        // No click-handler substitution, no ARIA widget where native works.
        self::assertStringNotContainsString('onclick', $list);
        self::assertStringNotContainsString('role="button"', $list);
        self::assertStringNotContainsString('tabindex="0"', $list, 'Native controls need no tabindex.');
        self::assertStringContainsString('<label class="at-label form-label" for="at-input-search">', $list);
        self::assertStringContainsString('aria-label="Pagination"', $list);

        $detail = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();
        $diff = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();

        foreach (['detail' => $detail, 'diff' => $diff] as $label => $page) {
            self::assertStringNotContainsString('onclick', $page, "{$label} carries a click-handler.");
            self::assertStringNotContainsString('role="button"', $page, "{$label} ARIA widget substitution.");
            self::assertStringContainsString('<a ', $page, "{$label} navigation uses real links.");
        }

        self::assertStringContainsString('<summary', $detail, 'expander is keyboard-operable without JS.');
    }

    // ------------------------------------------------------------------
    // No prototype payload, no inert controls, no CDN, no leaked secrets
    // ------------------------------------------------------------------

    public function test_no_prototype_demo_records_or_inert_actions_appear(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $index = $this->get('/audit-trail')->assertOk()->getContent();
        $detail = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();
        $diff = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();
        $html = $index . $detail . $diff;

        // ui/ui-boostrap.html sample records must never surface.
        foreach (['John Doe', 'Sara Khan', 'Queue Worker', 'admin@example.com', 'sara@hashox.io', 'iPhone 15', 'iPhone 16', '1042', '1041', '1040'] as $demo) {
            self::assertStringNotContainsString($demo, $html, "prototype demo record '{$demo}' shipped.");
        }

        // supersedes the v1.0 "no Export anywhere" guard: the list
        // page's export control is the real, permission-gated feature
        // (asserted in tests/Feature/ExportDashboardTest), never
        // an inert prototype button. Restore/rollback ship the same way — a
        // real control behind `restore.enabled`, which is OFF here, so no
        // label reaches the page and the detail/diff pages carry neither
        // (the enabled behavior is the section below).
        self::assertStringNotContainsString('Restore', $html);
        self::assertStringNotContainsString('Rollback', $html);
        self::assertStringNotContainsString('Export', $detail);
        self::assertStringNotContainsString('Export', $diff);
        self::assertStringContainsString('data-at-export="form"', $index, 'The real export control replaced the prototype button.');
        self::assertStringNotContainsString('fa-solid', $index, 'No FontAwesome icon ships with the control.');
        self::assertStringNotContainsString('onclick', $index);
    }

    public function test_no_cdn_or_framework_js_dependency(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $html = $this->get('/audit-trail')->assertOk()->getContent()
            . $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();

        foreach (['//cdn.', 'https://cdn', 'unpkg.com', 'jsdelivr', 'googleapis', 'fontawesome', 'bootstrap.bundle'] as $external) {
            self::assertStringNotContainsString($external, $html, "no '{$external}' dependency.");
        }
    }

    public function test_hidden_and_excluded_values_never_reach_a_page(): void
    {
        $this->actingAsUser();

        $audit = $this->seedAudit([
            'old_values' => ['title' => 'old-title', 'password' => 'legacy-secret-value', 'api_token' => 'tok-secret-value'],
            'new_values' => ['title' => 'Alpha', 'password' => 'new-secret-value', 'api_token' => 'tok-new-value'],
            'changed_fields' => ['title', 'password', 'api_token'],
            'metadata' => ['remember_token' => 'rt-value'],
        ]);

        foreach (['/audit-trail', '/audit-trail/' . $audit->id, '/audit-trail/' . $audit->id . '/diff'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            foreach (['legacy-secret-value', 'new-secret-value', 'tok-secret-value', 'tok-new-value', 'rt-value'] as $secret) {
                self::assertStringNotContainsString($secret, $html, "value leaked through {$url}.");
            }

            self::assertStringNotContainsString('>password<', $html, "hidden field name leaked through {$url}.");
        }

        // Visible values still render on detail/diff.
        foreach (['/audit-trail/' . $audit->id, '/audit-trail/' . $audit->id . '/diff'] as $url) {
            self::assertStringContainsString('Alpha', (string) $this->get($url)->assertOk()->getContent());
        }
    }

    public function test_html_payloads_are_escaped_in_every_sink(): void
    {
        $this->actingAsUser();

        $payload = '<script>alert("xss")</script>';
        $audit = $this->seedAudit([
            'user_name' => $payload,
            'url' => '/search?q=' . $payload,
            'old_values' => ['title' => $payload],
            'new_values' => ['title' => $payload],
            'changed_fields' => ['title'],
            'metadata' => ['note' => $payload],
        ]);

        foreach (['/audit-trail', '/audit-trail/' . $audit->id, '/audit-trail/' . $audit->id . '/diff'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            self::assertStringNotContainsString('<script>alert', $html, "live script tag reached {$url}.");
            self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        }
    }

    public function test_validation_feedback_renders_as_alert(): void
    {
        $this->actingAsUser();

        $bag = new ViewErrorBag();
        $bag->put('default', new MessageBag(['ip' => 'The ip field may not be greater than 45 characters.']));
        $this->app['view']->share('errors', $bag);

        $html = $this->renderIndex()->render();

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('alert alert-danger', $html, 'Bootstrap alert class.');
        self::assertStringContainsString('The ip field may not be greater than 45 characters.', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
    }

    public function test_bootstrap_theme_resolves_not_falls_back(): void
    {
        $this->actingAsUser();

        // ui.theme=bootstrap must now render bootstrap, not degrade to tailwind.
        $html = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $html, 'Bootstrap theme must NOT fallback to tailwind.');

        // auto still resolves to tailwind (no marker detection in test).
        $auto = $this->withConfig(['ui.theme' => 'auto'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $auto, 'auto fallback stays tailwind.');
    }

    /**
     * The Bootstrap theme renders the same per-visitor filter transport as the
     * Tailwind theme (owner decision 2026-12-12, the theming decision's addendum item 5): a
     * guest under the read-only floor cannot POST — every
     * non-safe method is one generic 403 — so it gets the GET form back with
     * its arrival parameters carried and its Clear control as a link. This
     * guard exists because the Tailwind test alone would leave the Bootstrap
     * `@else` branch unexercised.
     */
    public function test_read_only_guest_gets_the_get_filter_form_in_bootstrap_too(): void
    {
        $this->withConfig(['ui.theme' => 'bootstrap']);
        $this->bootGuestRoutes();
        $this->asGuest();
        $this->seedAudit(['user_name' => 'Alice']);

        $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get('/audit-trail?access_token=guest-token-secret')
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('<form method="get" action="http://localhost/audit-trail" class="at-toolbar-form', $html);
        self::assertStringNotContainsString('name="_token"', $html, 'a GET form needs no CSRF token.');
        self::assertStringContainsString('<input type="hidden" name="access_token" value="guest-token-secret">', $html);
        self::assertStringNotContainsString('name="at_action" value="clear"', $html, 'the guest Clear control is a link, not a submit.');
        self::assertStringContainsString('href="http://localhost/audit-trail?access_token=guest-token-secret"', $html, 'the Clear link keeps the guest authorized.');
    }

    // ------------------------------------------------------------------
    // Row-level rollback affordance (owner decision 2026-12-12, "please add
    // rollback option button(do not use create or if delete is not soft
    // delete no need)") — the Bootstrap list offers the same control, on the
    // same eligibility, as the Tailwind one.
    // ------------------------------------------------------------------

    public function test_the_list_offers_rollback_only_for_rows_that_can_be_rolled_back(): void
    {
        $this->bootRestoreRoutes();
        $this->actingAsUser();

        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        $deleted = $this->entryFor($note, 'deleted');
        $created = $this->entryFor($note, 'created');
        self::assertNotNull($deleted, 'Precondition: the soft delete is captured.');
        self::assertNotNull($created, 'Precondition: the create is captured.');

        $hardDeleted = $this->seedAudit(['event' => 'deleted', 'old_values' => ['title' => 'Alpha'], 'new_values' => []]);
        $vanished = $this->seedAudit();

        // A live, still-applied update: an int-keyed subject holding a row at the
        // entry's post-change baseline, so the list offers it as an undo (owner
        // decision 2026-12-12, "Undo = revert to previous values").
        $undoable = $this->makeArticle(['title' => 'Gamma']);
        $undoEntry = $this->seedAudit([
            'auditable_type' => Article::class,
            'auditable_id' => (string) $undoable->id,
            'old_values' => ['title' => 'Beta'],
            'new_values' => ['title' => 'Gamma'],
            'changed_fields' => ['title'],
        ]);

        // An update whose row no longer holds the captured post-change baseline
        // (never applied, or already undone): nothing to revert honestly, so the
        // probe shares the write path's undoBaselineMismatch() and stays silent.
        $stale = $this->makeArticle(['title' => 'Beta']);
        $staleEntry = $this->seedAudit([
            'auditable_type' => Article::class,
            'auditable_id' => (string) $stale->id,
            'old_values' => ['title' => 'Alpha'],
            'new_values' => ['title' => 'Gamma'],
            'changed_fields' => ['title'],
        ]);

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        $href = $this->route('show', $deleted->id) . '#at-restore';

        // Two offered entries (soft delete + live undo), each rendered in the
        // desktop table row and the d-md-none mobile card, never disagreeing.
        self::assertSame(4, substr_count($html, 'data-at-rollback="true"'), 'The soft delete and the live undo carry the control, in both breakpoints.');
        self::assertStringContainsString('<a class="at-link btn btn-sm btn-outline-danger py-0 px-2" href="' . $href . '" data-at-rollback="true">', $html, 'The table row control is a plain link, never a drawer trigger.');
        self::assertStringContainsString('<a class="at-btn at-btn-ghost btn btn-sm btn-outline-danger w-100" href="' . $href . '" data-at-rollback="true">', $html, 'The mobile card mirrors it.');
        self::assertSame(2, substr_count($html, $this->route('show', $undoEntry->id) . '#at-restore'), 'The undo links to the detail page rollback panel in both breakpoints.');
        self::assertStringNotContainsString('data-at-drawer="true" data-at-rollback', $html, 'The rollback panel needs the real page: typed confirm phrase, POST and redirect.');

        self::assertStringNotContainsString($this->route('show', $created->id) . '#at-restore', $html, 'Owner: "do not use create" — a creation has no prior state.');
        self::assertStringNotContainsString($this->route('show', $staleEntry->id) . '#at-restore', $html, 'An update the row has moved past is never offered a doomed undo.');
        self::assertStringNotContainsString($this->route('show', $hardDeleted->id) . '#at-restore', $html, 'Owner: "if delete is not soft delete no need".');
        self::assertStringNotContainsString($this->route('show', $vanished->id) . '#at-restore', $html, 'A subject row that is gone is never offered a doomed rollback.');

        self::assertStringContainsString('Rollback', $html);
    }

    public function test_no_rollback_control_ships_while_restore_is_disabled(): void
    {
        $this->actingAsUser();
        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        self::assertNotNull($this->entryFor($note, 'deleted'));

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // The opt-in switch is decided at boot, so a default install
        // has neither the route nor the affordance.
        self::assertStringNotContainsString('data-at-rollback', $html);
        self::assertStringNotContainsString('#at-restore', $html);
        self::assertFalse($this->app['router']->getRoutes()->hasNamedRoute('audit-trail.restore'));
    }

    public function test_a_read_only_guest_never_sees_the_rollback_control(): void
    {
        $this->bootGuestRoutes();
        $this->bootRestoreRoutes();
        $this->actingAsUser();

        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        self::assertNotNull($this->entryFor($note, 'deleted'));

        $this->asGuest();
        $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get('/audit-trail?access_token=guest-token-secret')
            ->assertOk()
            ->getContent();

        // `restore` is destructive, so the guest floor denies it
        // and the list offers nothing a guest could not use.
        self::assertStringNotContainsString('data-at-rollback', $html);
        self::assertStringNotContainsString('#at-restore', $html);
        self::assertStringContainsString('View details', $html, 'The read-only detail action still ships.');
    }

    public function test_a_denied_restore_ability_hides_the_rollback_control(): void
    {
        $this->bootRestoreRoutes();
        Gate::define('audit-trail.restore', static fn (): bool => false);
        $this->actingAsUser();

        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        self::assertNotNull($this->entryFor($note, 'deleted'));

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // The same AuditGate seam the POST route middleware enforces
        // decides whether the control is offered at all.
        self::assertStringNotContainsString('data-at-rollback', $html);
        self::assertStringNotContainsString('#at-restore', $html);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Turn the opt-in on and re-register the package routes, so the
     * conditional `audit-trail.restore` route exists exactly as a host's real
     * `route:cache` would produce it (reboot pattern).
     */
    private function bootRestoreRoutes(): void
    {
        $this->withConfig(['restore.enabled' => true]);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
        $this->app->forgetInstance(AuditGate::class);
    }

    /**
     * The audit entry the fixture model's own lifecycle produced (a genuine
     * capture, never a seeded row — availability is decided from real state).
     */
    private function entryFor(Model $subject, string $event): ?Audit
    {
        return Audit::query()
            ->where('event', $event)
            ->where('auditable_type', $subject::class)
            ->where('auditable_id', (string) $subject->getKey())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Open the guest relaxation pair and re-register the package routes, so the
     * pair is decided at boot exactly as a host's real `route:cache`
     * would (reboot pattern; `dashboard.middleware` drops `auth` on its
     * own through AuditConfig::routeMiddleware()).
     */
    private function bootGuestRoutes(): void
    {
        $this->withConfig([
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['198.51.100.7'],
            'dashboard.guest_access_token' => 'guest-token-secret',
            'dashboard.read_only_for_guest' => true,
        ]);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
        $this->app->forgetInstance(AuditGate::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function withConfig(array $overrides): self
    {
        foreach ($overrides as $key => $value) {
            config(['audit-trail.' . $key => $value]);
        }

        $this->app->forgetInstance(AuditConfig::class);

        return $this;
    }

    private function renderIndex(): \Illuminate\Contracts\View\View
    {
        $paginator = (new AuditLogQuery())->paginate(25);

        return view('audit-trail::bootstrap.index', [
            'title' => 'Audit Log',
            'paginator' => $paginator,
            'schema' => AuditLogQuery::schema(),
            'filters' => ['ip' => '203.0.113.1'],
            'sort' => 'newest',
            'perPage' => 25,
            'theme' => 'bootstrap',
            'darkMode' => 'auto',
            'hostLayout' => null,
            'query' => [],
        ]);
    }

    private function route(string $name, int|string $id): string
    {
        return $name === 'index'
            ? route('audit-trail.index')
            : route('audit-trail.' . $name, ['audit' => $id]);
    }

    private function thead(string $html): string
    {
        $start = strpos($html, '<thead>');
        self::assertNotFalse($start, 'the list table must render a <thead>');
        $end = strpos($html, '</thead>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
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
