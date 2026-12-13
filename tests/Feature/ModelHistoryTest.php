<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * Tests model record history pages (`/model/{type}/{id}`), added in v1.1.
 *
 * History is scoped to the exact auditable type + record id; another
 * record's or another type's entries never leak into the page.
 * An invalid, non-existent, non-model or non-audited `{type}` returns a
 * single generic 404 that never echoes the supplied class name.
 * Login + the `view` gate are enforced; search, sorting, pagination and
 * the record-scoped empty state are server-driven through
 * seam (an audited record with no entries is a 200 empty state, not 404).
 * Every entry links to its authorized detail and diff views.
 * The Tailwind and Bootstrap themes render equivalent real history data.
 *
 * The record history reads only the `audit_logs` table (the controller never
 * loads the underlying model row — a deleted record's history is preserved), so
 * the audited fixture {@see HistoryPost} needs no table and no persisted rows:
 * its `Auditable` trait is what makes `{type}` resolvable. Audit rows are seeded
 * straight through {@see Audit::newFromEvent()} with the exact FQCN the write
 * path stores (`$model::class`, per BuildAuditPayload), which is what
 * {@see \Hashox\AuditTrail\Queries\AuditLogQuery::forRecord()} matches.
 *
 * Browser-level QA (opening a record with many/no events, a
 * non-audited class, another authorization scope) is asserted here at the HTTP
 * contract level; the manual visual pass is reported as not-run in the handoff.
 */
final class ModelHistoryTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The history page reads the real audit table, so the publishable
        // consumer stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function tearDown(): void
    {
        // Relation::$morphMap / $requireMorphMap are process-global statics that
        // Testbench's per-test application refresh does NOT reset. The morph-alias
        // test registers an alias, so clear it (and any enforcement) here — a
        // leaked map would otherwise make later tests resolve morphs differently.
        Relation::requireMorphMap(false);
        Relation::$morphMap = [];

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Route registration
    // ------------------------------------------------------------------

    public function test_model_history_route_registers_with_expected_uri_and_view_permission(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('audit-trail.model-history');

        self::assertNotNull($route, 'The model-history route must register by default.');
        self::assertSame('audit-trail/model/{type}/{id}', $route->uri());
        self::assertContains('audit-trail.authorize:view', $route->middleware(), 'The view ability guards the record history.');
        self::assertSame(['type', 'id'], $route->parameterNames());
    }

    // ------------------------------------------------------------------
    // Scoped to the exact type + record id
    // ------------------------------------------------------------------

    public function test_history_shows_only_the_requested_record_and_never_a_sibling(): void
    {
        $this->actingAsUser();

        // Two entries for the requested record…
        $mineA = $this->seedHistory(HistoryPost::class, '7', ['user_name' => 'Alice', 'created_at' => '2026-11-25 09:00:00']);
        $mineB = $this->seedHistory(HistoryPost::class, '7', ['user_name' => 'Aaron', 'created_at' => '2026-11-25 10:00:00']);
        // …one for a different id of the same type, and one for another type.
        $otherId = $this->seedHistory(HistoryPost::class, '8', ['user_name' => 'Mallory']);
        $otherType = $this->seedHistory(HistoryNote::class, '7', ['user_name' => 'Trudy']);

        $html = $this->get($this->historyUrl(HistoryPost::class, '7'))->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 2 of 2 entries', $html, 'Only the two entries of this exact record are counted.');
        self::assertStringContainsString($this->route('show', $mineA->id), $html);
        self::assertStringContainsString($this->route('show', $mineB->id), $html);
        self::assertStringNotContainsString($this->route('show', $otherId->id), $html, 'A sibling record id must not leak.');
        self::assertStringNotContainsString($this->route('show', $otherType->id), $html, 'A different auditable type must not leak.');
        self::assertStringNotContainsString('Mallory', $html, 'A sibling record id\'s actor must not render.');
        self::assertStringNotContainsString('Trudy', $html, 'A different type\'s actor must not render.');
    }

    public function test_history_heading_and_type_show_the_resolved_record(): void
    {
        $this->actingAsUser();
        $this->seedHistory(HistoryPost::class, '42');

        $html = $this->get($this->historyUrl(HistoryPost::class, '42'))->assertOk()->getContent();

        self::assertStringContainsString('History for HistoryPost #42', $html, 'The page names the exact record.');
        self::assertStringContainsString(HistoryPost::class, $html, 'The resolved audited type is shown to the authorized viewer.');
        self::assertStringContainsString('id="at-history-heading"', $html);
    }

    // ------------------------------------------------------------------
    // Invalid / non-audited types 404 without leaking class details
    // ------------------------------------------------------------------

    public function test_non_audited_model_type_returns_a_generic_404(): void
    {
        $this->actingAsUser();
        $this->seedHistory(Article::class, '1');

        $response = $this->get($this->historyUrl(Article::class, '1'))->assertNotFound();

        // Article is a real Eloquent model but is NOT audited (no trait, not in
        // the config map, no observer), so it must 404 exactly like a nonsense
        // name — and the reason must never surface the class.
        self::assertStringNotContainsString(Article::class, $response->getContent());
        self::assertStringNotContainsString('not audited', strtolower($response->getContent()));
    }

    public function test_nonexistent_class_returns_a_generic_404(): void
    {
        $this->actingAsUser();

        $response = $this->get($this->historyUrl('App\\Models\\TotallyMissing', '1'))->assertNotFound();

        self::assertStringNotContainsString('TotallyMissing', $response->getContent(), 'The supplied name is never echoed back.');
    }

    public function test_non_model_class_returns_a_generic_404(): void
    {
        $this->actingAsUser();

        // A real, loadable class that is not an Eloquent model must not resolve.
        $this->get($this->historyUrl(\stdClass::class, '1'))->assertNotFound();
        $this->get($this->historyUrl(AuditConfig::class, '1'))->assertNotFound();
    }

    public function test_morph_alias_resolves_to_the_audited_class(): void
    {
        $this->actingAsUser();
        Relation::morphMap(['post' => HistoryPost::class]);

        // The write path stores the FQCN; the alias on the URL resolves back to
        // it, so an aliased link reaches the same record's history.
        $audit = $this->seedHistory(HistoryPost::class, '5', ['url' => '/posts/5/a']);

        $html = $this->get($this->historyUrl('post', '5'))->assertOk()->getContent();

        self::assertStringContainsString('History for HistoryPost #5', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
    }

    // ------------------------------------------------------------------
    // Permission, pagination, search, empty state
    // ------------------------------------------------------------------

    public function test_guest_is_redirected_to_login(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->seedHistory(HistoryPost::class, '7');
        $this->asGuest();

        // The shipped default middleware keeps `auth` (safe default).
        $this->get($this->historyUrl(HistoryPost::class, '7'))->assertRedirect('/login');
    }

    public function test_denied_view_ability_forbids_the_history_page(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();
        $this->seedHistory(HistoryPost::class, '7');

        $this->get($this->historyUrl(HistoryPost::class, '7'))->assertForbidden();
    }

    public function test_pagination_is_record_scoped_and_keeps_the_active_query(): void
    {
        $this->actingAsUser();

        $this->seedHistory(HistoryPost::class, '7', ['url' => '/posts/7/a', 'created_at' => '2026-11-25 09:00:00']);
        $this->seedHistory(HistoryPost::class, '7', ['url' => '/posts/7/b', 'created_at' => '2026-11-25 10:00:00']);
        $this->seedHistory(HistoryPost::class, '7', ['url' => '/posts/7/c', 'created_at' => '2026-11-25 11:00:00']);
        // A sibling that would inflate the count if scoping leaked.
        $this->seedHistory(HistoryPost::class, '8', ['url' => '/posts/8/z']);

        $first = $this->get($this->historyUrl(HistoryPost::class, '7', ['per_page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 2 of 3 entries', $first);
        self::assertStringContainsString('<nav class="at-pager" aria-label="Pagination">', $first);
        self::assertStringContainsString('aria-current="page"', $first);
        self::assertStringContainsString('rel="next"', $first);

        $second = $this->get($this->historyUrl(HistoryPost::class, '7', ['per_page' => 2, 'page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 3 to 3 of 3 entries', $second);
        self::assertStringContainsString('rel="prev"', $second);
    }

    public function test_search_narrows_within_the_single_record(): void
    {
        $this->actingAsUser();

        $alice = $this->seedHistory(HistoryPost::class, '7', ['user_name' => 'Alice', 'url' => '/posts/7/a']);
        $bob = $this->seedHistory(HistoryPost::class, '7', ['user_name' => 'Bob', 'url' => '/posts/7/b']);

        $html = $this->get($this->historyUrl(HistoryPost::class, '7', ['search' => 'Alice']))->assertOk()->getContent();

        self::assertStringContainsString($this->route('show', $alice->id), $html);
        self::assertStringNotContainsString($this->route('show', $bob->id), $html, 'Search narrows server-side within the record.');
        self::assertStringContainsString('value="Alice"', $html, 'The active search term is echoed back.');
    }

    public function test_audited_record_with_no_entries_renders_the_empty_state_not_a_404(): void
    {
        $this->actingAsUser();

        // The type is audited, but this record id has no history yet.
        $html = $this->get($this->historyUrl(HistoryPost::class, '999'))->assertOk()->getContent();

        self::assertStringContainsString('No audit history has been recorded for this record yet.', $html);
        self::assertStringNotContainsString('Showing 1 to', $html, 'No counts are claimed for an empty record.');
        self::assertStringContainsString('History for HistoryPost #999', $html, 'The record identity still renders.');
    }

    // ------------------------------------------------------------------
    // Every entry links to its detail + diff views
    // ------------------------------------------------------------------

    public function test_each_entry_links_to_its_authorized_detail_and_diff_views(): void
    {
        $this->actingAsUser();

        $a = $this->seedHistory(HistoryPost::class, '7', ['url' => '/posts/7/a']);
        $b = $this->seedHistory(HistoryPost::class, '7', ['url' => '/posts/7/b']);

        $html = $this->get($this->historyUrl(HistoryPost::class, '7'))->assertOk()->getContent();

        foreach ([$a, $b] as $audit) {
            self::assertStringContainsString($this->route('show', $audit->id), $html, 'Detail link present.');
            self::assertStringContainsString($this->route('diff', $audit->id), $html, 'Diff link present.');
        }

        self::assertStringContainsString('View details', $html);
        self::assertStringContainsString('Diff', $html);
    }

    // ------------------------------------------------------------------
    // Tailwind and Bootstrap render equivalent real data
    // ------------------------------------------------------------------

    public function test_tailwind_and_bootstrap_render_equivalent_history(): void
    {
        $this->actingAsUser();
        $audit = $this->seedHistory(HistoryPost::class, '7', ['user_name' => 'Alice']);

        $tailwind = $this->get($this->historyUrl(HistoryPost::class, '7'))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $tailwind);

        $bootstrap = $this->withTheme('bootstrap')->get($this->historyUrl(HistoryPost::class, '7'))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $bootstrap);

        // The same real record data renders in both themes: identity,
        // the entry's actor, and the detail + diff links.
        foreach ([$tailwind, $bootstrap] as $html) {
            self::assertStringContainsString('History for HistoryPost #7', $html);
            self::assertStringContainsString(HistoryPost::class, $html);
            self::assertStringContainsString('Alice', $html);
            self::assertStringContainsString($this->route('show', $audit->id), $html);
            self::assertStringContainsString($this->route('diff', $audit->id), $html);
        }
    }

    public function test_bootstrap_renders_the_record_scoped_empty_state(): void
    {
        $this->actingAsUser();
        $this->withTheme('bootstrap');

        $html = $this->get($this->historyUrl(HistoryPost::class, '123'))->assertOk()->getContent();

        self::assertStringContainsString('data-at-theme="bootstrap"', $html);
        self::assertStringContainsString('No audit history has been recorded for this record yet.', $html);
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

    private function historyUrl(string $type, string|int $id, array $query = []): string
    {
        $url = route('audit-trail.model-history', ['type' => $type, 'id' => $id]);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function route(string $name, int|string $id): string
    {
        return route('audit-trail.' . $name, ['audit' => $id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedHistory(string $type, string $id, array $attributes = []): Audit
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
 * Audited fixture (convention: the model lives in the test file). It
 * uses the {@see Auditable} trait so `{type}` resolves through the trait opt-in
 * path; the record-history page never loads a row, so no table is required.
 */
class HistoryPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'history_posts';

    /** @var list<string> */
    protected $fillable = ['title'];
}

/**
 * A second audited type, to prove history never widens across types.
 */
class HistoryNote extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'history_notes';

    /** @var list<string> */
    protected $fillable = ['title'];
}
