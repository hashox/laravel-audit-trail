<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\RestoreAuditVersion;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Http\Controllers\RestoreAuditController;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\SoftNote;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

/**
 * Tests authorized version rollback, amended by the owner decision of 2026-12-12.
 *
 * Undo semantics (owner: "this not issue delete can not roll back update one
 * also", then "Undo = revert to previous values"): for an `updated` entry the
 * restore target is the entry's captured PRE-change values (`old_values`) — a
 * true undo of the change it recorded — and its post-change `new_values` are
 * the optimistic-lock baseline. The undo proceeds only while the row still
 * holds that baseline, so the latest update is always revertible and a later
 * edit is a conflict, never a silent overwrite. The original "replay
 * new_values" semantics could never undo the most recent change (the row held
 * its own new_values, so the pre-image never matched); this supersedes them.
 *
 * Opt-in/off-by-default; permission + guest denial; POST/CSRF +
 * exact confirmation; approved writable fields only, transactional;
 * New `restored` entry with dashboard source + restored_from; missing
 * record / no captured version / concurrent change → no partial restore.
 *
 * Driver note: `lockForUpdate()` is a real row lock on MySQL/Postgres and an
 * ignored hint on SQLite (the support decision); the conflict evidence here runs on the
 * driver-independent field comparison, the CI matrix exercises the lock.
 */
