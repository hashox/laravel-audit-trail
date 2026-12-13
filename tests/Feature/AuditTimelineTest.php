<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Tests the opt-in model-history timeline, the v1.2 addition.
 *
 * Entries are chronological and each shows actor, event, time and the
 * changed-field summary; a non-date list sort can never break the axis.
 * Permission and tenant scope are the standard history page's: the same
 * `audit-trail.model-history` route, the same login + `view` gate, the
 * same `{type}` allow-list 404 and the same isolation predicate.
 * Large histories stay paginated (page-scoped day groups) and an empty
 * history renders a clear 200 empty state.
 * Every entry links to its authorized detail and diff views.
 * The Tailwind and Bootstrap timelines are semantically equivalent.
 *
 * The timeline is reached with `?view=timeline` on the model-history route (no
 * second URI, no second permission), so this suite deliberately re-asserts the
 * authorization/scope guarantees *through* the timeline mode rather than
 * trusting them: a view mode must never be a wider door than the view it
 * alternates with.
 *
 * known risk "timezone ordering appears incorrect": covered by a test that sets
 * `audit-trail.default_timezone` away from `app.timezone` and proves the day a
 * group names is the day the entry times inside it display.
 *
 * Browser-level QA (multi-day history at mobile/desktop widths in
 * both themes) is asserted here at the HTTP/markup contract level; the manual
 * visual pass is reported as not-run in the handoff.
 */
