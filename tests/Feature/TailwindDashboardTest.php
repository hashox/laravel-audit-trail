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
 * Tests the Tailwind list, detail and diff dashboard.
 *
 * The shipped theme renders the agreed palette tokens through the
 * wrapper contract and honors `ui.dark_mode` = auto|on|off as the theming
 * decision settles it, using the package's own namespaced storage key.
 * Desktop table AND mobile cards carry every column and both
 * quick actions.
 * Search, filters, sorting, pagination, result counts and the empty
 * state are driven by the server-side seam, never by the
 * prototype's client-side sample data.
 * Detail and diff show event, user, request, values, changed fields
 * and the optional raw JSON.
 * Every interactive piece is a native, keyboard-operable control with
 * a label, and the direct diff route is a real page; the
 * optional-JS drawer is deferred, following the theming
 * decision, so no overlay markup ships at all.
 * No prototype demo record and no inert Export/Restore control appears
 * (the theming decision), and no hidden or excluded value can reach
 * the page.
 *
 * Browser-level scenarios in the QA note (375/768/1440 px, keyboard-only
 * navigation in a Tailwind-only host) are not automatable here; the markup
 * contract they depend on — both breakpoints present, 768px CSS switch,
 * native controls, no hover-only affordance, no CDN dependency — is asserted
 * below, and the manual pass is reported as not-run in the handoff.
 */
