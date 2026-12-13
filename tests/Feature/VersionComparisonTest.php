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
 * Tests the opt-in two-version comparison of one record's
 * audit entries (v1.2).
 *
 * Both selected entries must be the same auditable type + record id; the
 * two versions are oriented chronologically no matter the pick order.
 * The comparison shows added, removed and modified fields with safe old /
 * new formatting; unchanged fields are omitted.
 * Masking, the hidden-field floor, localization and long-value behavior
 * are IDENTICAL to the normal diff view (same AuditPresenter path).
 * Permission and tenant scope are checked for BOTH entries: the mode
 * re-checks the `view_detail` gate (a comparison reveals values, so it is
 * never a wider door than the diff page) and loads both ids through one
 * record + tenant scoped query.
 * Invalid, missing and cross-record selections return a clear 404; an
 * unselected landing and a too-few-versions record are clear 200 states.
 *
 * The comparison is reached with `?view=compare&from=X&to=Y` on the SAME
 * `audit-trail.model-history` route (no second URI, no second permission), so
 * this suite deliberately re-asserts the authorization / type / record /
 * tenant guarantees *through* the compare mode rather than trusting them: a
 * view mode must never be a wider door than the view it alternates with.
 *
 * known risk "one selected entry bypasses tenant checks": closed structurally
 * and proven — both ids come from ONE forRecord() + tenant scoped load, so a
 * cross-record or cross-tenant id is simply absent (404), never trusted.
 *
 * known risk "non-adjacent versions mistaken for a direct transition": the two
 * labeled version cards plus the rendered scope note state exactly which two
 * entries are compared and that intermediate entries are folded into the result.
 *
 * Browser-level QA (adjacent / non-adjacent selection at mobile
 * and desktop widths in both themes) is asserted here at the HTTP / markup
 * contract level; the manual visual pass is reported as not-run in the handoff.
 */