final class AuditTimelineTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The timeline reads the real audit table, so the publishable consumer
        // stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Deterministic clock semantics: the package writes/reads created_at in
        // the app timezone, and one test deliberately moves the *display*
        // timezone away from it.
        config(['app.timezone' => 'UTC']);
        TimelineTenantResolver::$current = null;
    }

    protected function tearDown(): void
    {
        // A static the tenant test flips; never leak it into another test.
        TimelineTenantResolver::$current = null;

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Opt-in reachability (of the goal here: same authorized route)
    // ------------------------------------------------------------------

    public function test_the_timeline_is_opt_in_on_the_model_history_route(): void
    {
        $this->actingAsUser();
        $audit = $this->seedTimeline(TimelinePost::class, '7');

        // Default: the table view, unchanged — no timeline markup.
        $table = $this->get($this->historyUrl(TimelinePost::class, '7'))->assertOk()->getContent();
        self::assertStringNotContainsString('at-timeline-entry', $table, 'The timeline is opt-in: the default view stays the table.');

        // The switch hrefs are read out of the rendered markup: they carry every
        // active parameter, so the assertion must not guess the toolbar's
        // normalized defaults. What must hold is the invariant — same record
        // path, and exactly one added `view` parameter.
        $toTimeline = $this->switchHref($table, 'timeline');
        $toTable = $this->switchHref($table, 'table');
        self::assertSame((string) parse_url($toTable, PHP_URL_PATH), (string) parse_url($toTimeline, PHP_URL_PATH), 'The switch never leaves the record.');
        self::assertSame(
            $this->switchParams($toTable) + ['view' => 'timeline'],
            $this->switchParams($toTimeline),
            'The table view links into the timeline of the SAME record and query.'
        );

        // Opted in: the timeline of the same record.
        $timeline = $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertOk()->getContent();
        self::assertStringContainsString('class="at-timeline', $timeline);
        self::assertStringContainsString('class="at-timeline-entry"', $timeline);
        self::assertStringContainsString($this->route('show', $audit->id), $timeline, 'The same record\'s entry renders in the timeline.');

        // The timeline links back to the table view of the same record.
        $backToTable = $this->switchHref($timeline, 'table');
        self::assertSame((string) parse_url($toTable, PHP_URL_PATH), (string) parse_url($backToTable, PHP_URL_PATH));
        self::assertArrayNotHasKey('view', $this->switchParams($backToTable), 'The return link drops the opt-in parameter.');
        self::assertStringContainsString('<input type="hidden" name="view" value="timeline">', $timeline, 'The toolbar keeps the timeline selected on submit.');
    }

    public function test_an_unknown_view_value_stays_on_the_default_table(): void
    {
        $this->actingAsUser();
        $this->seedTimeline(TimelinePost::class, '7');

        // Strict one-word vocabulary: anything else is the table, never a 500
        // and never a view-name oracle. An array value is rejected the same way.
        foreach (['?view=TIMELINE', '?view=../../etc', '?view%5B%5D=timeline'] as $suffix) {
            $html = $this->get($this->historyUrl(TimelinePost::class, '7') . $suffix)->assertOk()->getContent();
            self::assertStringNotContainsString('at-timeline-entry', $html, $suffix . ' must not select the timeline.');
        }
    }

    // ------------------------------------------------------------------
    // Chronological entries with actor, event, time, changed fields
    // ------------------------------------------------------------------

    public function test_entries_render_newest_first_grouped_by_day(): void
    {
        $this->actingAsUser();

        // A multi-day history, seeded out of order to prove the ordering comes
        // from the query and not from insertion order (example shape).
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-18 09:00:00', 'event' => 'created', 'user_name' => 'Admin']);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-20 14:10:00', 'user_name' => 'Manager', 'changed_fields' => ['status'], 'new_values' => ['status' => 'published']]);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-21 10:30:00', 'user_name' => 'Admin', 'changed_fields' => ['price'], 'new_values' => ['price' => 99]]);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();

        self::assertSame(['2026-11-21', '2026-11-20', '2026-11-18'], $this->dayHeadings($html), 'Day groups are chronological, newest first.');

        $times = $this->entryTimes($html);
        self::assertCount(3, $times);
        $sorted = $times;
        rsort($sorted);
        self::assertSame($sorted, $times, 'Entry timestamps descend.');
    }

    public function test_the_oldest_first_direction_reverses_the_axis(): void
    {
        $this->actingAsUser();

        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-18 09:00:00']);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-21 10:30:00']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45', ['sort' => 'oldest']))->assertOk()->getContent();

        self::assertSame(['2026-11-18', '2026-11-21'], $this->dayHeadings($html), 'The direction toggle reorders the axis.');

        $times = $this->entryTimes($html);
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times, 'Entry timestamps ascend with sort=oldest.');
    }

    public function test_a_non_date_list_sort_cannot_break_the_chronological_axis(): void
    {
        $this->actingAsUser();

        // `sort=user` is a legitimate list ordering with no chronological
        // meaning; the timeline degrades it to newest-first instead of
        // rendering a mislabeled time axis (a known risk).
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-18 09:00:00', 'user_name' => 'Zoe']);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-21 10:30:00', 'user_name' => 'Alice']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45', ['sort' => 'user']))->assertOk()->getContent();

        self::assertSame(['2026-11-21', '2026-11-18'], $this->dayHeadings($html), 'A non-date sort degrades to the chronological default.');

        $times = $this->entryTimes($html);
        $sorted = $times;
        rsort($sorted);
        self::assertSame($sorted, $times);

        // Only the two chronological keys are offered, and the effective one is
        // marked selected — never the list-only key the timeline cannot honor.
        self::assertStringContainsString('<option value="newest" selected>', $html);
        self::assertStringNotContainsString('<option value="user"', $html);
        self::assertStringNotContainsString('<option value="model"', $html);
    }

    public function test_an_entry_shows_actor_event_time_and_changed_fields(): void
    {
        $this->actingAsUser();

        $this->seedTimeline(TimelinePost::class, '45', [
            'created_at' => '2026-11-21 10:30:00',
            'event' => 'updated',
            'user_name' => 'Ada Lovelace',
            'user_email' => 'ada@example.test',
            'changed_fields' => ['price', 'status', 'title', 'slug'],
            'new_values' => ['price' => 99, 'status' => 'published', 'title' => 'Alpha', 'slug' => 'alpha'],
        ]);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();

        // Actor (cached identity), event (badge text, not color alone),
        // time (machine-readable + displayed) and the changed-field summary.
        self::assertStringContainsString('Ada Lovelace', $html, 'Actor.');
        self::assertStringContainsString('ada@example.test', $html);
        self::assertStringContainsString('at-badge-updated', $html, 'Event badge.');
        self::assertStringContainsString('Updated', $html, 'The event is text, never color alone.');
        self::assertStringContainsString('datetime="2026-11-21T10:30:00+00:00"', $html, 'Machine-readable time.');
        self::assertStringContainsString('2026-11-21 10:30:00', $html, 'Displayed time (default date_format).');

        // The summary shows the first three visible fields plus the overflow
        // count — the same contract the table view renders.
        self::assertStringContainsString('price', $html);
        self::assertStringContainsString('status', $html);
        self::assertStringContainsString('title', $html);
        self::assertStringContainsString('+1 more', $html, 'Changed-field summary keeps its overflow chip.');
    }

    public function test_day_groups_follow_the_display_timezone_not_the_stored_one(): void
    {
        $this->actingAsUser();

        // Stored 00:30 UTC; displayed in New York that is 19:30 on the PREVIOUS
        // day, so the group heading must name the previous day — a heading that
        // contradicts the times under it is exactly the risk.
        config(['audit-trail.default_timezone' => 'America/New_York']);
        $this->app->forgetInstance(AuditConfig::class);

        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-21 00:30:00']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();

        self::assertSame(['2026-11-20'], $this->dayHeadings($html), 'The day group is computed in the display timezone.');
        self::assertStringContainsString('datetime="2026-11-20T19:30:00-05:00"', $html, 'The entry time carries the same display timezone.');
        self::assertStringContainsString('2026-11-20 19:30:00', $html, 'The displayed time agrees with its day heading.');
    }

    public function test_an_undated_entry_still_renders_in_its_own_group(): void
    {
        $this->actingAsUser();

        // `created_at` is nullable: an undated row must not vanish from
        // the record's timeline.
        $audit = $this->seedTimeline(TimelinePost::class, '45', ['created_at' => null, 'user_name' => 'Undated Actor']);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-21 10:30:00']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();

        self::assertStringContainsString('Undated Actor', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html, 'holds for an undated entry too.');
        self::assertSame(['2026-11-21'], $this->dayHeadings($html), 'Only the dated row produces a dated group.');
        self::assertSame(2, substr_count($html, 'class="at-timeline-entry"'), 'Both entries render.');
    }

    // ------------------------------------------------------------------
    // The standard history page's permission, type and tenant scope
    // ------------------------------------------------------------------

    public function test_the_timeline_is_record_scoped_like_the_history_page(): void
    {
        $this->actingAsUser();

        $mine = $this->seedTimeline(TimelinePost::class, '7', ['user_name' => 'Alice']);
        $siblingId = $this->seedTimeline(TimelinePost::class, '8', ['user_name' => 'Mallory']);
        $otherType = $this->seedTimeline(TimelineNote::class, '7', ['user_name' => 'Trudy']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'Only this record\'s entry is counted.');
        self::assertStringContainsString($this->route('show', $mine->id), $html);
        self::assertStringNotContainsString($this->route('show', $siblingId->id), $html, 'A sibling record id must not leak.');
        self::assertStringNotContainsString($this->route('show', $otherType->id), $html, 'A different auditable type must not leak.');
        self::assertStringNotContainsString('Mallory', $html);
        self::assertStringNotContainsString('Trudy', $html);
    }

    public function test_guest_is_redirected_and_a_denied_view_ability_forbids_the_timeline(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->seedTimeline(TimelinePost::class, '7');

        // Same + enforcement the history page carries.
        $this->asGuest();
        $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertRedirect('/login');

        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();
        $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertForbidden();
    }

    public function test_a_non_audited_type_returns_the_same_generic_404_in_timeline_mode(): void
    {
        $this->actingAsUser();
        $this->seedTimeline(Article::class, '1');

        // Article is a real Eloquent model but is NOT audited, so it 404s exactly
        // like a nonsense name — and the timeline mode adds no second path that
        // could echo the class (reused verbatim).
        $response = $this->get($this->timelineUrl(Article::class, '1'))->assertNotFound();
        self::assertStringNotContainsString(Article::class, $response->getContent());

        $missing = $this->get($this->timelineUrl('App\\Models\\TotallyMissing', '1'))->assertNotFound();
        self::assertStringNotContainsString('TotallyMissing', $missing->getContent());
    }

    public function test_the_timeline_is_tenant_scoped_like_the_history_page(): void
    {
        $this->actingAsUser();
        $this->enableTenancy();

        $mine = $this->seedTimeline(TimelinePost::class, '7', ['tenant_id' => 'acme', 'user_name' => 'Acme Actor', 'url' => '/acme']);
        $theirs = $this->seedTimeline(TimelinePost::class, '7', ['tenant_id' => 'globex', 'user_name' => 'Globex Actor', 'url' => '/globex']);
        $this->asTenant('acme');

        $html = $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'The timeline inherits the one isolation predicate.');
        self::assertStringContainsString($this->route('show', $mine->id), $html);
        self::assertStringNotContainsString($this->route('show', $theirs->id), $html, 'Another tenant\'s entry must not render.');
        self::assertStringNotContainsString('/globex', $html);
        self::assertStringNotContainsString('Globex Actor', $html);
    }

    public function test_a_null_scope_caller_is_denied_the_timeline_when_isolation_is_on(): void
    {
        $this->actingAsUser();
        $this->enableTenancy();
        $this->seedTimeline(TimelinePost::class, '7', ['tenant_id' => 'acme']);

        // The API-and-tenant decision: fail closed rather than silently showing null-tenant
        // rows only — identical to the table view.
        $this->asTenant(null);
        $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Pagination, search and the empty state
    // ------------------------------------------------------------------

    public function test_a_large_history_stays_paginated_with_page_scoped_day_groups(): void
    {
        $this->actingAsUser();

        // Three entries on the newer day, two on the older one.
        $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-21 09:00:00', 'url' => '/a']);
        $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-21 10:00:00', 'url' => '/b']);
        $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-21 11:00:00', 'url' => '/c']);
        $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-20 09:00:00', 'url' => '/d']);
        $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-20 10:00:00', 'url' => '/e']);

        $first = $this->get($this->timelineUrl(TimelinePost::class, '7', ['per_page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 2 of 5 entries', $first, 'The whole history is never loaded.');
        self::assertSame(2, substr_count($first, 'class="at-timeline-entry"'), 'Only the page size renders.');
        self::assertSame(['2026-11-21'], $this->dayHeadings($first));
        self::assertStringContainsString('<nav class="at-pager" aria-label="Pagination">', $first);
        self::assertStringContainsString('aria-current="page"', $first);
        self::assertStringContainsString('rel="next"', $first);

        $second = $this->get($this->timelineUrl(TimelinePost::class, '7', ['per_page' => 2, 'page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 3 to 4 of 5 entries', $second);
        self::assertSame(2, substr_count($second, 'class="at-timeline-entry"'));
        // Bounded decision (over an unbroken heading): the day that spans
        // the page boundary repeats its heading rather than merging across pages.
        self::assertSame(['2026-11-21', '2026-11-20'], $this->dayHeadings($second));
        self::assertStringContainsString('rel="prev"', $second);

        // The pager keeps the timeline selected while paging.
        self::assertStringContainsString('view=timeline', $second);
    }

    public function test_search_narrows_the_timeline_within_the_single_record(): void
    {
        $this->actingAsUser();

        $alice = $this->seedTimeline(TimelinePost::class, '7', ['user_name' => 'Alice', 'url' => '/posts/7/a']);
        $bob = $this->seedTimeline(TimelinePost::class, '7', ['user_name' => 'Bob', 'url' => '/posts/7/b']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '7', ['search' => 'Alice']))->assertOk()->getContent();

        self::assertStringContainsString($this->route('show', $alice->id), $html);
        self::assertStringNotContainsString($this->route('show', $bob->id), $html, 'Search is server-side, inside the record scope.');
        self::assertStringContainsString('value="Alice"', $html, 'The active search term is echoed back.');
    }

    public function test_an_empty_history_renders_a_clear_empty_state_not_a_404(): void
    {
        $this->actingAsUser();

        $html = $this->get($this->timelineUrl(TimelinePost::class, '999'))->assertOk()->getContent();

        self::assertStringContainsString('No timeline entries have been recorded for this record yet.', $html, 'Clear empty state.');
        self::assertStringContainsString('History for TimelinePost #999', $html, 'The record identity still renders.');
        self::assertStringNotContainsString('class="at-timeline-entry"', $html);
        self::assertStringNotContainsString('Showing 1 to', $html, 'No counts are claimed for an empty timeline.');
    }

    // ------------------------------------------------------------------
    // Every entry links to its authorized detail + diff views
    // ------------------------------------------------------------------

    public function test_every_entry_links_to_its_authorized_detail_and_diff_views(): void
    {
        $this->actingAsUser();

        $a = $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $b = $this->seedTimeline(TimelinePost::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        $html = $this->get($this->timelineUrl(TimelinePost::class, '7'))->assertOk()->getContent();

        foreach ([$a, $b] as $audit) {
            self::assertStringContainsString($this->route('show', $audit->id), $html, 'Detail link present.');
            self::assertStringContainsString($this->route('diff', $audit->id), $html, 'Diff link present.');
        }

        self::assertStringContainsString('View details', $html);
        self::assertStringContainsString('Diff', $html);
    }

    // ------------------------------------------------------------------
    // Tailwind and Bootstrap are semantically equivalent
    // ------------------------------------------------------------------

    public function test_tailwind_and_bootstrap_timelines_are_semantically_equivalent(): void
    {
        $this->actingAsUser();

        $audit = $this->seedTimeline(TimelinePost::class, '45', [
            'created_at' => '2026-11-21 10:30:00',
            'event' => 'updated',
            'user_name' => 'Ada Lovelace',
            'changed_fields' => ['price'],
        ]);
        $this->seedTimeline(TimelinePost::class, '45', ['created_at' => '2026-11-20 14:10:00', 'user_name' => 'Manager', 'changed_fields' => ['status']]);

        $tailwind = $this->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $tailwind);

        $bootstrap = $this->withTheme('bootstrap')->get($this->timelineUrl(TimelinePost::class, '45'))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $bootstrap);

        foreach ([$tailwind, $bootstrap] as $html) {
            // Same structure: one ordered timeline, two day groups, two entries.
            self::assertStringContainsString('class="at-timeline', $html);
            self::assertSame(['2026-11-21', '2026-11-20'], $this->dayHeadings($html), 'Identical day grouping.');
            self::assertSame(2, substr_count($html, 'class="at-timeline-entry"'), 'Identical entry count.');

            // Same data: identity, actor, event text, changed field, links.
            self::assertStringContainsString('History for TimelinePost #45', $html);
            self::assertStringContainsString(TimelinePost::class, $html);
            self::assertStringContainsString('Ada Lovelace', $html);
            self::assertStringContainsString('Manager', $html);
            self::assertStringContainsString('Updated', $html);
            self::assertStringContainsString('price', $html);
            self::assertStringContainsString('status', $html);
            self::assertStringContainsString($this->route('show', $audit->id), $html);
            self::assertStringContainsString($this->route('diff', $audit->id), $html);
        }

        // The rendered day label is the same string in both themes (both come
        // from the controller's single grouping pass, never from theme logic).
        self::assertSame($this->dayLabels($tailwind), $this->dayLabels($bootstrap), 'Identical day headings.');
        self::assertSame($this->entryTimes($tailwind), $this->entryTimes($bootstrap), 'Identical timestamps.');
    }

    public function test_bootstrap_renders_the_timeline_empty_state(): void
    {
        $this->actingAsUser();
        $this->withTheme('bootstrap');

        $html = $this->get($this->timelineUrl(TimelinePost::class, '123'))->assertOk()->getContent();

        self::assertStringContainsString('data-at-theme="bootstrap"', $html);
        self::assertStringContainsString('No timeline entries have been recorded for this record yet.', $html);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function withTheme(string $theme): self
    {
        config(['audit-trail.ui.theme' => $theme]);
        // The controller reads ui.* through the runtime AuditConfig snapshot, so
        // a mid-test theme change needs the same reset the dashboard tests use.
        $this->app->forgetInstance(AuditConfig::class);

        return $this;
    }

    /**
     * Turn tenancy on with a controllable resolver (the real provider binding
     * path — `tenant.resolver` is read at resolution time).
     */
    private function enableTenancy(): void
    {
        config([
            'audit-trail.tenant.enabled' => true,
            'audit-trail.tenant.resolver' => TimelineTenantResolver::class,
            'audit-trail.tenant.column' => 'tenant_id',
            'audit-trail.tenant.include_null' => false,
        ]);

        $this->app->forgetInstance(TenantResolver::class);
        $this->app->forgetInstance(AuditConfig::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        TimelineTenantResolver::$current = $tenant;
    }

    private function historyUrl(string $type, string|int $id, array $query = []): string
    {
        $url = route('audit-trail.model-history', ['type' => $type, 'id' => $id]);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function timelineUrl(string $type, string|int $id, array $query = []): string
    {
        return $this->historyUrl($type, $id, ['view' => 'timeline'] + $query);
    }

    /**
     * The rendered view-switch href that selects `$mode`: 'timeline' carries
     * `view=timeline`, 'table' carries no `view` at all (the table is the
     * default, so the cleaner URL wins).
     */
    private function switchHref(string $html, string $mode): string
    {
        preg_match_all('/<a class="at-view-switch-link[^"]*" href="([^"]+)"/', $html, $matches);
        $wanted = $mode === 'timeline' ? 'timeline' : null;

        $selected = array_values(array_filter(
            array_map(static fn (string $href): string => html_entity_decode($href, ENT_QUOTES), $matches[1]),
            function (string $href) use ($wanted): bool {
                return ($this->switchParams($href)['view'] ?? null) === $wanted;
            }
        ));

        self::assertCount(1, $selected, 'Exactly one switch link selects the ' . $mode . ' view.');

        return $selected[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function switchParams(string $href): array
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $params);

        return $params;
    }

    private function route(string $name, int|string $id): string
    {
        return route('audit-trail.' . $name, ['audit' => $id]);
    }

    /**
     * Day-group headings in document order (`<time datetime="Y-m-d">`).
     *
     * @return list<string>
     */
    private function dayHeadings(string $html): array
    {
        preg_match_all('/datetime="(\d{4}-\d{2}-\d{2})"/', $html, $matches);

        return array_values($matches[1]);
    }

    /**
     * Rendered day-heading labels, for cross-theme equivalence.
     *
     * @return list<string>
     */
    private function dayLabels(string $html): array
    {
        preg_match_all('/<h3 class="at-timeline-day-head[^"]*">\s*(?:<time[^>]*>|<span>)([^<]+)</', $html, $matches);

        return array_map('trim', $matches[1]);
    }

    /**
     * Entry timestamps in document order (`<time datetime="…T…">`).
     *
     * @return list<string>
     */
    private function entryTimes(string $html): array
    {
        preg_match_all('/datetime="(\d{4}-\d{2}-\d{2}T[^"]+)"/', $html, $matches);

        return array_values($matches[1]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedTimeline(string $type, string $id, array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => $type,
            'auditable_id' => $id,
            'old_values' => ['title' => 'old-title'],
            'new_values' => ['title' => 'Alpha'],
            'changed_fields' => ['title'],
            'user_name' => 'Harness Actor',
            'user_email' => 'actor@example.test',
            'ip_address' => '203.0.113.1',
            'url' => '/posts/' . $id . '/' . $sequence,
            'method' => 'POST',
            'source' => 'http',
            'guard' => 'web',
            'created_at' => '2026-11-25 09:00:00',
        ], $attributes));

        $audit->save();

        return $audit;
    }
}

/**
 * Audited fixture (convention: the model lives in the test file,
 * uniquely named to avoid a redeclaration clash in the shared Feature
 * namespace). The timeline never loads a host row, so no table is required.
 */
class TimelinePost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'timeline_posts';

    /** @var list<string> */
    protected $fillable = ['title'];
}

/**
 * A second audited type, to prove the timeline never widens across types.
 */
class TimelineNote extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'timeline_notes';

    /** @var list<string> */
    protected $fillable = ['title'];
}

/**
 * A controllable {@see TenantResolver} fixture (uniquely named — the Feature
 * namespace already carries TenantIsolationTest's resolver). The static is reset
 * in setUp/tearDown; it never holds a secret.
 */
final class TimelineTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}