final class TailwindDashboardTest extends TestCase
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

    // ------------------------------------------------------------------
    // Theme, wrapper contract, dark mode, asset delivery
    // ------------------------------------------------------------------

    public function test_index_renders_a_standalone_document_on_the_wrapper_contract(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        self::assertStringContainsString('<!doctype html>', $html, 'Standalone owns its document.');
        self::assertStringContainsString('<div class="audit-trail-root', $html);
        self::assertStringContainsString('id="audit-trail"', $html);
        self::assertStringContainsString('data-at-theme="tailwind"', $html);
        self::assertStringContainsString('data-at-dark="auto"', $html, 'ui.dark_mode default is auto.');
        self::assertStringContainsString('<meta name="viewport" content="width=device-width', $html);
        self::assertStringContainsString('noindex', $html, 'An audit log must never be crawled.');
        // One base stylesheet, served from the package (ui.assets = auto).
        self::assertSame(1, substr_count($html, 'audit-trail-base.css'), 'The mandatory CSS is linked exactly once.');
        self::assertStringContainsString('/audit-trail/assets/audit-trail-base.css', $html);
    }

    public function test_dark_mode_setting_drives_the_wrapper_and_the_toggle(): void
    {
        $this->actingAsUser();

        $on = $this->withConfig(['ui.dark_mode' => 'on'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="on"', $on);
        // Owner decision 2026-12-12: prototype-parity wrapper — the surface
        // classes live on <body>, the root div only carries the contract
        // hooks and the server-rendered `dark` class (the theming decision's addendum).
        self::assertStringContainsString('<div class="audit-trail-root dark"', $on);
        self::assertStringContainsString('<html lang="en" class="dark">', $on, '`on` is server-rendered.');
        self::assertStringNotContainsString('data-at-toggle', $on, 'Nothing to resolve, so no toggle ships.');

        $off = $this->withConfig(['ui.dark_mode' => 'off'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="off"', $off);
        self::assertStringNotContainsString('data-at-toggle', $off);

        $auto = $this->withConfig(['ui.dark_mode' => 'auto'])->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('data-at-dark="auto"', $auto);
        self::assertStringContainsString('aria-label="Toggle dark mode"', $auto);
        self::assertStringContainsString('hidden', $auto, 'Progressive enhancement: unhidden only by the resolver.');
        // The theming decision: namespaced key only — the prototype's global key never ships.
        self::assertStringContainsString("localStorage.getItem('audit-trail:dark-mode')", $auto);
        self::assertStringNotContainsString("'audit-dark'", $auto);
    }

    public function test_theme_and_layout_fallbacks_never_blank_the_page(): void
    {
        $this->actingAsUser();

        // The theming decision's rule 5: custom/nonsense without views degrade to the
        // shipped Tailwind theme instead of throwing a MissingViewException.
        // (bootstrap now has its own views, tested separately.)
        foreach (['custom', 'nonsense'] as $theme) {
            $html = $this->withConfig(['ui.theme' => $theme, 'ui.custom_view_namespace' => 'my-audit-ui'])
                ->get('/audit-trail')
                ->assertOk()
                ->getContent();

            self::assertStringContainsString('data-at-theme="tailwind"', $html, "ui.theme={$theme} must degrade to tailwind.");
        }
    }

    public function test_tailwind_theme_ignores_ui_layout_and_always_renders_standalone(): void
    {
        $this->actingAsUser();
        $this->app['view']->getFinder()->prependLocation(__DIR__ . '/../Fixtures/views');
        config(['audit-trail.ui.layout' => 'host.layout']);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Owner decision 2026-12-12 (the theming decision's addendum): embedded mode is
        // retired for the Tailwind theme — ui.layout is ignored so a host
        // layout (and its CSS pipeline) can never touch the dashboard.
        self::assertStringNotContainsString('class="host-body"', $html, 'ui.layout no longer embeds the Tailwind theme.');
        self::assertStringContainsString('<!doctype html>', $html, 'The package still owns the whole document.');
        self::assertStringContainsString('noindex', $html);
        self::assertStringContainsString('data-at-theme="tailwind"', $html, 'The wrapper contract holds in every mode.');
        self::assertSame(1, substr_count($html, 'audit-trail-base.css'), 'The head links the package CSS once.');
    }

    public function test_asset_route_serves_only_whitelisted_package_css(): void
    {
        // The asset route sits outside the dashboard auth stack on purpose: a
        // guest-allowed install must still be able to load its stylesheet.
        $response = $this->get('/audit-trail/assets/audit-trail-base.css')->assertOk();

        self::assertStringStartsWith('text/css', $response->headers->get('Content-Type', ''));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertNotNull($response->headers->get('ETag'));
        self::assertStringContainsString('.audit-trail-root', $response->getContent());
        self::assertStringContainsString('--at-accent: #FF9601', $response->getContent(), 'the theming decision tokens ship with the package.');

        // Not a directory traversal, not another file type, not a missing file.
        $this->get('/audit-trail/assets/composer.json')->assertNotFound();
        $this->get('/audit-trail/assets/nope.css')->assertNotFound();
        $this->get('/audit-trail/assets/%2e%2e%2fcomposer%2ejson')->assertNotFound();
    }

    public function test_published_asset_source_wins_over_the_package_route(): void
    {
        $this->actingAsUser();
        config(['audit-trail.ui.assets' => 'published']);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        self::assertStringContainsString('http://localhost/vendor/audit-trail/audit-trail-base.css', $html, 'theming.md : hosts may serve the published copy.');
        self::assertStringNotContainsString('/audit-trail/assets/', $html);
    }

    public function test_base_css_carries_the_tokens_and_the_768px_switch_itself(): void
    {
        // Runnable substitute for the 375/768/1440 px browser pass
        // (the theming decision): the responsive switch and the palette live in
        // the package stylesheet, so no host Tailwind build (and therefore no
        // content-scanning of package classes) is required for the dashboard
        // to be correct at any width, and no host CSP/CDN is involved.
        $css = $this->get('/audit-trail/assets/audit-trail-base.css')->assertOk()->getContent();

        // Agreed palette + dark palette tokens (the theming decision).
        self::assertStringContainsString('--at-accent: #FF9601', $css);
        self::assertStringContainsString('--at-ink: #31383E', $css);
        self::assertStringContainsString('@media (prefers-color-scheme: dark)', $css, 'auto mode follows the OS.');
        self::assertStringContainsString('color-scheme: dark', $css);

        // Mobile-first: cards only below md, table only from md up.
        self::assertMatchesRegularExpression('/\.audit-trail-root \.at-table-wrap \{\s*display: none;/s', $css);
        self::assertMatchesRegularExpression('/\.audit-trail-root \.at-cards \{\s*display: block;/s', $css);
        self::assertMatchesRegularExpression('/@media \(min-width: 768px\) \{.*?\.at-table-wrap \{\s*display: block;.*?\.at-cards \{\s*display: none;/s', $css);

        // Keyboard and motion floor.
        self::assertStringContainsString('.audit-trail-root :focus-visible', $css, 'Keyboard focus must be visible without a host build.');
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);

        // Dark mode is driven by the wrapper attribute, never by a global
        // selector: the theming decision keeps the package from restyling the
        // host document.
        self::assertStringContainsString('.audit-trail-root[data-at-dark="on"] {', $css);
        self::assertStringContainsString('.audit-trail-root[data-at-dark="auto"] {', $css);
        self::assertDoesNotMatchRegularExpression('/(^|\n)\s*(html\.)?\.dark[\s,{]/', $css, 'No document-global dark selector.');
        self::assertStringNotContainsString('@import', $css, 'No external stylesheet is pulled in.');
    }

    // ------------------------------------------------------------------
    // Columns in table and card form
    // ------------------------------------------------------------------

    public function test_list_renders_every_dp1_column_in_the_desktop_table(): void
    {
        $user = $this->actingAsUser();
        $this->seedAudit(['user_id' => $user->id, 'user_name' => $user->name, 'user_email' => $user->email]);

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        $head = $this->thead($html);

        // as owner-amended (2026-12-12 v2, prototype parity; recorded
        // HERE because the documented contract is frozen): the desktop table follows the
        // ui/ui-tailwind.html column set verbatim. Grouped/stacked columns
        // still carry every datum (model+record, source+IP,
        // relative+absolute time); the audit-row ID and request URL ride the
        // detail page, which every row links to.
        foreach (['Actor', 'Event', 'Model', 'Changed fields', 'Source &amp; IP', 'When'] as $column) {
            self::assertStringContainsString($column, $head, "column '{$column}' is missing from the table head.");
        }

        self::assertStringContainsString('<caption', $html, 'The table names itself.');
        self::assertStringContainsString('<th scope="col"', $head);
        self::assertStringContainsString('<th scope="row"', $html, 'The actor is a row header, not data.');
        self::assertStringContainsString('at-mono font-normal', $html, 'Record ids stay mono-quiet inside the model cell.');
    }

    public function test_list_renders_the_mobile_card_variant_with_the_same_data(): void
    {
        $user = $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'changed_fields' => ['title', 'body', 'status', 'author'],
        ]);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Both variants are in the DOM and CSS switches them at 768px
        // (prototype md: utilities). The card is the prototype's mobile card.
        self::assertStringContainsString('<div class="hidden md:block">', $html);
        self::assertStringContainsString('<ul class="md:hidden', $html);
        self::assertStringContainsString('class="label"', $html);
        self::assertStringContainsString('grid grid-cols-2', $html);

        // (re-amended, owner 2026-12-12 v2): the card carries the
        // prototype's datum set — actor+email, event, model+record, when,
        // source+IP, changed fields. The audit-row ID and URL ride the
        // detail page the card links to (no datum is lost).
        foreach (['Model', 'When', 'Source &amp; IP', 'Changed fields'] as $label) {
            self::assertStringContainsString($label . '</dt>', $html, "datum '{$label}' is missing from the card variant.");
        }
        self::assertStringContainsString('#' . $audit->auditable_id . '</span>', $html, 'The card shows model + record id like the prototype.');

        // Overflow chips: three visible changed fields + a counted "+N more".
        self::assertStringContainsString('+1 more', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
        self::assertSame(2, substr_count($html, 'View details'), 'Table and card each offer the detail action.');
    }

    public function test_event_badge_carries_text_and_marker_not_color_only(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['event' => 'created']);
        $this->seedAudit(['event' => 'restored']);
        $this->seedAudit(['event' => 'payment.failed']);

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Prototype eventStyle() map verbatim (owner 2026-12-12): hue
        // utilities + dot + translated text.
        self::assertStringContainsString('bg-emerald-50 text-emerald-600', $html);
        self::assertStringContainsString('bg-sky-50 text-sky-600', $html);
        self::assertStringContainsString('bg-gray-100 text-gray-600 dark:bg-night-elev dark:text-gray-300', $html);
        self::assertStringContainsString('w-1.5 h-1.5 rounded-full', $html, 'The prototype dot marker ships.');
        // Color is never the only signal: each badge carries translated text next
        // to its decorative dot.
        self::assertMatchesRegularExpression('/bg-emerald-50 text-emerald-600.*?\bCreated\b/s', $html);
        self::assertMatchesRegularExpression('/bg-sky-50 text-sky-600.*?\bRestored\b/s', $html);
        // A custom event name is data and renders as stored.
        self::assertStringContainsString('payment.failed', $html);
    }

    // ------------------------------------------------------------------
    // Search, filters, sorting, pagination, counts, empty state
    // ------------------------------------------------------------------

    public function test_filter_controls_are_rendered_from_the_query_schema(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // Every filter key from AuditLogQuery::schema has a control,
        // labeled and addressable — no theme-side re-encoding.
        foreach (AuditLogQuery::FILTER_KEYS as $key) {
            $element = $key === 'events' ? 'name="events[]"' : 'name="' . $key . '"';
            self::assertStringContainsString($element, $html, "schema filter '{$key}' has no control.");
            self::assertStringContainsString('at-input-' . $key, $html, "filter '{$key}' has no label target.");
        }

        self::assertStringContainsString('name="search"', $html);
        self::assertStringContainsString('name="sort"', $html);

        foreach (AuditLogQuery::sortOptions() as $option) {
            self::assertStringContainsString('name="sort" value="' . $option . '"', $html, 'sort option ' . $option . ' has no control.');
        }

        self::assertStringContainsString('name="per_page"', $html);
        // Owner decision 2026-12-12 ("without get method"): the filter form
        // POSTs to the session-state apply route and the controller redirects
        // (PRG) to the clean index URL. still work with JavaScript
        // disabled — a POST form + Apply submit button is the no-JS path, and
        // CSRF rides the web group like the restore POST.
        self::assertStringContainsString('<form method="post" action="http://localhost/audit-trail/filters" id="at-filter-form"', $html, 'must work with JavaScript disabled.');
        self::assertStringContainsString('name="_token"', $html, 'The POST form carries the CSRF token.');
        self::assertStringContainsString('aria-label="Filter audit log entries"', $html);
    }

    /**
     * Owner decision 2026-12-12 ("without get method"): filter state rides
     * the session through the POST apply route (PRG to the clean index URL),
     * explicit GET query parameters still override and sync back so shared
     * filtered links keep working. Supersedes the GET-query-carries-all
     * state model the original guards assumed.
     */
    public function test_filter_state_posts_to_the_session_and_renders_on_a_clean_url(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice']);
        $this->seedAudit(['user_name' => 'Bob']);

        $this->post('/audit-trail/filters', ['search' => 'Alice'])
            ->assertRedirect('http://localhost/audit-trail');

        // A clean GET renders the session state — no query string involved.
        $html = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('value="Alice"', $html);
        self::assertStringNotContainsString('Bob', $html);

        // An explicit GET param overrides the session state and syncs back.
        $override = $this->get('/audit-trail?search=Bob')->assertOk()->getContent();
        self::assertStringContainsString('value="Bob"', $override);

        $afterOverride = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('value="Bob"', $afterOverride, 'the wire override synced back into the session');
    }

    public function test_sort_and_page_size_post_to_the_session(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice']);

        $this->post('/audit-trail/filters', ['sort' => 'oldest', 'per_page' => '10'])
            ->assertRedirect('http://localhost/audit-trail');

        self::assertSame(['sort' => 'oldest', 'per_page' => '10'], session('audit-trail:list-state'), 'storeFilters persists exactly the STATE_KEYS vocabulary, page excluded.');

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('id="at-input-sort-oldest" type="radio" name="sort" value="oldest"', $html);
        self::assertMatchesRegularExpression('/id="at-input-sort-oldest"[^>]*checked/', $html, 'the session-carried sort is the checked radio.');
        self::assertStringContainsString('<option value="10" selected>', $html, 'the session-carried page size is applied.');
        self::assertStringContainsString('aria-sort="ascending"', $this->thead($html), 'the sort really reached the query seam.');
    }

    public function test_clear_action_resets_the_session_state(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice']);
        $this->seedAudit(['user_name' => 'Bob']);

        $this->post('/audit-trail/filters', ['search' => 'Alice'])->assertRedirect('http://localhost/audit-trail');
        self::assertStringNotContainsString('Bob', $this->get('/audit-trail')->assertOk()->getContent());

        $this->post('/audit-trail/filters', ['search' => 'Alice', 'at_action' => 'clear'])
            ->assertRedirect('http://localhost/audit-trail');

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('Alice', $html);
        self::assertStringContainsString('Bob', $html);
        // The conditional toolbar Clear (x-show anyFilter parity) is gone;
        // the More-filters popover footer keeps its own Clear submit, so the
        // guard targets the toolbar control's distinctive icon.
        self::assertStringNotContainsString('fa-rotate-left', $html, 'no toolbar Clear control while no filter is active.');
    }

    public function test_clear_search_control_drops_only_the_search_term(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice', 'event' => 'updated']);

        // The x-mark submits the whole form; at_clear_search drops only the
        // term the search input still carries — the other filters survive.
        $this->post('/audit-trail/filters', [
            'search' => 'Alice',
            'events' => ['updated'],
            'at_clear_search' => '1',
        ])->assertRedirect('http://localhost/audit-trail');

        $html = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringNotContainsString('value="Alice"', $html);
        self::assertMatchesRegularExpression('/name="events\[\]" value="updated"[^>]*checked/', $html, 'the event filter survived the search-only clear.');
        self::assertStringContainsString('fa-rotate-left', $html, 'the surviving event filter keeps the toolbar Clear control visible.');
    }

    /**
     * The guest floor survives the session transport.
     *
     * `read_only_for_guest` makes every POST a generic 403 in
     * {@see \Hashox\AuditTrail\Http\Middleware\ValidateGuestAccess}, so a guest
     * under that floor must get the GET form back: a guest may hold no written
     * state, which leaves the query string as their only transport (served by
     * the explicit-override path in `resolveListState()`). Without this the
     * whole filter bar would be dead on arrival on a guest dashboard.
     */
    public function test_guest_under_the_read_only_floor_gets_a_get_filter_form(): void
    {
        $this->bootGuestRoutes();
        $this->asGuest();
        $this->seedAudit(['user_name' => 'Alice']);

        $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get('/audit-trail?access_token=guest-token-secret')
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('<form method="get" action="http://localhost/audit-trail"', $html, 'a read-only guest gets the GET transport.');
        self::assertStringNotContainsString('name="_token"', $html, 'a GET form needs no CSRF token.');
        // The token the guest itself presented in the query rides along, exactly
        // as the pager links already carry it; a header-presented token is never
        // reflected into markup.
        self::assertStringContainsString('<input type="hidden" name="access_token" value="guest-token-secret">', $html);
        self::assertStringNotContainsString('name="at_action" value="clear"', $html, 'a guest cannot POST a clear, so the control is a link.');

        // The floor itself is untouched: the POST apply route stays refused.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->post('/audit-trail/filters?access_token=guest-token-secret', ['search' => 'Alice'])
            ->assertForbidden();

        // Filtering as a guest goes through the query string, and the x-mark's
        // at_clear_search must be honored on that GET transport too (there is no
        // POST body to inspect).
        $cleared = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get('/audit-trail?access_token=guest-token-secret&search=Alice&at_clear_search=1')
            ->assertOk()
            ->getContent();
        self::assertStringNotContainsString('value="Alice"', $cleared, 'the GET transport honors at_clear_search.');
    }

    public function test_active_search_filters_sort_and_page_size_are_echoed_back(): void
    {
        $this->actingAsUser();
        $this->seedAudit(['user_name' => 'Alice', 'ip_address' => '203.0.113.7', 'changed_fields' => ['title']]);
        $this->seedAudit(['user_name' => 'Bob', 'ip_address' => '198.51.100.4']);

        $html = $this->get('/audit-trail?' . http_build_query([
            'search' => 'Alice',
            'events' => ['updated'],
            'ip' => '203.0.113',
            'date_from' => '2026-11-01',
            'sort' => 'user',
            'per_page' => '10',
        ]))->assertOk()->getContent();

        self::assertStringContainsString('value="Alice"', $html);
        self::assertStringContainsString('value="203.0.113"', $html);
        self::assertStringContainsString('value="2026-11-01"', $html);
        self::assertStringContainsString('id="at-input-sort-user" type="radio" name="sort" value="user"', $html);
        self::assertStringContainsString('<option value="10" selected>', $html);
        self::assertStringContainsString('name="events[]" value="updated"', $html);
        self::assertStringMatchesFormat('%Achecked%A', $html, 'the active event filter is checked');
        // narrowing really happened server-side.
        self::assertStringContainsString('Alice', $html);
        self::assertStringNotContainsString('Bob', $html);
        // The ordered column announces its direction.
        self::assertStringContainsString('aria-sort="ascending"', $this->thead($html));
    }

    public function test_pagination_links_keep_the_active_parameters(): void
    {
        $this->actingAsUser();

        for ($index = 1; $index <= 3; $index++) {
            $this->seedAudit(['url' => '/post/' . $index]);
        }

        $first = $this->get('/audit-trail?search=post&per_page=2')->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 2 of 3 entries', $first);
        self::assertStringContainsString('<nav class="flex items-center gap-1.5" aria-label="Pagination">', $first);
        self::assertStringContainsString('aria-current="page"', $first);
        self::assertStringContainsString('rel="next"', $first);
        self::assertStringContainsString('audit-trail-base.css', $first);

        // withQueryString(): a pager link carries the active search + page size.
        self::assertMatchesRegularExpression('/href="[^"]*search=post[^"]*page=2/', $first);

        $second = $this->get('/audit-trail?search=post&per_page=2&page=2')->assertOk()->getContent();
        self::assertStringContainsString('Showing 3 to 3 of 3 entries', $second);
        self::assertStringContainsString('rel="prev"', $second);

        // An out-of-range page is empty-but-successful, clamped.
        $this->get('/audit-trail?search=post&per_page=2&page=99')->assertOk();
    }

    /**
     * Pagination must not undo a posted filter (owner decision 2026-12-12).
     *
     * The list state now lives in the session while pager links are built from
     * the container request's query string, so the risk this locks down is a
     * pager link advertising state as an *explicit wire override* — which
     * {@see AuditLogController::resolveListState()} honors over the session.
     * A clean URL must therefore keep clean pager links (`?page=N` only) and
     * clicking through must preserve the applied sort and page size.
     */
    public function test_pagination_after_a_posted_filter_keeps_the_session_state(): void
    {
        $this->actingAsUser();

        for ($index = 1; $index <= 12; $index++) {
            $this->seedAudit(['url' => '/post/' . $index]);
        }

        $this->post('/audit-trail/filters', ['sort' => 'oldest', 'per_page' => '10'])
            ->assertRedirect('http://localhost/audit-trail');

        $first = $this->get('/audit-trail')->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 10 of 12 entries', $first);

        // A clean URL keeps clean pager links: the session supplies the state,
        // so no injected default may ride along and be read back as an override.
        self::assertStringContainsString('href="http://localhost/audit-trail?page=2"', $first);

        $second = $this->get('/audit-trail?page=2')->assertOk()->getContent();
        self::assertStringContainsString('Showing 11 to 12 of 12 entries', $second, 'the session page size survived pagination.');
        self::assertStringContainsString('aria-sort="ascending"', $this->thead($second), 'the session sort survived pagination.');
    }

    public function test_empty_state_is_server_driven_and_offers_a_reset(): void
    {
        $this->actingAsUser();

        $html = $this->get('/audit-trail?search=nothing-matches-this')->assertOk()->getContent();

        self::assertStringContainsString('No records found', $html);
        self::assertStringContainsString('Try adjusting your search or filters.', $html);
        // The reset control works — a POST to the apply route
        // (owner decision 2026-12-12), because a link to the clean index URL
        // would render the same session-filtered empty state again.
        self::assertStringContainsString('<form method="post" action="http://localhost/audit-trail/filters"', $html);
        self::assertStringContainsString('<input type="hidden" name="at_action" value="clear">', $html);
        self::assertStringNotContainsString('Showing 1 to', $html, 'No counts are claimed for an empty result set.');
        self::assertStringNotContainsString('<table class="at-list"', $html);
    }

    // ------------------------------------------------------------------
    // Detail and diff content
    // ------------------------------------------------------------------

    public function test_detail_page_shows_event_user_request_values_diff_and_raw_json(): void
    {
        $user = $this->actingAsUser();
        $audit = $this->seedAudit([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'ip_address' => '203.0.113.9',
            'url' => '/articles/7',
            'method' => 'PUT',
            'user_agent' => 'TestbenchAgent/1.0',
            'request_id' => 'req-abc-123',
            'guard' => 'web',
            'source' => 'http',
            'metadata' => ['queue' => 'default'],
        ]);

        $html = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();

        foreach (['Event summary', 'User information', 'Request information', 'Values', 'Diff', 'Metadata', 'Raw JSON', 'View JSON'] as $region) {
            self::assertStringContainsString($region, $html, "region '{$region}' is missing.");
        }

        // field values.
        self::assertStringContainsString($user->name, $html);
        self::assertStringContainsString($user->email, $html);
        self::assertStringContainsString('203.0.113.9', $html);
        self::assertStringContainsString('/articles/7', $html);
        self::assertStringContainsString('PUT', $html);
        self::assertStringContainsString('TestbenchAgent/1.0', $html);
        self::assertStringContainsString('req-abc-123', $html);
        self::assertStringContainsString('<dd class="m-0 text-sm font-semibold min-w-0 break-words text-right font-mono">web</dd>', $html, 'guard column renders as stored.');

        // Old and new values, changed keys highlighted.
        self::assertStringContainsString('old-title', $html);
        self::assertStringContainsString('Alpha', $html);
        self::assertStringContainsString('bg-accent/5', $html, 'changed keys are highlighted in the value cards.');

        // The shared diff component rides on the page.
        self::assertStringContainsString('<table class="at-diff"', $html);
        self::assertStringContainsString('Field changes for audit log entry ' . $audit->id, $html);
        self::assertStringContainsString('at-diff-modified', $html);

        // Raw JSON is opt-in (<details>) and escaped.
        self::assertStringContainsString('<details>', $html, 'raw viewer is a native collapsed expander.');
        self::assertStringContainsString('&quot;old_values&quot;', $html);

        // quick action, and the diff route is one link away.
        self::assertStringContainsString($this->route('diff', $audit->id), $html);
    }

    public function test_diff_page_stands_alone_with_context_and_the_shared_table(): void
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

        // Context (the diff names its event, actor and request).
        self::assertStringContainsString('Event summary', $html);
        self::assertStringContainsString($user->name, $html);
        self::assertStringContainsString('203.0.113.10', $html);
        self::assertStringContainsString('/articles/7', $html);
        self::assertStringContainsString('PUT', $html);
        self::assertStringContainsString('Changed fields', $html);

        // table mode: field, kind, old, new — with redundant text labels.
        self::assertStringContainsString('<table class="at-diff"', $html);
        self::assertStringContainsString('<th scope="col">Field</th>', $html);
        self::assertStringContainsString('<th scope="col">Old Value</th>', $html);
        self::assertStringContainsString('<th scope="col">New Value</th>', $html);
        self::assertStringContainsString('at-diff-modified', $html);
        self::assertStringContainsString('>Modified<', $html);
        self::assertStringContainsString('>Removed<', $html);
        self::assertStringContainsString('Unknown', $html, 'An emptied value reads as Unknown, not blank.');

        // Navigation and the optional JSON viewer, no orphaned page.
        self::assertStringContainsString('Back to audit log', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
        self::assertStringContainsString('<details class="at-json">', $html);
    }

    public function test_diff_page_states_the_empty_case_through_the_component(): void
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
    // Accessibility floor
    // ------------------------------------------------------------------

    public function test_every_control_is_native_labelled_and_keyboard_reachable(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();
        $this->seedAudit();

        // per_page=1 forces the pager region to render, so its labelling is
        // part of the asserted contract instead of an untested branch.
        $list = $this->get('/audit-trail?per_page=1')->assertOk()->getContent();

        // No click-handler or ARIA-widget substitution: the toolbar is a GET
        // form, the pager and row actions are <a>, the expanders are <details>.
        self::assertStringNotContainsString('onclick', $list);
        self::assertStringNotContainsString('role="button"', $list);
        self::assertStringNotContainsString('tabindex="0"', $list, 'Native controls need no tabindex.');
        self::assertStringNotContainsString('tabindex="1"', $list);
        self::assertStringContainsString('<label class="sr-only" for="at-input-search">', $list, 'search is labelled (prototype: the placeholder is the visible label).');
        self::assertStringContainsString('<legend class="sr-only">Event</legend>', $list, 'multiselect is a labelled fieldset (visible label rides the dropdown pill summary).');
        self::assertStringContainsString('aria-label="Pagination"', $list);

        // Decorative icons never trap or announce.
        self::assertStringContainsString('aria-hidden="true"', $list);
        self::assertStringContainsString('sr-only', $list, 'Icon-only pager links carry text for AT.');

        $detail = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();
        $diff = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();

        // The same floor holds on detail and the direct diff page — every one
        // of the three routes is operable with a keyboard alone.
        foreach (['detail' => $detail, 'diff' => $diff] as $label => $page) {
            self::assertStringNotContainsString('onclick', $page, "{$label} carries a click-handler control.");
            self::assertStringNotContainsString('role="button"', $page, "{$label} substitutes an ARIA widget for a native control.");
            self::assertStringNotContainsString('tabindex="0"', $page, "{$label} fakes focus order.");
            self::assertStringContainsString('<a ', $page, "{$label} navigation uses real links.");
        }

        foreach (['aria-labelledby="at-event-summary"', 'aria-labelledby="at-user-information"', 'aria-labelledby="at-request-information"'] as $landmark) {
            self::assertStringContainsString($landmark, $detail);
        }

        self::assertStringContainsString('<summary', $detail, 'expander is keyboard-operable without JS.');
        self::assertStringContainsString('data-label=', $list . $detail, 'Narrow-viewport cells keep their column meaning.');
    }

    public function test_no_drawer_or_overlay_markup_ships_in_v1(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        foreach (['/audit-trail', '/audit-trail/' . $audit->id, '/audit-trail/' . $audit->id . '/diff'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            // The optional-JS drawer is deferred by the theming decision and the
            // owner decision behind it: nothing half-wired may be presented as a
            // feature.
            self::assertStringNotContainsString('role="dialog"', $html);
            self::assertStringNotContainsString('aria-modal', $html);
            self::assertStringNotContainsString('x-data', $html, 'No Alpine/framework runtime dependency.');
            self::assertStringNotContainsString('@click', $html);
        }
    }

    public function test_validation_feedback_is_rendered_as_an_alert(): void
    {
        $this->actingAsUser();

        $bag = new ViewErrorBag();
        $bag->put('default', new MessageBag(['ip' => 'The ip field may not be greater than 45 characters.']));
        $this->app['view']->share('errors', $bag);

        $html = $this->renderIndex()->render();

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('The ip field may not be greater than 45 characters.', $html);
        self::assertStringContainsString('at-field-error', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
    }

    // ------------------------------------------------------------------
    // No prototype payload, no inert control, no leaked secrets
    // ------------------------------------------------------------------

    public function test_no_prototype_demo_records_or_inert_actions_appear(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $index = $this->get('/audit-trail')->assertOk()->getContent();
        $detail = $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();
        $diff = $this->get('/audit-trail/' . $audit->id . '/diff')->assertOk()->getContent();
        $html = $index . $detail . $diff;

        // ui/ui-tailwind.html's sample records (read-only reference, lines
        // 456–467) must never surface as if they were data.
        foreach (['John Doe', 'Sara Khan', 'Queue Worker', 'admin@example.com', 'sara@hashox.io', '1042'] as $demo) {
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
        // Owner decision 2026-12-12: FontAwesome ships with the Tailwind
        // theme (prototype parity) — but only inside real, submitting or
        // navigating controls; the prototype's Alpine interactivity never
        // ships (no-JS floor).
        self::assertStringContainsString('fa-solid fa-download', $index, 'The export button wears the prototype glyph.');
        self::assertStringNotContainsString('x-data', $index, 'Per the theming decision, Alpine.js never ships.');
        self::assertStringNotContainsString('@click', $index);
        self::assertStringNotContainsString('onclick', $index);
    }

    public function test_hidden_and_excluded_values_never_reach_a_page(): void
    {
        $this->actingAsUser();

        // Hydrated straight past the write-path sanitizer (as a pre-floor row
        // would be): the display seam must still strip it everywhere (of
        // Verified through the views, not the model).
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

            self::assertStringNotContainsString('>password<', $html, "hidden field name leaked as a chip through {$url}.");

            // Audit::rawJson() keeps `changed_fields` as a name-only auditable
            // summary (documented contract), so the bare name may appear
            // in that list — what must never appear anywhere is a hidden or
            // excluded field rendered as a key/value pair.
            foreach (['password', 'api_token', 'remember_token'] as $name) {
                self::assertStringNotContainsString('&quot;' . $name . '&quot;:', $html, "pair leaked through {$url}.");
            }
        }

        // Stripping is selective, not a blanket blank-out: the visible changed
        // value still renders wherever values are shown (the list page only
        // carries field names, so it is excluded here).
        foreach (['/audit-trail/' . $audit->id, '/audit-trail/' . $audit->id . '/diff'] as $url) {
            self::assertStringContainsString('Alpha', (string) $this->get($url)->assertOk()->getContent(), 'visible values still render.');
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
            self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html, 'the payload is present, escaped.');
        }
    }

    public function test_tailwind_ships_the_prototype_cdn_head_without_host_build_dependency(): void
    {
        $this->actingAsUser();
        $audit = $this->seedAudit();

        $html = $this->get('/audit-trail')->assertOk()->getContent()
            . $this->get('/audit-trail/' . $audit->id)->assertOk()->getContent();

        // Owner decision 2026-12-12 (the theming decision's addendum): the Tailwind
        // theme replicates ui/ui-tailwind.html and therefore ships its CDN
        // head — Play CDN, SRI-pinned FontAwesome, Google Fonts.
        foreach (['https://cdn.tailwindcss.com', 'cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0', 'integrity="sha512-', 'fonts.googleapis.com'] as $cdn) {
            self::assertStringContainsString($cdn, $html, "Prototype CDN head member '{$cdn}' is missing.");
        }

        // What still must never appear: a host build pipeline or a JS
        // framework the package does not own.
        foreach (['unpkg.com', 'jsdelivr', 'alpinejs', 'vite', '/mix-manifest'] as $external) {
            self::assertStringNotContainsString($external, $html, "Host-build/framework dependency '{$external}' leaked into the page.");
        }
    }

    // ------------------------------------------------------------------
    // Row-level rollback affordance (owner decision 2026-12-12, "please add
    // rollback option button(do not use create or if delete is not soft
    // delete no need)") — the list offers the control only where the write
    // action could actually run, and only for a principal allowed to run it.
    // ------------------------------------------------------------------

    public function test_the_list_offers_rollback_only_for_rows_that_can_be_rolled_back(): void
    {
        $this->bootRestoreRoutes();
        $this->actingAsUser();

        // A real soft delete: the trait-audited `deleted` entry plus a row
        // that is still trashed, which is exactly what an un-delete needs.
        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        $deleted = $this->entryFor($note, 'deleted');
        $created = $this->entryFor($note, 'created');
        self::assertNotNull($deleted, 'Precondition: the soft delete is captured.');
        self::assertNotNull($created, 'Precondition: the create is captured.');

        // A hard-deleting subject and a vanished one: nothing to un-delete, and
        // an int-keyed subject with no matching live row is never offered.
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

        // Two offered entries, each rendered twice: the desktop actions cell and
        // the md:hidden card never disagree about the controls.
        self::assertSame(4, substr_count($html, 'data-at-rollback="true"'), 'The soft delete and the live update carry the control, in both breakpoints.');
        self::assertSame(2, substr_count($html, $this->route('show', $deleted->id) . '#at-restore'), 'The un-delete links to the detail page rollback panel.');
        self::assertSame(2, substr_count($html, $this->route('show', $undoEntry->id) . '#at-restore'), 'The undo links to the detail page rollback panel.');

        self::assertStringNotContainsString($this->route('show', $created->id) . '#at-restore', $html, 'Owner: "do not use create" — a creation has no prior state.');
        self::assertStringNotContainsString($this->route('show', $staleEntry->id) . '#at-restore', $html, 'An update the row has moved past is never offered a doomed undo.');
        self::assertStringNotContainsString($this->route('show', $hardDeleted->id) . '#at-restore', $html, 'Owner: "if delete is not soft delete no need".');
        self::assertStringNotContainsString($this->route('show', $vanished->id) . '#at-restore', $html, 'A subject row that is gone is never offered a doomed rollback.');

        self::assertStringContainsString('fa-clock-rotate-left', $html, 'The row undo wears its own glyph, not the toolbar Clear one.');
        self::assertStringContainsString('Rollback', $html);
    }

    public function test_no_rollback_control_ships_while_restore_is_disabled(): void
    {
        $this->actingAsUser();
        $note = SoftNote::query()->create(['title' => 'Alpha']);
        $note->delete();
        self::assertNotNull($this->entryFor($note, 'deleted'));

        $html = $this->get('/audit-trail')->assertOk()->getContent();

        // The opt-in switch decides at boot, so neither the route nor
        // the affordance exists on a default install.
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

        // `restore` is a destructive action, so the guest floor
        // denies it and the list offers nothing they could not use. The floor
        // itself needed no relaxation — the control is a safe-method link.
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
     * @param  array<string, mixed>  $overrides
     */
    private function withConfig(array $overrides): self
    {
        foreach ($overrides as $key => $value) {
            config(['audit-trail.' . $key => $value]);
        }

        // The controller reads ui.* through the runtime AuditConfig snapshot,
        // so a mid-test config change needs the same reset as a re-boot
        // (helper pattern, without touching the route table).
        $this->app->forgetInstance(AuditConfig::class);

        return $this;
    }

    /**
     * Open the guest relaxation pair and re-register the package routes, so the
     * pair is decided at boot exactly as a host's real `route:cache` would
     * (reboot pattern; `dashboard.middleware` drops `auth` on its own via
     * AuditConfig::routeMiddleware()).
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
     * Index data for a direct view render (used where a real request cannot
     * land: the redirect-on-validation-error path).
     */
    private function renderIndex(): \Illuminate\Contracts\View\View
    {
        $paginator = (new AuditLogQuery())->paginate(25);

        return view('audit-trail::tailwind.index', [
            'title' => 'Audit Log',
            'paginator' => $paginator,
            'schema' => AuditLogQuery::schema(),
            'filters' => ['ip' => '203.0.113.1'],
            'sort' => 'newest',
            'perPage' => 25,
            'theme' => 'tailwind',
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

    /**
     * The first <thead> block — the table (the diff component's own
     * head is asserted separately by its labels).
     */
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