final class VersionComparisonTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The comparison reads the real audit table, so the publishable consumer
        // stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'UTC']);
        CompareTenantResolver::$current = null;
    }

    protected function tearDown(): void
    {
        // A static the tenant test flips; never leak it into another test.
        CompareTenantResolver::$current = null;

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Opt-in reachability (goal: a view mode of the SAME authorized route)
    // ------------------------------------------------------------------

    public function test_the_comparison_is_opt_in_on_the_model_history_route(): void
    {
        $this->actingAsUser();
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        // Default: the table view, unchanged — no comparison markup.
        $table = $this->get($this->historyUrl(ComparePost::class, '7'))->assertOk()->getContent();
        self::assertStringNotContainsString('at-compare-table', $table, 'The comparison is opt-in: the default view stays the table.');
        self::assertStringNotContainsString('at-compare-picker', $table);

        // Opted in without a selection: the picker + prompt, never a 404.
        $compare = $this->get($this->compareUrl(ComparePost::class, '7'))->assertOk()->getContent();
        self::assertStringContainsString('at-compare-picker', $compare);
        self::assertStringContainsString('at-compare-prompt', $compare);
        self::assertStringContainsString('Choose two versions of this record', $compare);
        self::assertStringContainsString('<input type="hidden" name="view" value="compare">', $compare, 'The picker keeps the comparison selected on submit.');
    }

    public function test_an_unknown_view_value_stays_on_the_default_table(): void
    {
        $this->actingAsUser();
        $this->seedCompare(ComparePost::class, '7');

        // Strict one-word vocabulary: anything else is the table, never a 500
        // and never a view-name oracle. An array value is rejected the same way.
        foreach (['?view=COMPARE', '?view=../../etc', '?view%5B%5D=compare'] as $suffix) {
            $html = $this->get($this->historyUrl(ComparePost::class, '7') . $suffix)->assertOk()->getContent();
            self::assertStringNotContainsString('at-compare-picker', $html, $suffix . ' must not select the comparison.');
        }
    }

    // ------------------------------------------------------------------
    // Added / removed / modified with safe formatting; unchanged omitted
    // ------------------------------------------------------------------

    public function test_comparing_two_versions_shows_added_removed_and_modified_fields(): void
    {
        $this->actingAsUser();

        // Base (earlier) captured headline + a field the target no longer has;
        // target (later) changed headline, added intro_price, kept the marker.
        $base = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-20 09:00:00',
            'event' => 'created',
            'new_values' => [
                'headline' => 'Alpha',
                'unchanged_marker' => 'same',
                'discontinued_flag' => 'legacy',
            ],
        ]);
        $target = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-21 09:00:00',
            'event' => 'updated',
            'new_values' => [
                'headline' => 'Beta',
                'unchanged_marker' => 'same',
                'intro_price' => 99,
            ],
        ]);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        self::assertStringContainsString('at-compare-table', $html, 'The difference table renders.');

        // Modified: headline Alpha -> Beta, both sides shown safely.
        self::assertStringContainsString('at-diff-modified', $html);
        self::assertStringContainsString('headline', $html);
        self::assertStringContainsString('Alpha', $html);
        self::assertStringContainsString('Beta', $html);
        self::assertStringContainsString('Modified', $html, 'The kind is text, never color alone.');

        // Added: intro_price had no value in the base version.
        self::assertStringContainsString('at-diff-added', $html);
        self::assertStringContainsString('intro_price', $html);
        self::assertStringContainsString('Added', $html);

        // Removed: discontinued_flag has no value in the target version.
        self::assertStringContainsString('at-diff-removed', $html);
        self::assertStringContainsString('discontinued_flag', $html);
        self::assertStringContainsString('Removed', $html);

        // A field whose captured value is identical is NOT a difference.
        self::assertStringNotContainsString('unchanged_marker', $html, 'Only real differences render.');
    }

    // ------------------------------------------------------------------
    // Same type + record id; chronological orientation regardless of order
    // ------------------------------------------------------------------

    public function test_the_two_versions_are_oriented_chronologically_regardless_of_pick_order(): void
    {
        $this->actingAsUser();

        $base = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-20 09:00:00',
            'new_values' => ['headline' => 'Alpha'],
        ]);
        $target = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-21 09:00:00',
            'new_values' => ['headline' => 'Beta'],
        ]);

        // Pick order reversed (from = newer, to = older): the controller still
        // makes the earlier-captured entry the base ("old") side, so the table's
        // data attributes name base -> target no matter how they were selected.
        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $target->id, 'to' => $base->id]))
            ->assertOk()->getContent();

        self::assertStringContainsString('data-at-compare-from="' . $base->id . '"', $html, 'The earlier version is the base side.');
        self::assertStringContainsString('data-at-compare-to="' . $target->id . '"', $html, 'The later version is the target side.');
        self::assertStringContainsString('at-compare-version-compare_base', $html);
        self::assertStringContainsString('at-compare-version-compare_target', $html);
    }

    // ------------------------------------------------------------------
    // Risk — non-adjacent versions are not mistaken for a direct transition
    // ------------------------------------------------------------------

    public function test_non_adjacent_versions_render_with_a_scope_note(): void
    {
        $this->actingAsUser();

        $v1 = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-18 09:00:00', 'new_values' => ['stage' => 'one']]);
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-19 09:00:00', 'new_values' => ['stage' => 'two']]);
        $v3 = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00', 'new_values' => ['stage' => 'three']]);

        // Compare v1 <-> v3, skipping the entry between them.
        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $v1->id, 'to' => $v3->id]))
            ->assertOk()->getContent();

        self::assertStringContainsString('at-compare-table', $html);
        self::assertStringContainsString('data-at-compare-from="' . $v1->id . '"', $html);
        self::assertStringContainsString('data-at-compare-to="' . $v3->id . '"', $html);
        self::assertStringContainsString('one', $html);
        self::assertStringContainsString('three', $html);

        // The scope note states that intermediate entries are folded in, not
        // shown as separate steps — the mitigation for the known risk.
        self::assertStringContainsString('at-compare-note', $html);
        self::assertStringContainsString('Changes made by entries between them are included in the result', $html);
    }

    // ------------------------------------------------------------------
    // Masking / hidden floor / localization / long value match the diff view
    // ------------------------------------------------------------------

    public function test_hidden_and_excluded_fields_never_appear_in_the_comparison(): void
    {
        $this->actingAsUser();

        // A host that (wrongly) let secrets into the stored payload still cannot
        // surface them: displayNewValues applies the floor, and
        // the comparison consumes only that sanitized state.
        $base = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-20 09:00:00',
            'new_values' => ['headline' => 'Alpha', 'password' => 'PLACEHOLDER_OLD', 'api_token' => 'PLACEHOLDER_TOKEN_OLD'],
        ]);
        $target = $this->seedCompare(ComparePost::class, '7', [
            'created_at' => '2026-11-21 09:00:00',
            'new_values' => ['headline' => 'Beta', 'password' => 'PLACEHOLDER_NEW', 'api_token' => 'PLACEHOLDER_TOKEN_NEW'],
        ]);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        // The legitimate difference still renders.
        self::assertStringContainsString('headline', $html);
        self::assertStringContainsString('Beta', $html);

        // Neither the hidden/excluded field name nor any placeholder value leaks.
        self::assertStringNotContainsString('password', $html);
        self::assertStringNotContainsString('api_token', $html);
        self::assertStringNotContainsString('PLACEHOLDER_OLD', $html);
        self::assertStringNotContainsString('PLACEHOLDER_NEW', $html);
        self::assertStringNotContainsString('PLACEHOLDER_TOKEN_OLD', $html);
        self::assertStringNotContainsString('PLACEHOLDER_TOKEN_NEW', $html);
    }

    public function test_a_long_value_uses_the_expandable_treatment_like_the_diff_view(): void
    {
        $this->actingAsUser();

        // > LIST_TRUNCATE (120) plain-text chars with a distinctive tail beyond
        // the clip, so the assertion proves the FULL value survives in <details>.
        $long = str_repeat('lorem ipsum dolor sit amet ', 8) . 'TAIL_MARKER_XYZ';
        self::assertGreaterThan(120, mb_strlen($long));

        $base = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00', 'new_values' => ['body' => 'short']]);
        $target = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00', 'new_values' => ['body' => $long]]);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        self::assertStringContainsString('at-diff-long', $html, 'The long value gets the expandable treatment.');
        self::assertStringContainsString('at-diff-long-full', $html);
        self::assertStringContainsString('TAIL_MARKER_XYZ', $html, 'The full value is available in the expanded region.');
    }

    public function test_the_comparison_uses_localized_labels_not_hardcoded_english(): void
    {
        $this->actingAsUser();

        $base = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00', 'new_values' => ['headline' => 'Alpha']]);
        $target = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00', 'new_values' => ['headline' => 'Beta']]);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        // Every label resolves from the frozen audit-trail::messages.* namespace.
        foreach ([
            'Field differences',   // compare_differences
            'Base version',        // compare_base
            'Target version',      // compare_target
            'Old Value',           // old_value (shared with the diff view)
            'New Value',           // new_value (shared with the diff view)
        ] as $label) {
            self::assertStringContainsString($label, $html, 'Localized label present: ' . $label);
        }
    }

    // ------------------------------------------------------------------
    // Permission + tenant scope are checked for BOTH entries
    // ------------------------------------------------------------------

    public function test_guest_is_redirected_to_login(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->seedCompare(ComparePost::class, '7');

        $this->asGuest();
        $this->get($this->compareUrl(ComparePost::class, '7'))->assertRedirect('/login');
    }

    public function test_a_denied_view_ability_forbids_the_comparison(): void
    {
        $this->seedCompare(ComparePost::class, '7');

        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();

        // The route's `authorize:view` middleware + the FormRequest both enforce
        // the same gate the table and timeline carry.
        $this->get($this->compareUrl(ComparePost::class, '7'))->assertForbidden();
    }

    public function test_a_denied_view_detail_ability_forbids_the_comparison_but_not_the_table(): void
    {
        $base = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $target = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        // Allowed the list/history (`view` undefined => permitted) but denied
        // entry detail: the comparison reveals per-field values, so it must be
        // gated by `view_detail` exactly like the diff page (goal: "comparison
        // cannot become an alternate data-exposure path").
        Gate::define('audit-trail.view-detail', static fn (): bool => false);
        $this->actingAsUser();

        $this->get($this->historyUrl(ComparePost::class, '7'))->assertOk();
        $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))->assertForbidden();
    }

    public function test_both_selected_entries_must_be_within_the_callers_tenant(): void
    {
        $this->actingAsUser();
        $this->enableTenancy();

        $mineBase = $this->seedCompare(ComparePost::class, '7', ['tenant_id' => 'acme', 'created_at' => '2026-11-20 09:00:00', 'new_values' => ['headline' => 'Acme One'], 'url' => '/acme/1']);
        $mineTarget = $this->seedCompare(ComparePost::class, '7', ['tenant_id' => 'acme', 'created_at' => '2026-11-21 09:00:00', 'new_values' => ['headline' => 'Acme Two'], 'url' => '/acme/2']);
        $theirs = $this->seedCompare(ComparePost::class, '7', ['tenant_id' => 'globex', 'created_at' => '2026-11-21 12:00:00', 'new_values' => ['headline' => 'Globex Secret'], 'url' => '/globex/1']);
        $this->asTenant('acme');

        // Both in-scope: the comparison renders and offers only acme versions.
        $ok = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $mineBase->id, 'to' => $mineTarget->id]))
            ->assertOk()->getContent();
        self::assertStringContainsString('Acme One', $ok);
        self::assertStringContainsString('Acme Two', $ok);
        self::assertStringNotContainsString('/globex/1', $ok, 'Another tenant\'s entry is never offered as a picker option.');
        self::assertStringNotContainsString('Globex Secret', $ok);

        // One entry belongs to another tenant (a known risk): it is absent from
        // the single scoped load, so the selection is invalid -> 404, never a
        // 403 existence oracle (the API-and-tenant decision).
        $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $mineBase->id, 'to' => $theirs->id]))->assertNotFound();
        $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $theirs->id, 'to' => $mineTarget->id]))->assertNotFound();
    }

    public function test_a_null_scope_caller_is_denied_when_isolation_is_on(): void
    {
        $this->actingAsUser();
        $this->enableTenancy();
        $this->seedCompare(ComparePost::class, '7', ['tenant_id' => 'acme']);

        // The API-and-tenant decision: fail closed rather than silently showing null-tenant
        // rows only — identical to the table and timeline views.
        $this->asTenant(null);
        $this->get($this->compareUrl(ComparePost::class, '7'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Invalid / missing / cross-record selections are a clear 404
    // ------------------------------------------------------------------

    public function test_a_cross_record_selection_returns_404(): void
    {
        $this->actingAsUser();

        $mine = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $sibling = $this->seedCompare(ComparePost::class, '8', ['created_at' => '2026-11-21 09:00:00']);

        // An entry from a different record id is not part of this record's
        // scoped set, so it cannot be compared against one that is.
        $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $mine->id, 'to' => $sibling->id]))->assertNotFound();
    }

    public function test_a_cross_type_selection_returns_404(): void
    {
        $this->actingAsUser();

        $post = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $note = $this->seedCompare(CompareNote::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        // The same numeric id under a different auditable type is a
        // different record and must never be compared across types.
        $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $post->id, 'to' => $note->id]))->assertNotFound();
    }

    public function test_a_missing_or_malformed_selection_returns_404(): void
    {
        $this->actingAsUser();
        $mine = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);

        // A supplied-but-unparseable or nonexistent id is an invalid selection.
        foreach ([
            ['from' => $mine->id, 'to' => 999999],
            ['from' => 'abc', 'to' => $mine->id],
            ['from' => '-5', 'to' => $mine->id],
            ['from' => '0', 'to' => $mine->id],
            ['from' => '1.5', 'to' => $mine->id],
            ['from' => '999999999999999999999999', 'to' => $mine->id],
        ] as $query) {
            $this->get($this->compareUrl(ComparePost::class, '7', $query))->assertNotFound();
        }

        // An ARRAY selection is not a scalar id: it degrades to "not chosen yet"
        // (the 200 picker prompt) rather than an error, matching the strict
        // one-word discipline the timeline applies to `?view[]=timeline`.
        $this->get($this->compareUrl(ComparePost::class, '7') . '&from%5B%5D=1&to%5B%5D=2')->assertOk();
    }

    public function test_a_non_audited_type_returns_the_same_generic_404(): void
    {
        $this->actingAsUser();
        $this->seedCompare(Article::class, '1');

        // Article is a real Eloquent model but is NOT audited, so it 404s exactly
        // like a nonsense name — the compare mode adds no second resolution path
        // that could echo the class (reused verbatim).
        $response = $this->get($this->compareUrl(Article::class, '1'))->assertNotFound();
        self::assertStringNotContainsString(Article::class, $response->getContent());

        $missing = $this->get($this->compareUrl('App\\Models\\TotallyMissing', '1'))->assertNotFound();
        self::assertStringNotContainsString('TotallyMissing', $missing->getContent());
    }

    // ------------------------------------------------------------------
    // Clear 200 states for an unselected landing / too few versions
    // ------------------------------------------------------------------

    public function test_a_record_with_fewer_than_two_versions_renders_a_clear_state(): void
    {
        $this->actingAsUser();
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);

        $html = $this->get($this->compareUrl(ComparePost::class, '7'))->assertOk()->getContent();

        self::assertStringContainsString('at-compare-few', $html);
        self::assertStringContainsString('does not have two versions to compare yet', $html);
        self::assertStringNotContainsString('at-compare-table', $html, 'No difference table is claimed for a single version.');
    }

    public function test_two_identical_versions_report_no_visible_difference(): void
    {
        $this->actingAsUser();

        $base = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00', 'new_values' => ['headline' => 'Same']]);
        $target = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00', 'new_values' => ['headline' => 'Same']]);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        self::assertStringContainsString('at-compare-same', $html);
        self::assertStringContainsString('no visible differences', $html);
        self::assertStringNotContainsString('at-compare-row', $html, 'Identical versions produce no difference rows.');
    }

    // ------------------------------------------------------------------
    // Tailwind and Bootstrap are semantically equivalent
    // ------------------------------------------------------------------

    public function test_tailwind_and_bootstrap_comparisons_are_semantically_equivalent(): void
    {
        $this->actingAsUser();

        // Non-adjacent pair (base = v1, target = v3) with a skipped v2 between
        // them, so this proves "non-adjacent versions in both themes" directly.
        $base = $this->seedCompare(ComparePost::class, '45', ['created_at' => '2026-11-18 09:00:00', 'event' => 'created', 'user_name' => 'Ada Lovelace', 'new_values' => ['headline' => 'Alpha']]);
        $this->seedCompare(ComparePost::class, '45', ['created_at' => '2026-11-19 09:00:00', 'event' => 'updated', 'user_name' => 'Skipped Middle', 'new_values' => ['headline' => 'MIDDLE_ONLY']]);
        $target = $this->seedCompare(ComparePost::class, '45', ['created_at' => '2026-11-21 09:00:00', 'event' => 'updated', 'user_name' => 'Manager', 'new_values' => ['headline' => 'Beta', 'intro_price' => 99]]);

        $query = ['from' => $base->id, 'to' => $target->id];

        $tailwind = $this->get($this->compareUrl(ComparePost::class, '45', $query))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $tailwind);

        $bootstrap = $this->withTheme('bootstrap')->get($this->compareUrl(ComparePost::class, '45', $query))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $bootstrap);

        foreach ([$tailwind, $bootstrap] as $html) {
            // Same structure and same data, computed once by the controller.
            self::assertStringContainsString('at-compare-table', $html);
            self::assertStringContainsString('data-at-compare-from="' . $base->id . '"', $html);
            self::assertStringContainsString('data-at-compare-to="' . $target->id . '"', $html);
            self::assertStringContainsString('History for ComparePost #45', $html);
            self::assertStringContainsString('at-diff-modified', $html);
            self::assertStringContainsString('at-diff-added', $html);
            self::assertStringContainsString('headline', $html);
            self::assertStringContainsString('intro_price', $html);
            self::assertStringContainsString('Alpha', $html);
            self::assertStringContainsString('Beta', $html);
            self::assertStringContainsString('Ada Lovelace', $html);
            self::assertStringContainsString('Manager', $html);

            // The scope note renders in both themes (known risk mitigation),
            // and the skipped middle version is NOT part of the two-version
            // comparison — only the two selected entries are loaded.
            self::assertStringContainsString('at-compare-note', $html);
            self::assertStringNotContainsString('MIDDLE_ONLY', $html, 'A non-selected intermediate version never leaks into the comparison.');
        }
    }

    public function test_bootstrap_renders_the_picker_prompt_state(): void
    {
        $this->actingAsUser();
        $this->withTheme('bootstrap');
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        $html = $this->get($this->compareUrl(ComparePost::class, '7'))->assertOk()->getContent();

        self::assertStringContainsString('data-at-theme="bootstrap"', $html);
        self::assertStringContainsString('at-compare-prompt', $html);
    }

    // ------------------------------------------------------------------
    // Parity — each compared version links to its own detail + diff views
    // ------------------------------------------------------------------

    public function test_each_compared_version_links_to_its_own_detail_and_diff_views(): void
    {
        $this->actingAsUser();

        $base = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-20 09:00:00']);
        $target = $this->seedCompare(ComparePost::class, '7', ['created_at' => '2026-11-21 09:00:00']);

        $html = $this->get($this->compareUrl(ComparePost::class, '7', ['from' => $base->id, 'to' => $target->id]))
            ->assertOk()->getContent();

        foreach ([$base, $target] as $audit) {
            self::assertStringContainsString($this->entryRoute('show', $audit->id), $html, 'Detail link present (-parity).');
            self::assertStringContainsString($this->entryRoute('diff', $audit->id), $html, 'Diff link present (-parity).');
        }

        self::assertStringContainsString('View details', $html);
        self::assertStringContainsString('Diff', $html);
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
            'audit-trail.tenant.resolver' => CompareTenantResolver::class,
            'audit-trail.tenant.column' => 'tenant_id',
            'audit-trail.tenant.include_null' => false,
        ]);

        $this->app->forgetInstance(TenantResolver::class);
        $this->app->forgetInstance(AuditConfig::class);
    }

    private function asTenant(int|string|null $tenant): void
    {
        CompareTenantResolver::$current = $tenant;
    }

    private function historyUrl(string $type, string|int $id, array $query = []): string
    {
        $url = route('audit-trail.model-history', ['type' => $type, 'id' => $id]);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function compareUrl(string $type, string|int $id, array $query = []): string
    {
        return $this->historyUrl($type, $id, ['view' => 'compare'] + $query);
    }

    private function entryRoute(string $name, int|string $id): string
    {
        return route('audit-trail.' . $name, ['audit' => $id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedCompare(string $type, string $id, array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => $type,
            'auditable_id' => $id,
            'old_values' => ['headline' => 'old-headline'],
            'new_values' => ['headline' => 'Alpha'],
            'changed_fields' => ['headline'],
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
 * namespace). The comparison never loads a host row, so no table is required.
 */
class ComparePost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'compare_posts';

    /** @var list<string> */
    protected $fillable = ['headline'];
}

/**
 * A second audited type, to prove the comparison never widens across types.
 */
class CompareNote extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'compare_notes';

    /** @var list<string> */
    protected $fillable = ['headline'];
}

/**
 * A controllable {@see TenantResolver} fixture (uniquely named — the Feature
 * namespace already carries TenantIsolationTest's and AuditTimelineTest's
 * resolvers). The static is reset in setUp/tearDown; it never holds a secret.
 */
final class CompareTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}
