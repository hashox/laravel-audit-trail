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
 * Tests restore only selected captured fields
 *
 *
 * Builds on the accepted write semantics and the theme wiring;
 * this suite proves the selection narrows the transactional restore without
 * weakening the permission, confirmation, whitelist or audit-trail guarantees:
 *
 * Only fields present in the payload AND allowed by the restore contract
 * are offered/accepted (the checkbox list mirrors the server whitelist).
 * Unknown, excluded, hidden or non-writable names are rejected — a
 * tampered field list can never widen the write surface.
 * The confirmation (both theme forms) lists the exact selectable fields
 * and the previous values they will be reverted to.
 * The transaction reverts only the selected fields and records exactly
 * those in the new `restored` entry; unselected fields stay unchanged.
 * Permission denial and write conflicts produce no partial change.
 *
 * Owner decision 2026-12-12 ("Undo = revert to previous values") re-oriented the
 * `updated` shape from replaying `new_values` to undoing back to `old_values`, so
 * each fixture below seeds the live row at the captured `new_values` baseline and
 * asserts the selection reverts to `old_values` (see the theming decision's addendum item 7).
 *
 * Driver note: `lockForUpdate()` is a real row lock on MySQL/Postgres and an
 * ignored hint on SQLite (the support decision); conflict evidence runs on the
 * driver-independent field comparison, the CI matrix exercises the lock.
 */
final class SelectedFieldRestoreTest extends TestCase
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
            'failure.mode' => 'report',
            'permissions.restore' => 'audit-trail.restore',
        ]);
    }

    // ------------------------------------------------------------------
    // A selected subset restores only the chosen fields
    // ------------------------------------------------------------------

    public function test_a_single_selected_field_is_restored_and_the_others_stay_untouched(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['title']])
            ->assertRedirect()
            ->assertSessionHas('status', 'restore_ok');

        $fresh = $article->fresh();
        self::assertSame('Alpha', $fresh->title, 'The selected field is reverted to its previous value.');
        self::assertSame('Original body.', $fresh->body, 'An unselected field is never touched.');

        $event = $this->restoreEntries()->first();
        self::assertNotNull($event, 'A selected restore still records one new entry.');
        self::assertSame('restored', $event->event);
        self::assertSame(['title'], $event->changed_fields, 'Only the selected field is reported.');
        self::assertSame(['title' => 'Beta'], $event->old_values, 'The discarded baseline is the post-change value.');
        self::assertSame(['title' => 'Alpha'], $event->new_values, 'The reverted-to value is the pre-change value.');
        self::assertArrayNotHasKey('body', (array) $event->new_values);
    }

    public function test_a_multi_field_selection_restores_each_and_records_exactly_those(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Captured body.', 'status' => 'draft']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.', 'status' => 'draft'],
            ['title' => 'Beta', 'body' => 'Captured body.', 'status' => 'published'],
        );

        // Deliberately submitted out of whitelist order; the recorded list is
        // normalized to the deterministic whitelist order.
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['body', 'title']])
            ->assertSessionHas('status', 'restore_ok');

        $fresh = $article->fresh();
        self::assertSame('Alpha', $fresh->title);
        self::assertSame('Original body.', $fresh->body);
        self::assertSame('draft', $fresh->status, 'The unselected status field is unchanged.');

        $event = $this->restoreEntries()->first();
        self::assertNotNull($event);
        self::assertSame(['title', 'body'], $event->changed_fields);
        // The ordered surface is changed_fields (a JSON array); the restored-value
        // map is compared by members because MySQL stores JSON objects key-sorted.
        self::assertSameJsonMembers(['title' => 'Alpha', 'body' => 'Original body.'], $event->new_values);
        self::assertArrayNotHasKey('status', (array) $event->new_values);
    }

    public function test_an_absent_field_selection_keeps_the_all_field_restore(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Captured body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        // No `fields` key at all = the all-field contract (backward
        // compatible for direct POST callers).
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertSessionHas('status', 'restore_ok');

        $fresh = $article->fresh();
        self::assertSame('Alpha', $fresh->title);
        self::assertSame('Original body.', $fresh->body);
        self::assertSame(['title', 'body'], $this->restoreEntries()->first()->changed_fields);
    }

    public function test_a_selection_is_independent_of_an_unselected_concurrent_change(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Captured body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        // A concurrent writer moves an UNSELECTED field off its baseline; the
        // selected field's baseline still holds, so the partial undo is safe.
        Article::query()->whereKey($article->id)->update(['title' => 'Gamma']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['body']])
            ->assertSessionHas('status', 'restore_ok');

        $fresh = $article->fresh();
        self::assertSame('Original body.', $fresh->body, 'The selected field is reverted to its previous value.');
        self::assertSame('Gamma', $fresh->title, 'An unselected field is left exactly as it was.');
    }

    // ------------------------------------------------------------------
    // The allowlist is authoritative over the submitted names
    // ------------------------------------------------------------------

    public function test_an_unknown_field_in_the_selection_is_rejected_and_writes_nothing(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        // Tamper: mix a valid name with an unknown column.
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['title', 'ghost_column']])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        $fresh = $article->fresh();
        self::assertSame('Alpha', $fresh->title, 'A rejected name means no partial restore.');
        self::assertSame('Original body.', $fresh->body);
        self::assertSame(0, $this->restoreEntries()->count(), 'Nothing is recorded for a refused restore.');
    }

    public function test_an_excluded_or_hidden_field_in_the_selection_is_rejected(): void
    {
        $this->bootRestore(['hidden_fields' => [...AuditConfig::SPEC_DEFAULTS['hidden_fields'], 'body']]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        // `body` is hidden by policy, so it is not in the restorable set and a
        // request for it is refused rather than silently dropped.
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['title', 'body']])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        self::assertSame('Alpha', $article->fresh()->title, 'Refusing one forbidden name refuses the whole write.');
        self::assertSame('Original body.', $article->fresh()->body);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_a_sec2_floor_field_in_the_selection_is_rejected(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        // A hostile/legacy entry names a floor field; the floor decides.
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'password' => 'placeholder-secret'],
            ['title' => 'Beta', 'password' => 'placeholder-secret-2'],
        );
        $entry->forceFill(['changed_fields' => ['title', 'password']]);
        $entry->save();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['password']])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        self::assertSame('Alpha', $article->fresh()->title);
        self::assertSame(0, $this->restoreEntries()->count(), 'An excluded secret field is never written back.');
    }

    public function test_a_field_not_captured_by_the_entry_is_rejected(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha', 'status' => 'draft']);
        // The entry only captured `title`; `status` is fillable but not part of
        // this version, so it is not restorable from it.
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['status']])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        self::assertSame('draft', $article->fresh()->status);
        self::assertSame('Alpha', $article->fresh()->title);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_an_empty_selection_is_refused(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        // Mirrors an all-unchecked form submit (the hidden placeholder yields a
        // single empty string): refused, never a silent all-field restore.
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['']])
            ->assertStatus(422)
            ->assertSessionHas('audit_flash', 'restore_refused');

        self::assertSame('Alpha', $article->fresh()->title);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    // ------------------------------------------------------------------
    // Permission denial and conflicts produce no partial change
    // ------------------------------------------------------------------

    public function test_permission_denial_with_a_selection_writes_nothing(): void
    {
        $this->bootRestore();
        Gate::define('audit-trail.restore', static fn (User $user): bool => false);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['title']])
            ->assertForbidden();

        self::assertSame('Alpha', $article->fresh()->title, 'A denied actor restores nothing.');
        self::assertSame('Original body.', $article->fresh()->body);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_a_conflict_on_a_selected_field_writes_nothing(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        // Move the SELECTED field off its captured baseline → conflict.
        Article::query()->whereKey($article->id)->update(['title' => 'Gamma']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'fields' => ['title']])
            ->assertStatus(409)
            ->assertSessionHas('audit_flash', 'restore_conflict');

        self::assertSame('Gamma', $article->fresh()->title, 'A conflicting restore overwrites nothing.');
        self::assertSame('Original body.', $article->fresh()->body);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_a_mismatched_confirmation_phrase_restores_nothing(): void
    {
        $this->bootRestore();
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'wrong', 'fields' => ['title']])
            ->assertSessionHasErrors('confirm');

        self::assertSame('Alpha', $article->fresh()->title, 'No confirmation phrase, no restore.');
        self::assertSame(0, $this->restoreEntries()->count());
    }

    // ------------------------------------------------------------------
    // Both theme forms offer the selection with the exact fields
    // ------------------------------------------------------------------

    #[DataProvider('themeProvider')]
    public function test_both_theme_forms_offer_a_field_selection_with_captured_values(string $theme, string $vocabulary): void
    {
        $this->bootRestore(['ui.theme' => $theme]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Captured body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Captured body.'],
        );

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();
        $panel = $this->restoreFormRegion($html);

        self::assertStringContainsString('type="checkbox"', $panel, "{$theme}: the fields are selectable.");
        self::assertStringContainsString('name="fields[]"', $panel, "{$theme}: the selection posts as a fields array.");
        self::assertStringContainsString('value="title"', $panel);
        self::assertStringContainsString('value="body"', $panel);
        self::assertStringContainsString('Alpha', $panel, 'The previous value it reverts to is listed beside each field.');
        self::assertStringContainsString('Original body.', $panel);
        self::assertStringContainsString($vocabulary, $html, "{$theme}: theme-specific control classes present.");
    }

    #[DataProvider('themeProvider')]
    public function test_the_preview_never_offers_a_hidden_or_excluded_field_for_selection(string $theme, string $vocabulary): void
    {
        $this->bootRestore([
            'ui.theme' => $theme,
            'hidden_fields' => [...AuditConfig::SPEC_DEFAULTS['hidden_fields'], 'body'],
        ]);
        $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha', 'body' => 'Original body.'],
            ['title' => 'Beta', 'body' => 'Hidden placeholder body.'],
        );

        $html = $this->get('/audit-trail/' . (string) $entry->id)->assertOk()->getContent();
        $panel = $this->restoreFormRegion($html);

        self::assertStringContainsString('value="title"', $panel, 'An allowed field is offered.');
        self::assertStringNotContainsString('value="body"', $panel, 'A hidden field is never offered for selection.');
        self::assertStringNotContainsString('Hidden placeholder body.', $panel, 'A hidden value stays out of the preview.');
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
     * The rendered restore <form> region, so preview/selection assertions stay
     * scoped to the field list the action would restore.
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
     * bootRestore; AuditGate and AuditConfig are forgotten so
     * the view partial reads a post-flip config snapshot and ui.theme rides the
     * overrides).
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
     * An `updated` entry whose selected-field undo is exercised. Under the owner
     * decision of 2026-12-12 ("Undo = revert to previous values") `$new` is the
     * post-change baseline the live row must still hold for the undo to be valid,
     * and `$old` is the pre-change state the selection reverts back to.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function seedCapturedVersion(Article $article, array $old, array $new): Audit
    {
        $audit = Audit::newFromEvent([
            'event' => 'updated',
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

    private function restoreEntries(): \Illuminate\Database\Eloquent\Collection
    {
        return Audit::query()->where('event', 'restored')->orderBy('id')->get();
    }
}