final class RestoreAuditTest extends TestCase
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

        // Test order must not decide the config: every test starts from the
        // shipped defaults (restore off, Article not observer-registered) and
        // opts in explicitly.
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
    // Opt-in, disabled by default
    // ------------------------------------------------------------------

    public function test_no_restore_route_is_registered_while_disabled(): void
    {
        $this->assertFalse(config('audit-trail.restore.enabled'), 'Restore must default to off.');

        // Default boot: the v1.0 MVP + asset routes, the export route
        // (ships it on), the model-history /
        // user-activity routes and the session-state filter-apply POST route
        // (owner decision 2026-12-12) exist, but no restore route.
        // Scoped to audit-trail.*: the framework's own named routes differ by
        // Laravel version (Laravel 12 registers storage.local /
        // storage.local.upload, Laravel 13 does not), so only the package's
        // surface is comparable across the CI matrix. Same scoping as the other
        // route-inventory guards.
        $names = array_values(array_filter(
            array_keys($this->app['router']->getRoutes()->getRoutesByName()),
            static fn (string $name): bool => str_starts_with($name, 'audit-trail.'),
        ));
        sort($names);
        self::assertSame(['audit-trail.asset', 'audit-trail.diff', 'audit-trail.export', 'audit-trail.filters', 'audit-trail.index', 'audit-trail.model-history', 'audit-trail.show', 'audit-trail.user-activity'], $names);
        self::assertNull($this->app['router']->getRoutes()->getByName('audit-trail.restore'));
    }

    public function test_disabled_restore_cannot_write_even_through_a_host_route(): void
    {
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->mountRestoreRoute();
        $this->actingAsUser();

        // Route exists (host-mounted), but the action re-checks the switch.
        $this->post('/host/restore/' . (string) $entry->id, ['confirm' => 'RESTORE'])->assertForbidden();

        self::assertSame('Alpha', $article->fresh()->title, 'A disabled restore must not touch the record.');
        self::assertSame(0, $this->restoreEntries()->count(), 'A disabled restore must not write an entry.');
    }

    public function test_enabling_the_flag_registers_the_post_restore_route(): void
    {
        $this->bootRestore();
        $route = $this->app['router']->getRoutes()->getByName('audit-trail.restore');

        self::assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        self::assertContains('audit-trail.authorize:restore', $route->gatherMiddleware(), 'per-action permission.');
        self::assertContains('audit-trail.guest', $route->gatherMiddleware(), 'guest read-only floor rides the group.');
    }

    // ------------------------------------------------------------------
    // Authorization
    // ------------------------------------------------------------------

    public function test_guests_are_denied_a_restore(): void
    {
        // Conservative guest pair opens the routes, but a POST is a
        // destructive method the read-only floor never allows.
        $this->bootRestore([
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['127.0.0.1'],
        ]);
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->asGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertForbidden();

        self::assertSame('Alpha', $article->fresh()->title);
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_user_without_the_configured_restore_permission_is_denied(): void
    {
        $this->bootRestore(['permissions.restore' => 'custom.rollback']);
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        Gate::define('custom.rollback', static fn (User $user): bool => false);
        $this->actingAsUser();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertForbidden();

        self::assertSame('Alpha', $article->fresh()->title);
        self::assertSame(0, $this->restoreEntries()->count(), 'A denied submit must write neither side.');
    }

    // ------------------------------------------------------------------
    // Confirmation; CSRF structural in the route test above
    // ------------------------------------------------------------------

    public function test_missing_or_mismatched_confirmation_is_rejected(): void
    {
        $this->bootRestore();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->actingAsUser();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', [])->assertSessionHasErrors('confirm');
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'yes'])->assertSessionHasErrors('confirm');
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'beta'])->assertSessionHasErrors('confirm');

        self::assertSame('Alpha', $article->fresh()->title, 'No confirmation, no restore.');
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_configured_confirmation_phrase_is_the_only_accepted_value(): void
    {
        $this->bootRestore(['restore.confirm_phrase' => 'ROLLBACK']);
        // The row sits at the entry's post-change value (Beta) — the undo
        // baseline the write path verifies — so the latest update is revertible.
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->actingAsUser();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertSessionHasErrors('confirm');
        self::assertSame('Beta', $article->fresh()->title);

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'ROLLBACK'])->assertSessionHas('status');
        self::assertSame('Alpha', $article->fresh()->title, 'The accepted phrase undoes the change back to its previous value.');
    }

    // ------------------------------------------------------------------
    // Writable-field whitelist, transactional write
    // ------------------------------------------------------------------

    public function test_sensitive_and_uncaptured_fields_are_never_written_back(): void
    {
        $this->bootRestore();
        // The row holds the captured post-change state (title Beta): the undo
        // baseline, so the field is revertible to its previous value (Alpha).
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);

        // A hostile/legacy row may name floor fields; the floor and the
        // column whitelist decide, not the entry (a known risk).
        Article::query()->whereKey($article->id)->update(['status' => 'legacy']);
        $entry = $this->seedCapturedVersion(
            $article,
            ['title' => 'Alpha'],
            ['title' => 'Beta', 'password' => 'placeholder-secret', 'api_token' => 'placeholder-token', 'id' => 999]
        );
        $entry->forceFill(['changed_fields' => ['title', 'password', 'api_token', 'id', 'status', 'ghost_column']]);
        $entry->save();

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertSessionHas('status');

        $fresh = $article->fresh();
        $this->assertSame('Alpha', $fresh->title, 'The approved audited field is undone to its previous value.');
        $this->assertSame('legacy', $fresh->status, 'A field the version never captured on both sides stays untouched.');

        $event = $this->restoreEntries()->first();
        self::assertNotNull($event);
        $this->assertSame(['title'], $event->changed_fields, 'Only the undone field is reported.');
        $this->assertSame(['title' => 'Beta'], $event->old_values);
        $this->assertSame(['title' => 'Alpha'], $event->new_values);
        $this->assertArrayNotHasKey('password', (array) $event->new_values);
        $this->assertArrayNotHasKey('api_token', (array) $event->new_values);
    }

    public function test_hidden_and_narrowed_fields_stay_out_of_a_restore(): void
    {
        $this->bootRestore([
            'hidden_fields' => [...AuditConfig::SPEC_DEFAULTS['hidden_fields'], 'body'],
            'include_fields' => ['title'],
        ]);
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha', 'body' => 'Prior body.'], ['title' => 'Beta', 'body' => 'Hidden body.']);
        $this->actingAsUser();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertSessionHas('status');

        $fresh = $article->fresh();
        $this->assertSame('Alpha', $fresh->title, 'The included field is undone to its previous value.');
        $this->assertSame('Original body.', $fresh->body, 'A hidden field is never written back.');

        $event = $this->restoreEntries()->first();
        $this->assertSame(['title'], $event->changed_fields);
        $this->assertArrayNotHasKey('body', (array) $event->new_values);
    }

    public function test_model_owned_columns_are_left_to_the_framework(): void
    {
        $this->bootRestore();
        $article = $this->makeArticle(['title' => 'Beta']);
        $captured = (string) $article->created_at?->format('Y-m-d H:i:s');
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], [
            'title' => 'Beta',
            'id' => 4242,
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
        $entry->forceFill(['changed_fields' => ['title', 'id', 'created_at', 'updated_at']]);
        $entry->save();

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertSessionHas('status');

        $fresh = $article->fresh();
        $this->assertSame('Alpha', $fresh->title, 'The captured field is undone to its previous value.');
        $this->assertSame($article->id, $fresh->id, 'The primary key is never rewritten.');
        $this->assertSame($captured, (string) $fresh->created_at?->format('Y-m-d H:i:s'), 'created_at is not a restorable value.');
        $this->assertNotSame('2020-01-01 00:00:00', (string) $fresh->updated_at?->format('Y-m-d H:i:s'));
        $this->assertSame(['title'], $this->restoreEntries()->first()->changed_fields);
    }

    // ------------------------------------------------------------------
    // The restored event
    // ------------------------------------------------------------------

    public function test_a_successful_restore_records_an_event_referencing_its_source_entry(): void
    {
        $this->bootRestore();
        $actor = $this->actingAsUser();
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        $this->postFromDashboard('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE', 'comment' => 'typo in the bulk edit'])
            ->assertSessionHas('status');

        $this->assertSame('Alpha', $article->fresh()->title, 'The undo reverts the row to its previous value.');

        $event = $this->restoreEntries()->first();
        self::assertNotNull($event, 'The restore itself is a new audit entry.');
        $this->assertSame('restored', $event->event);
        $this->assertSame(Article::class, $event->auditable_type);
        $this->assertSame((string) $article->id, $event->auditable_id);
        $this->assertSame($actor->getKey(), $event->user_id, 'The acting user is recorded through the shared resolver.');

        $reference = (array) ($event->metadata['restored_from'] ?? []);
        $this->assertSame($entry->id, $reference['id'] ?? null);
        $this->assertSame('updated', $reference['event'] ?? null);
        $this->assertSame(Article::class, $reference['subject_type'] ?? null);
        $this->assertSame((string) $article->id, $reference['subject_id'] ?? null);
        $this->assertArrayHasKey('captured_at', $reference);
        $this->assertSame('typo in the bulk edit', $event->metadata['restored_from_comment'] ?? null);

        // Dashboard origin ("Source: audit-trail dashboard") is captured
        // from the live request, not a caller override: an HTTP write to the
        // restore endpoint.
        $this->assertSame('http', $event->source);
        $this->assertSame('POST', $event->method);
        $this->assertStringContainsString('/restore', (string) $event->url);
    }

    // ------------------------------------------------------------------
    // Missing models, non-restorable versions, conflicts
    // ------------------------------------------------------------------

    public function test_an_entry_whose_record_is_gone_produces_no_restore(): void
    {
        $this->bootRestore();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);
        $this->actingAsUser();

        Article::query()->whereKey($article->id)->delete();

        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertNotFound();

        self::assertSame(0, $this->restoreEntries()->count(), 'A missing record writes no entry.');
    }

    public function test_entries_without_a_captured_version_are_refused(): void
    {
        $this->bootRestore();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $this->actingAsUser();

        $cases = [
            'created' => ['created', [], ['title' => 'Beta']],
            'deleted' => ['deleted', ['title' => 'Alpha'], []],
            'custom' => ['custom.action', [], []],
        ];

        foreach ($cases as $label => [$event, $old, $new]) {
            $entry = $this->seedVersion($article, $event, $old, $new);

            $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertStatus(422);

            self::assertSame('Alpha', $article->fresh()->title, "A {$label} entry must not be restorable.");
            self::assertSame(0, $this->restoreEntries()->count(), "A {$label} entry must not write a record.");
        }
    }

    public function test_a_concurrent_change_conflicts_and_writes_nothing(): void
    {
        $this->bootRestore();
        // The row starts at the captured post-change baseline (Beta), so the undo
        // would be valid — until a concurrent writer moves it on.
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        // A later edit leaves the row off this entry's baseline, in a way that is
        // not itself an audited change.
        Article::query()->whereKey($article->id)->update(['title' => 'Gamma']);
        $this->assertSame('Gamma', $article->fresh()->title);

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertStatus(409);

        self::assertSame('Gamma', $article->fresh()->title, 'known risk: an undo never overwrites a later concurrent change.');
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_a_field_captured_on_only_one_side_is_dropped_not_guessed(): void
    {
        $this->bootRestore();
        // `title` is captured on both sides and its baseline (Beta) is the row's
        // current value, so the undo may revert it. `body` was captured with no
        // previous state, so an undo has nothing honest to revert it to and drops
        // it from the write, never guessing or clearing it — even though the entry
        // still lists it among changed_fields (the drop happens at the whitelist).
        $article = $this->makeArticle(['title' => 'Beta', 'body' => 'Original body.']);
        $originalBody = $article->body;
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta', 'body' => 'New body.']);

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertSessionHas('status');

        self::assertSame('Alpha', $article->fresh()->title, 'The field captured on both sides is undone to its previous value.');
        self::assertSame($originalBody, $article->fresh()->body, 'A field with no recorded previous state is dropped, never guessed.');

        $event = $this->restoreEntries()->first();
        self::assertSame(['title'], $event->changed_fields, 'Only the genuinely undone field is reported.');
        self::assertArrayNotHasKey('body', (array) $event->new_values);
    }

    public function test_a_model_write_failure_rolls_the_whole_restore_back(): void
    {
        $this->bootRestore();
        // The row holds the baseline (Beta), so the undo is valid and reaches the
        // model write — where the injected failure fires (reverting title to Alpha).
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        // Simulate a failing write mid-transaction (trigger, constraint,
        // driver error): nothing may survive the rolled-back attempt.
        Article::observe(new FailingWriterObserver());
        $this->actingAsUser();

        try {
            $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE']);
        } catch (Throwable) {
            // The controller renders the probe as a 422; the evidence is state.
        }

        self::assertSame('Beta', $article->fresh()->title, 'A failed model write leaves no partial undo.');
        self::assertSame(0, $this->restoreEntries()->count(), 'The entry is rolled back with the model write.');
    }

    public function test_strict_failure_mode_rolls_back_when_the_entry_write_fails(): void
    {
        $this->bootRestore(['failure.mode' => 'strict']);
        $article = $this->makeArticle(['title' => 'Beta']);
        $entry = $this->seedCapturedVersion($article, ['title' => 'Alpha'], ['title' => 'Beta']);

        $this->app->forgetInstance(AuditStorage::class);
        $this->app->singleton(AuditStorage::class, FailingStorage::class);
        $this->actingAsUser();

        try {
            $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE']);
        } catch (Throwable) {
            // strict surfaces the write failure; the assertion is atomicity.
        }

        self::assertSame('Beta', $article->fresh()->title, 'Strict mode in the queue decision: the model write rolls back with the failed entry.');
        self::assertSame(0, $this->restoreEntries()->count());
    }

    // ------------------------------------------------------------------
    // Deletion rollback (owner decision 2026-12-12, "please add rollback
    // option button(do not use create or if delete is not soft delete no
    // need)") — a `deleted` entry of a soft-deleting subject un-deletes the
    // row; a hard delete and a `created` entry never do.
    //
    // The frozen guard above
    // (test_entries_without_a_captured_version_are_refused) stays valid
    // unchanged: it seeds its `deleted` case on Article, which is NOT
    // soft-deleting, so 422 is still the correct answer there — the refusal
    // simply comes from the un-delete path's soft-delete requirement instead
    // of from assertCapturedVersion().
    // ------------------------------------------------------------------

    public function test_a_soft_deleted_record_is_rolled_back_and_recorded(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $note->delete();

        $entry = $this->deletedEntryFor($note);
        self::assertNotNull($entry, 'A soft delete is captured as a real `deleted` entry.');
        self::assertNull(SoftNote::query()->find($note->id), 'Precondition: the row is trashed.');

        $this->actingAsUser();
        $this->postFromDashboard('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertSessionHas('status', 'restore_ok');

        $recovered = SoftNote::query()->find($note->id);
        self::assertNotNull($recovered, 'The rollback un-deleted the row.');
        self::assertNull($recovered->deleted_at, 'The trash timestamp is what the rollback clears.');
        self::assertSame('Alpha', $recovered->title, 'An un-delete rewrites no captured field value.');

        $restored = $this->restoreEntries();
        self::assertCount(1, $restored, 'Exactly one `restored` entry.');

        /** @var Audit $event */
        $event = $restored->first();
        self::assertSame(SoftNote::class, $event->auditable_type);
        self::assertSame((string) $note->id, (string) $event->auditable_id);

        $provenance = (array) ((array) $event->metadata)['restored_from'];
        self::assertSame((int) $entry->id, (int) $provenance['id'], 'The new entry names the deletion it rolled back.');
        self::assertSame('deleted', (string) $provenance['event']);

        self::assertArrayHasKey('deleted_at', (array) $event->old_values, 'The recorded diff is the trash timestamp.');
        self::assertArrayHasKey('deleted_at', (array) $event->new_values);
        self::assertNull(((array) $event->new_values)['deleted_at'], '... going away.');
    }

    public function test_the_un_delete_writes_no_duplicate_updated_entry(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $note->delete();

        $entry = $this->deletedEntryFor($note);
        $before = Audit::query()->where('auditable_type', SoftNote::class)->count();

        $this->actingAsUser();
        $this->postFromDashboard('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])
            ->assertSessionHas('status');

        // SoftDeletes::restore saves the row, which the observer would
        // otherwise also log as an `updated` entry next to the authoritative
        // `restored` one.
        self::assertSame($before + 1, Audit::query()->where('auditable_type', SoftNote::class)->count(), 'One rollback, one entry.');
        self::assertSame(0, Audit::query()->where('auditable_type', SoftNote::class)->where('event', 'updated')->count());
    }

    public function test_a_non_soft_deleting_subject_is_refused_a_deletion_rollback(): void
    {
        $this->bootRestore();
        $article = $this->makeArticle(['title' => 'Alpha']);
        $entry = $this->seedVersion($article, 'deleted', ['title' => 'Alpha'], []);
        $article->delete();

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertStatus(422);

        self::assertSame(0, $this->restoreEntries()->count());
        self::assertNull(Article::query()->find($article->id), 'Owner: "if delete is not soft delete no need" — a hard-deleted row is never re-created from a snapshot.');
    }

    public function test_a_permanently_deleted_row_cannot_be_rolled_back(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $note->delete();

        $entry = $this->deletedEntryFor($note);
        self::assertNotNull($entry);

        // The subject is soft-deleting, but this particular row was since
        // purged, so there is nothing left to un-delete.
        SoftNote::withTrashed()->whereKey($note->id)->forceDelete();

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertNotFound();

        self::assertSame(0, $this->restoreEntries()->count());
        self::assertNull(SoftNote::withTrashed()->find($note->id), 'No row is fabricated from the captured old_values.');
    }

    public function test_an_already_recovered_row_is_a_conflict(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $note->delete();

        $entry = $this->deletedEntryFor($note);
        self::assertNotNull($entry);

        // Someone else rolled the deletion back first.
        SoftNote::withTrashed()->findOrFail($note->id)->restore();
        self::assertNotNull(SoftNote::query()->find($note->id));

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertStatus(409);

        self::assertSame(0, $this->restoreEntries()->count(), 'A stale deletion writes nothing, exactly like a stale field version.');
    }

    public function test_a_created_entry_is_never_rolled_back(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);

        $entry = Audit::query()
            ->where('event', 'created')
            ->where('auditable_type', SoftNote::class)
            ->where('auditable_id', (string) $note->id)
            ->orderByDesc('id')
            ->first();
        self::assertNotNull($entry, 'The trait-audited create is captured.');

        $this->actingAsUser();
        $this->post('/audit-trail/' . (string) $entry->id . '/restore', ['confirm' => 'RESTORE'])->assertStatus(422);

        self::assertSame(0, $this->restoreEntries()->count());
        self::assertNotNull(SoftNote::query()->find($note->id), 'Owner: "do not use create" — a creation has no prior state, so it is neither rewritten nor removed.');
        self::assertSame('Alpha', SoftNote::query()->findOrFail($note->id)->title);
    }

    public function test_a_field_selection_is_refused_for_a_deletion_rollback(): void
    {
        $this->bootRestore();
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $note->delete();

        $entry = $this->deletedEntryFor($note);
        self::assertNotNull($entry);

        $this->actingAsUser();

        // narrows a captured version; an un-delete writes no field, so
        // a submitted list is refused rather than silently ignored.
        $this->postFromDashboard('/audit-trail/' . (string) $entry->id . '/restore', [
            'confirm' => 'RESTORE',
            'fields' => ['title'],
        ])->assertStatus(422);

        self::assertNull(SoftNote::query()->find($note->id), 'Nothing was un-deleted by a tampered selection.');
        self::assertSame(0, $this->restoreEntries()->count());
    }

    public function test_the_availability_probe_offers_only_entries_that_can_be_rolled_back(): void
    {
        $this->bootRestore();

        // Soft-deleting subject: created (never), soft-deleted (yes).
        $note = $this->makeSoftNote(['title' => 'Alpha']);
        $created = Audit::query()
            ->where('event', 'created')
            ->where('auditable_type', SoftNote::class)
            ->where('auditable_id', (string) $note->id)
            ->orderByDesc('id')
            ->first();
        $note->delete();
        $trashed = $this->deletedEntryFor($note);

        // An `updated` entry whose row still holds the post-change values it
        // produced is offered for undo (owner decision 2026-12-12: "this not
        // issue delete can not roll back update one also"). The probe shares the
        // write path's restorableFields() + undoBaselineMismatch() predicates, so
        // a revertible latest update is advertised exactly where the panel and
        // the POST would accept it.
        $undoable = $this->makeArticle(['title' => 'Gamma']);
        $undoEntry = $this->seedCapturedVersion($undoable, ['title' => 'Beta'], ['title' => 'Gamma']);

        // An `updated` entry whose row no longer holds the captured post-change
        // baseline (the update never applied, or has already been undone) is NOT
        // offered — advertising it would put a doomed control on the row, which
        // the shared undoBaselineMismatch() guard exists precisely to prevent.
        $live = $this->makeArticle(['title' => 'Beta']);
        $liveVersion = $this->seedCapturedVersion($live, ['title' => 'Beta'], ['title' => 'Gamma']);

        // A `deleted` entry on the same non-soft-deleting subject: never
        // offered, whatever the row state (owner: "if delete is not soft
        // delete no need"). The probe skips it before querying any row.
        $hardDeleted = $this->seedVersion($live, 'deleted', ['title' => 'Beta'], []);

        $offers = RestoreAuditVersion::rollbackableIds([$created, $trashed, $undoEntry, $liveVersion, $hardDeleted]);

        self::assertArrayNotHasKey((int) $created->id, $offers, 'Owner: "do not use create".');
        self::assertArrayHasKey((int) $trashed->id, $offers, 'A still-trashed soft delete is rollback-able.');
        self::assertArrayHasKey((int) $undoEntry->id, $offers, 'The latest update, still applied to the row, is offered for undo.');
        self::assertArrayNotHasKey((int) $liveVersion->id, $offers, 'An `updated` entry whose row no longer holds the captured post-change baseline is not offered.');
        self::assertArrayNotHasKey((int) $hardDeleted->id, $offers, 'Owner: "if delete is not soft delete no need".');

        // Recovering the row removes the offer: the list must not keep
        // advertising a rollback that would now conflict.
        SoftNote::withTrashed()->findOrFail($note->id)->restore();

        self::assertArrayNotHasKey(
            (int) $trashed->id,
            RestoreAuditVersion::rollbackableIds([$trashed]),
            'An already recovered row is no longer offered.',
        );

        // A row deleted *again* afterwards is trashed once more, but its
        // current timestamp no longer matches the one this entry captured, so
        // the entry describes a deletion that has already moved on. The probe
        // shares the write path's baseline rule (capturedDeletionMatches) and
        // refuses it, exactly like the 409 the POST would return.
        $again = $this->makeSoftNote(['title' => 'Gamma']);
        $again->delete();
        $againEntry = $this->deletedEntryFor($again);
        self::assertNotNull($againEntry, 'Precondition: the second soft delete is captured.');

        // Move the trash timestamp on without writing a new entry, as a
        // restore-then-delete-again would: still trashed, different baseline.
        SoftNote::withTrashed()->whereKey($again->id)->update(['deleted_at' => '2030-01-01 00:00:00']);

        self::assertArrayNotHasKey(
            (int) $againEntry->id,
            RestoreAuditVersion::rollbackableIds([$againEntry]),
            'A record recovered and deleted again is not offered: the captured trash timestamp no longer matches.',
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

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
     * Enable restore and re-register the package routes — the code-level
     * equivalent of "set restore.enabled, then rebuild the route cache"
     * (mirrors AuditDashboardRoutesTest::rebootPackageRoutes(); refreshNameLookups
     * is required because this runs after the app has booted).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function bootRestore(array $overrides = []): void
    {
        $this->packageConfig(['restore.enabled' => true, ...$overrides]);
        $this->app->forgetInstance(AuditConfig::class);
        $this->app->forgetInstance(AuditStorage::class);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * Host-mounted variant that proves the action's own
     * feature gate independent of package route registration.
     */
    private function mountRestoreRoute(): void
    {
        $router = $this->app['router'];
        $router->post('/host/restore/{audit}', RestoreAuditController::class)
            ->whereNumber('audit')
            ->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:restore'])
            ->name('host.restore');
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * POST as a real dashboard visitor would: a live HTTP exchange. Under
     * PHPUnit the process is a CLI one, so source detection would
     * attribute the request to `console` unless `$_SERVER['REQUEST_METHOD']`
     * marks a live web exchange (RequestSource::hasLiveRequest). Setting it
     * for the duration of one call — never persisting a fabricated value — is
     * the same harness rule AuditCaptureTest applies via bindHttpRequest().
     *
     * @param  array<string, mixed>  $data
     */
    private function postFromDashboard(string $uri, array $data): \Illuminate\Testing\TestResponse
    {
        $had = array_key_exists('REQUEST_METHOD', $_SERVER);
        $previous = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        try {
            return $this->post($uri, $data);
        } finally {
            if ($had) {
                $_SERVER['REQUEST_METHOD'] = $previous;
            } else {
                unset($_SERVER['REQUEST_METHOD']);
            }
        }
    }

    /**
     * An `updated` entry: `old` is the row's current state (the optimistic-lock
     * baseline), `new` the captured version the restore replays.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function seedCapturedVersion(Article $article, array $old, array $new): Audit
    {
        return $this->seedVersion($article, 'updated', $old, $new);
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

    private function restoreEntries(): \Illuminate\Database\Eloquent\Collection
    {
        return Audit::query()->where('event', 'restored')->orderBy('id')->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeSoftNote(array $attributes = []): SoftNote
    {
        static $sequence = 0;

        ++$sequence;

        return SoftNote::query()->create(array_merge([
            'title' => "Harness Note {$sequence}",
            'body' => "Body of note {$sequence}.",
        ], $attributes));
    }

    /**
     * The genuine `deleted` entry the observer wrote for a soft delete —
     * captured rather than seeded, so the rollback is proven against the
     * old_values shape a real host produces (including the trash timestamp).
     */
    private function deletedEntryFor(Model $subject): ?Audit
    {
        return Audit::query()
            ->where('event', 'deleted')
            ->where('auditable_type', $subject::class)
            ->where('auditable_id', (string) $subject->getKey())
            ->orderByDesc('id')
            ->first();
    }
}

/**
 * Storage double for the strict-mode atomicity evidence: throws exactly where
 * The queue decision would surface a write failure to the caller.
 */
class FailingStorage implements AuditStorage
{
    public function write(Audit $audit): void
    {
        throw new QueryException('insert into "audit_logs"', [], new RuntimeException('simulated audit storage failure'));
    }

    public function writeMany(iterable $audits): void
    {
        throw new QueryException('insert into "audit_logs"', [], new RuntimeException('simulated audit storage failure'));
    }

    public function deleteByUser(int|string $userId, ?string $userType = null): int
    {
        return 0;
    }

    public function anonymizeByUser(int|string $userId, ?string $userType = null): int
    {
        return 0;
    }
}

/**
 * Model observer that fails the business write mid-transaction, to prove the
 * restore is atomic (neither the row update nor the entry survives).
 */
class FailingWriterObserver
{
    public function saving(Model $model): void
    {
        // The undo write reverts title to the captured previous value (Alpha);
        // fail exactly there, mid-transaction.
        if ($model->isDirty('title') && $model->getAttribute('title') === 'Alpha') {
            throw new RuntimeException('simulated model write failure mid-restore');
        }
    }
}
