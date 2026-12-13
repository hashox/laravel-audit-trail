<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests restore confirmation + result states wired into
 * both dashboard themes.
 *
 * The `updated` shape follows the owner decision of 2026-12-12 ("Undo = revert
 * to previous values"): the panel offers an undo back to the entry's captured
 * PRE-change values, so the fixtures seed the live row at the post-change
 * baseline the undo verifies against, and the preview shows the value each field
 * reverts to. RestoreAuditVersion::rollbackableIds() is the single source of
 * eligibility for list, panel and write path alike.
 *
 * The control renders only when restore.enabled AND the user passes the
 * restore permission AND the entry describes a restorable version.
 * The affected fields (server-whitelist mirror) and the value each is
 * undone to (the captured previous value) are previewed before
 * confirmation; hidden/excluded/owned columns never appear.
 * The form POSTs to the registered audit-trail.restore route with a
 * CSRF field and the configured confirmation phrase.
 * Success, validation, conflict and missing-record outcomes each render
 * as one translated, role=status/alert region on the detail page.
 * Guests and permission-denied users receive no actionable restore
 * control (no form, no submit) — not even hidden markup with values.
 *
 * Prerequisite owns the write semantics (asserted in RestoreAuditTest,
 * untouched here); this suite proves the presentation contract and that both
 * themes ride the same coded flashes. Double-submit evidence follows the
 * documented conflict design: the second submit is refused with 409 + the
 * translated conflict state, so the outcome is idempotent (one write, one
 * restored entry).
 *
 * Browser-level scenarios (visual render at 375/768/1440px, keyboard-only
 * pass, screen-reader announcement order) are not automatable here — the
 * markup contract they depend on is asserted below.
 */
final class RestoreDashboardTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Deterministic start: shipped defaults, restore off, no per-model
        // narrowing — every test opts in explicitly (mirrors).
        $this->packageConfig([
            'restore.enabled' => false,
            'models' => [],
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
        ]);
    }

    // ------------------------------------------------------------------
    // Feature + permission gating of the control
    // ------------------------------------------------------------------

    public function test_no_restore_control_while_the_feature_is_disabled(): void
    {
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringNotContainsString('at-restore-form-', $html, 'Disabled feature ships no restore UI at all.');
        self::assertStringNotContainsString('Restore version', $html);
    }

    public function test_entries_without_a_restorable_version_get_no_control(): void
    {
        $this->bootRestore();
        $this->actingAsUser();

        $cases = [
            'created' => ['created', [], ['title' => 'Beta']],
            'deleted' => ['deleted', ['title' => 'Alpha'], []],
            'custom' => ['custom.action', [], []],
        ];

        foreach ($cases as $label => [$event, $old, $new]) {
            $article = $this->makeArticle(['title' => 'Alpha']);
            $entry = $this->seedVersion($article, $event, $old, $new);

            $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

            self::assertStringNotContainsString('id="at-restore"', $html, "a {$label} entry must not offer a restore.");
        }
    }

    public function test_the_panel_degrades_to_context_only_without_a_registered_route(): void
    {
        // Config flipped after boot: the restore route was never registered
        // (register_routes ran with enabled=false), but the flag is on — the
        // view must not post to a guessed URI, yet context may show.
        $this->packageConfig(['restore.enabled' => true]);
        $this->actingAsUser();
        // The row holds the entry's post-change baseline (Beta), so the undo is
        // offerable — the degrade is purely about the missing route.
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringContainsString('id="at-restore"', $html, 'The version stays previewable.');
        self::assertStringNotContainsString('at-restore-form-', $html, 'No form may target an unregistered route.');
        self::assertStringNotContainsString('type="submit"', $html, 'No actionable control without the endpoint.');
    }

    // ------------------------------------------------------------------
    // Guests and unauthorized users never see an actionable control
    // ------------------------------------------------------------------

    public function test_guests_receive_no_actionable_restore_control(): void
    {
        $this->bootRestore([
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['127.0.0.1'],
        ]);
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->asGuest();

        $html = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get('/audit-trail/' . (string) $entry->id)
            ->assertOk()
            ->getContent();

        self::assertStringNotContainsString('at-restore-form-', $html, 'No restore form for guests.');
        self::assertStringNotContainsString('type="submit"', $html, 'No actionable restore control for guests.');
        self::assertStringNotContainsString('id="at-restore"', $html, 'The panel itself stays out for guests.');
    }

    public function test_users_without_the_restore_permission_receive_no_control(): void
    {
        $this->bootRestore();
        Gate::define('audit-trail.restore', static fn (User $user): bool => false);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringNotContainsString('at-restore-form-', $html, 'A denied ability removes the control entirely.');
        self::assertStringNotContainsString('Restore version', $html);
    }

    // ------------------------------------------------------------------
    // Confirmation form and preview
    // ------------------------------------------------------------------

    #[DataProvider('themeProvider')]
    public function test_authorized_detail_page_offers_a_confirmed_restore_with_preview(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        // The row holds the captured post-change baseline (Beta) so the undo is
        // offered; the preview then lists the value each field reverts to.
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringContainsString('id="at-restore"', $html, "{$theme}: panel heading.");
        self::assertStringContainsString('Restore version', $html);
        self::assertStringContainsString('/audit-trail/' . (string) $entry->id . '/restore"', $html, 'Posts to the route.');
        self::assertStringContainsString('method="POST"', $html);
        self::assertStringContainsString('name="_token"', $html, 'CSRF field from @csrf (web group).');
        self::assertStringContainsString('name="confirm"', $html, 'Exact-phrase input.');
        self::assertStringContainsString('Type RESTORE exactly', $html, 'Confirmation phrase shown before confirming.');
        // Affected fields + the previous value each is undone, previewed.
        self::assertStringContainsString('Fields that will be reverted', $html);
        self::assertStringContainsString('title', $html);
        self::assertStringContainsString('Alpha', $html);
        self::assertStringContainsString('This undo runs only while the record still holds the change', $html, 'Known risk: stale-version warning.');
        // Theme vocabulary (the theming decision).
        self::assertStringContainsString($vocabulary, $html, "{$theme}: theme-specific control classes present.");
    }

    public function test_hidden_excluded_and_model_owned_fields_never_enter_the_preview(): void
    {
        $this->bootRestore(['hidden_fields' => [...AuditConfig::SPEC_DEFAULTS['hidden_fields'], 'body']]);
        $this->actingAsUser();
        // Row holds the baseline (Beta) so the undo is offered and its preview
        // lists the previous value (Alpha) for the only restorable field.
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], [
            'title' => 'Beta',
            'body' => 'Hidden placeholder body.',
            'password' => 'placeholder-secret',
            'created_at' => '2020-01-01 00:00:00',
        ]);
        $entry->forceFill(['changed_fields' => ['title', 'body', 'password', 'created_at', 'id']]);
        $entry->save();

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();
        // Scoped to the restore preview region — a hidden/excluded value may
        // still legitimately surface in the base Values card / raw JSON, so
        // Is proven against the field list the action would restore.
        $panel = $this->restoreFormRegion($html);

        self::assertStringContainsString('Alpha', $panel, 'The approved field is previewed with the previous value it is undone to.');
        self::assertStringContainsString('title', $panel);
        self::assertStringNotContainsString('Hidden placeholder body.', $panel, 'A hidden value is absent from the preview.');
        self::assertStringNotContainsString('placeholder-secret', $panel, 'An excluded value can never reach the preview.');
        self::assertStringNotContainsString('password', $panel, 'An excluded name is not offered for restore.');
        self::assertStringNotContainsString('created_at', $panel, 'Eloquent-owned columns are not offered.');
        self::assertStringNotContainsString('2020-01-01 00:00:00', $panel, 'Eloquent-owned values are not previewed.');
    }

    public function test_no_form_is_offered_when_the_entry_lists_no_restorable_field(): void
    {
        // Row holds the baseline (Beta), so the undo would be offerable — only the
        // include narrowing empties the restorable subset, which must hide it.
        $article = $this->makeArticle(['title' => 'Beta']);
        $this->bootRestore(['include_fields' => ['totally_other']]);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->actingAsUser();

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringNotContainsString('at-restore-form-', $html, 'A restore that can only be refused is not offered.');
        self::assertStringNotContainsString('id="at-restore"', $html, 'The whole panel stays out — no dead preview list.');
    }

    // ------------------------------------------------------------------
    // Success, validation, conflict, missing-record states
    // ------------------------------------------------------------------

    #[DataProvider('themeProvider')]
    public function test_a_successful_restore_renders_the_translated_success_state(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        // The undo preview is served before the submit — the detail page while
        // the row still holds the captured post-change baseline.
        $before = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();
        self::assertStringContainsString('/audit-trail/' . (string) $entry->id . '/restore"', $before, "{$theme}: form target.");

        // The POST redirects and flashes the coded success state.
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertRedirect()
            ->assertSessionHas('status', 'restore_ok')
            ->assertSessionHas('audit_flash', 'restore_ok');

        self::assertSame('Alpha', $article->fresh()->title, 'owns the write; the flow undid the change to its previous value.');

        // The redirect-borne state rendered on the landing detail page.
        $html = $this->withSession(['audit_flash' => 'restore_ok'])
            ->get('/audit-trail/' . (string) $entry->id)
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('role="status"', $html, "{$theme}: success announces politely.");
        self::assertStringContainsString('data-at-flash="restore_ok"', $html);
        self::assertStringContainsString('Change undone: the record was reverted to the values it held before this change', $html, 'Translated from audit-trail::messages.');
    }

    #[DataProvider('themeProvider')]
    public function test_a_wrong_phrase_renders_an_accessible_validation_state(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        // Row holds the baseline (Beta) so the panel — and thus the error input —
        // renders; a mismatched phrase must leave the record untouched at Beta.
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'wrong'])
            ->assertSessionHasErrors(['confirm' => 'The confirmation phrase does not match. Type the exact phrase required to restore this version.']);
        self::assertSame('Beta', $article->fresh()->title, 'A mismatched phrase undoes nothing.');

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();

        self::assertStringContainsString('data-at-state="invalid"', $html, "{$theme}: the error renders beside the input.");
        self::assertStringContainsString('The confirmation phrase does not match', $html);
        self::assertStringContainsString('aria-describedby="at-restore-confirm-help at-restore-confirm-error"', $html, 'The input references its error.');
        self::assertSame(1, substr_count($html, 'The confirmation phrase does not match'), 'The state is announced exactly once.');
    }

    #[DataProvider('themeProvider')]
    public function test_a_concurrent_change_renders_the_conflict_state(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        // A concurrent writer moves the row off this entry's post-change baseline.
        Article::query()->whereKey($article->id)->update(['title' => 'Gamma']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertStatus(409)
            ->assertSessionHas('audit_flash', 'restore_conflict');

        self::assertSame('Gamma', $article->fresh()->title, 'The conflict wrote nothing.');

        $html = $this->withSession(['audit_flash' => 'restore_conflict'])
            ->get('/audit-trail/' . (string) $entry->id)
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('role="alert"', $html, "{$theme}: the refusal is announced.");
        self::assertStringContainsString('data-at-flash="restore_conflict"', $html);
        self::assertStringContainsString('so the undo was refused. Nothing was overwritten.', $html);
        self::assertStringNotContainsString('at-restore-form-', $html, 'A moved baseline is never re-offered (known risk).');
    }

    #[DataProvider('themeProvider')]
    public function test_a_missing_record_renders_the_translated_missing_state(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);
        Article::query()->whereKey($article->id)->delete();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertNotFound()
            ->assertSessionHas('audit_flash', 'restore_missing');

        $html = $this->withSession(['audit_flash' => 'restore_missing'])
            ->get('/audit-trail/' . (string) $entry->id)
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('data-at-flash="restore_missing"', $html);
        self::assertStringContainsString('The audited record no longer exists; nothing was restored.', $html);
        self::assertStringNotContainsString('at-restore-form-', $html, 'A dead target must not stay actionable.');
    }

    #[DataProvider('themeProvider')]
    public function test_a_refused_restore_renders_the_generic_refusal_state(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        // Restorable by the view's mirror, but every listed field is narrowed
        // out — the action answers 422 "captured no field".
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);
        config(['audit-trail.include_fields' => ['other_column']]);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        $html = $this->withSession(['audit_flash' => 'restore_refused'])
            ->get('/audit-trail/' . (string) $entry->id)
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('data-at-flash="restore_refused"', $html);
        self::assertStringContainsString('This version could not be restored; nothing was changed.', $html);
        self::assertStringNotContainsString('include_fields', $html, '(discipline): no config detail echoed.');
        self::assertSame('Alpha', $article->fresh()->title);
    }

    // ------------------------------------------------------------------
    // Double-submit — documented conflict semantics (QA note)
    // ------------------------------------------------------------------

    public function test_a_double_submit_restores_once_and_reports_the_conflict(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedVersion($article, 'updated', ['title' => 'Alpha'], ['title' => 'Beta']);

        $first = $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE']);
        $first->assertRedirect()->assertSessionHas('status', 'restore_ok');

        $second = $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE']);
        $second->assertStatus(409)->assertSessionHas('audit_flash', 'restore_conflict');

        self::assertSame('Alpha', $article->fresh()->title, 'The documented idempotent outcome: one undo to the previous value, no re-application.');
        self::assertSame(1, Audit::query()->where('event', 'restored')->count(), 'A double submit records exactly one entry.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function themeProvider(): array
    {
        return [
            'tailwind' => ['tailwind', 'class="at-btn at-btn-primary"'],
            'bootstrap' => ['bootstrap', 'form-control form-control-sm'],
        ];
    }

    /**
     * The rendered restore <form> region, so preview assertions stay scoped to
     * the field list the action would restore — a hidden/excluded value may
     * legitimately appear elsewhere on the detail page (Values card, raw JSON).
     */
    private function restoreFormRegion(string $html): string
    {
        $start = strpos($html, 'id="at-restore-form');
        self::assertNotFalse($start, 'Expected a restore confirmation form to render.');
        $end = strpos($html, '</form>', $start);
        self::assertNotFalse($end, 'The restore form region was not closed.');

        return substr($html, $start, $end - $start);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        $config = [];

        foreach ($overrides as $key => $value) {
            data_set($config, $key, $value);
        }

        $this->app['config']->set('audit-trail', array_replace_recursive((array) config('audit-trail'), $config));
    }

    /**
     * Enable restore and re-register the package routes (same seam as
     * bootRestore; AuditGate is forgotten too so the view partial
     * reads a post-flip config snapshot, and ui.theme can ride the overrides).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function bootRestore(array $overrides = []): void
    {
        $this->packageConfig(['restore.enabled' => true, ...$overrides]);
        $this->app->forgetInstance(AuditConfig::class);
        $this->app->forgetInstance(AuditGate::class);
        $this->app->forgetInstance(AuditStorage::class);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function seedVersion(Article $article, string $event, array $old, array $new): Audit
    {
        $audit = Audit::newFromEvent([
            'event' => $event,
            'auditable_type' => $article::class,
            'auditable_id' => (string) $article->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'changed_fields' => array_keys($new ?: $old),
            'source' => 'http',
            'url' => 'http://localhost/audit-trail',
            'method' => 'GET',
            'created_at' => '2026-11-26 08:00:00',
        ]);

        $audit->save();

        return $audit;
    }
}
