<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * Tests user activity pages (the `/user/{id}/audit-activity` concept, v1.1).
 *
 * Activity is scoped by user id, polymorphic user type and optional
 * guard; another identity's entries never leak into the page.
 * Equal ids of different guards or different user models remain
 * distinct pages.
 * The cached actor label (`user_name`) stays usable after the
 * related user is deleted; the page never loads the user row.
 * Permissions, pagination, filters/search and the empty state match
 * model history (same seam, same `view` ability, same 200-empty
 * vs generic-404 split).
 * Guest/system labels are not treated as authenticated user
 * identities: carry a null user_id, so they can never match
 * the concrete-user_id actor scope, and a non-numeric `{id}` such as
 * "guest"/"system" 404s at the door.
 *
 * Like model history, the page reads only the `audit_logs` table, so the
 * actor fixture classes ({@see ActivityAdmin}, {@see ActivityMember}) need no
 * table and no persisted rows — they only need to be Eloquent models so the
 * `{type}` segment resolves. Audit rows are seeded straight through
 * {@see Audit::newFromEvent()} with the exact `user_type` FQCN the write path
 * stores, which is what {@see \Hashox\AuditTrail\Queries\AuditLogQuery::forUser()}
 * matches.
 *
 * Browser-level QA (opening both guards' pages side by side,
 * deleting the user and re-opening) is asserted here at the HTTP contract
 * level; the manual visual pass is reported as not-run in the handoff.
 */
final class UserActivityTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The activity page reads the real audit table, so the publishable
        // consumer stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function tearDown(): void
    {
        // Relation::$morphMap / $requireMorphMap are process-global statics that
        // Testbench's per-test application refresh does NOT reset. The morph-alias
        // test registers an alias, so clear it (and any enforcement) here.
        Relation::requireMorphMap(false);
        Relation::$morphMap = [];

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Route registration
    // ------------------------------------------------------------------

    public function test_user_activity_route_registers_with_expected_uri_and_view_permission(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('audit-trail.user-activity');

        self::assertNotNull($route, 'The user-activity route must register by default.');
        self::assertSame('audit-trail/user/{type}/{id}', $route->uri());
        self::assertContains('audit-trail.authorize:view', $route->middleware(), 'The view ability guards the activity page.');
        self::assertSame(['type', 'id'], $route->parameterNames());
    }

    // ------------------------------------------------------------------
    // Scoped by user id + polymorphic user type (+ optional guard)
    // ------------------------------------------------------------------

    public function test_activity_shows_only_the_requested_identity(): void
    {
        $this->actingAsUser();

        // Two entries for the requested identity…
        $mineA = $this->seedActivity(ActivityAdmin::class, 7, ['user_name' => 'Alice', 'created_at' => '2026-11-25 09:00:00']);
        $mineB = $this->seedActivity(ActivityAdmin::class, 7, ['user_name' => 'Alice', 'created_at' => '2026-11-25 10:00:00']);
        // …one for a different id of the same type, and one for another type
        // with the SAME id (the collision case).
        $otherId = $this->seedActivity(ActivityAdmin::class, 8, ['user_name' => 'Mallory']);
        $otherType = $this->seedActivity(ActivityMember::class, 7, ['user_name' => 'Trudy']);

        $html = $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertOk()->getContent();

        self::assertStringContainsString('Showing 1 to 2 of 2 entries', $html, 'Only the two entries of this exact identity are counted.');
        self::assertStringContainsString($this->route('show', $mineA->id), $html);
        self::assertStringContainsString($this->route('show', $mineB->id), $html);
        self::assertStringNotContainsString($this->route('show', $otherId->id), $html, 'A sibling user id must not leak.');
        self::assertStringNotContainsString($this->route('show', $otherType->id), $html, 'A different user type must not leak.');
        self::assertStringNotContainsString('Mallory', $html, 'A sibling id\'s actor must not render.');
        self::assertStringNotContainsString('Trudy', $html, 'A different user type\'s actor must not render.');
    }

    public function test_activity_heading_and_identity_show_the_resolved_actor(): void
    {
        $this->actingAsUser();
        $this->seedActivity(ActivityAdmin::class, 42, ['user_name' => 'Alice']);

        $html = $this->get($this->activityUrl(ActivityAdmin::class, 42))->assertOk()->getContent();

        self::assertStringContainsString('Activity for Alice', $html, 'The page names the actor by the cached label.');
        self::assertStringContainsString(ActivityAdmin::class, $html, 'The resolved actor type is shown to the authorized viewer.');
        self::assertStringContainsString('id="at-activity-heading"', $html);
    }

    // ------------------------------------------------------------------
    // Equal ids across guards / user models stay distinct
    // ------------------------------------------------------------------

    public function test_equal_ids_under_different_guards_are_separate_pages_and_narrowable(): void
    {
        $this->actingAsUser();

        // The QA note scenario: equal user ids under web and admin guards.
        $webRow = $this->seedActivity(ActivityAdmin::class, 7, ['guard' => 'web', 'user_name' => 'Web Alice', 'url' => '/posts/7/web']);
        $adminRow = $this->seedActivity(ActivityAdmin::class, 7, ['guard' => 'admin', 'user_name' => 'Admin Alice', 'url' => '/posts/7/admin']);

        // Without ?guard both rows belong to the same identity (the guard only
        // narrows; of one user are one activity stream)…
        $all = $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 2 of 2 entries', $all);
        self::assertStringContainsString($this->route('show', $webRow->id), $all);
        self::assertStringContainsString($this->route('show', $adminRow->id), $all);

        // …and with ?guard each page shows exactly its own guard's rows.
        $web = $this->get($this->activityUrl(ActivityAdmin::class, 7, ['guard' => 'web']))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $web);
        self::assertStringContainsString($this->route('show', $webRow->id), $web);
        self::assertStringNotContainsString($this->route('show', $adminRow->id), $web, 'The admin-guard row must not leak into the web page.');
        self::assertStringContainsString('Guard:', $web, 'The active guard narrowing is surfaced.');
        self::assertStringContainsString('web', $web);

        $admin = $this->get($this->activityUrl(ActivityAdmin::class, 7, ['guard' => 'admin']))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $admin);
        self::assertStringContainsString($this->route('show', $adminRow->id), $admin);
        self::assertStringNotContainsString($this->route('show', $webRow->id), $admin, 'The web-guard row must not leak into the admin page.');
    }

    public function test_equal_ids_of_different_user_models_never_merge(): void
    {
        $this->actingAsUser();

        $adminRow = $this->seedActivity(ActivityAdmin::class, 7, ['user_name' => 'Admin Alice']);
        $memberRow = $this->seedActivity(ActivityMember::class, 7, ['user_name' => 'Member Alice']);

        $admin = $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertOk()->getContent();
        self::assertStringContainsString($this->route('show', $adminRow->id), $admin);
        self::assertStringNotContainsString($this->route('show', $memberRow->id), $admin, 'Equal id, different user model: distinct page.');

        $member = $this->get($this->activityUrl(ActivityMember::class, 7))->assertOk()->getContent();
        self::assertStringContainsString($this->route('show', $memberRow->id), $member);
        self::assertStringNotContainsString($this->route('show', $adminRow->id), $member, 'Equal id, different user model: distinct page.');
    }

    public function test_morph_alias_resolves_to_the_actor_class(): void
    {
        $this->actingAsUser();
        Relation::morphMap(['member' => ActivityMember::class]);

        // A host with enforceMorphMap() stores the alias as user_type; the
        // alias on the URL resolves back to the FQCN and matches the row.
        $audit = $this->seedActivity(ActivityMember::class, 5, ['user_name' => 'Member Bob']);

        $html = $this->get($this->activityUrl('member', 5))->assertOk()->getContent();

        self::assertStringContainsString('Activity for Member Bob', $html);
        self::assertStringContainsString($this->route('show', $audit->id), $html);
    }

    // ------------------------------------------------------------------
    // Invalid identities 404 generically, like model history
    // ------------------------------------------------------------------

    public function test_nonexistent_class_returns_a_generic_404(): void
    {
        $this->actingAsUser();

        $response = $this->get($this->activityUrl('App\\Models\\TotallyMissingUser', 1))->assertNotFound();

        self::assertStringNotContainsString('TotallyMissingUser', $response->getContent(), 'The supplied name is never echoed back.');
    }

    public function test_non_model_class_returns_a_generic_404(): void
    {
        $this->actingAsUser();

        // A real, loadable class that is not an Eloquent model must not resolve.
        $this->get($this->activityUrl(\stdClass::class, 1))->assertNotFound();
        $this->get($this->activityUrl(AuditConfig::class, 1))->assertNotFound();
    }

    public function test_malformed_id_returns_a_generic_404(): void
    {
        $this->actingAsUser();

        // user_id is an unsigned big-int column; a non-numeric id can
        // never match an identity — including label words: a
        // "guest"/"system" URL is not an authenticated user identity.
        $this->get($this->activityUrl(ActivityAdmin::class, 'guest'))->assertNotFound();
        $this->get($this->activityUrl(ActivityAdmin::class, 'system'))->assertNotFound();
        $this->get($this->activityUrl(ActivityAdmin::class, '7-OR-1'))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Cached identity survives user deletion
    // ------------------------------------------------------------------

    public function test_cached_label_remains_after_the_related_user_is_deleted(): void
    {
        $this->actingAsUser();

        // A REAL user row, deleted afterwards: the activity page reads only
        // the denormalized columns and must keep working.
        $user = $this->makeUser(['name' => 'Deleted Alice', 'email' => 'deleted-alice@example.test']);
        $audit = $this->seedActivity(User::class, $user->id, [
            'user_name' => 'Deleted Alice',
            'user_email' => 'deleted-alice@example.test',
        ]);

        $before = $this->get($this->activityUrl(User::class, $user->id))->assertOk()->getContent();
        self::assertStringContainsString('Activity for Deleted Alice', $before);

        $userId = $user->id;
        $user->delete();
        self::assertNull(User::query()->find($userId), 'The related user row is really gone.');

        $after = $this->get($this->activityUrl(User::class, $userId))->assertOk()->getContent();
        self::assertStringContainsString('Activity for Deleted Alice', $after, 'The cached label survives the deletion.');
        self::assertStringContainsString('deleted-alice@example.test', $after, 'The cached email renders too.');
        self::assertStringContainsString($this->route('show', $audit->id), $after);
    }

    // ------------------------------------------------------------------
    // Guest/system rows are not authenticated user identities
    // ------------------------------------------------------------------

    public function test_guest_and_system_rows_never_appear_in_an_actor_scope(): void
    {
        $this->actingAsUser();

        // No identity at all (null user_id/user_type), presented as
        // Guest/System on the list page via. The actor scope requires a
        // concrete user_id, so these can never match it — regardless of
        // how close their other columns look to the requested identity.
        $guestRow = $this->seedActivity(ActivityAdmin::class, null, ['user_id' => null, 'user_type' => null, 'user_name' => null, 'guard' => null, 'source' => 'http', 'url' => '/guest-row-marker']);
        $systemRow = $this->seedActivity(ActivityAdmin::class, null, ['user_id' => null, 'user_type' => null, 'user_name' => null, 'guard' => null, 'source' => 'console', 'url' => '/system-row-marker']);
        // The one real authenticated identity row that must render.
        $real = $this->seedActivity(ActivityAdmin::class, 9, ['user_name' => 'Real Alice', 'created_at' => '2026-11-25 09:00:00']);

        $html = $this->get($this->activityUrl(ActivityAdmin::class, 9))->assertOk()->getContent();

        self::assertStringNotContainsString('/guest-row-marker', $html, 'A guest row can never match a concrete user_id scope.');
        self::assertStringNotContainsString('/system-row-marker', $html, 'A system row can never match a concrete user_id scope.');
        self::assertStringNotContainsString($this->route('show', $guestRow->id), $html);
        self::assertStringNotContainsString($this->route('show', $systemRow->id), $html);
        self::assertStringContainsString('Activity for Real Alice', $html, 'The real identity heading renders.');
        self::assertStringContainsString($this->route('show', $real->id), $html);
        self::assertStringContainsString('Showing 1 to 1 of 1 entries', $html, 'Only the single identity row is counted.');
    }

    // ------------------------------------------------------------------
    // Permission, pagination, search, empty state (model-history parity)
    // ------------------------------------------------------------------

    public function test_guest_is_redirected_to_login(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->seedActivity(ActivityAdmin::class, 7);
        $this->asGuest();

        // The shipped default middleware keeps `auth` (safe default).
        $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertRedirect('/login');
    }

    public function test_denied_view_ability_forbids_the_activity_page(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();
        $this->seedActivity(ActivityAdmin::class, 7);

        $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertForbidden();
    }

    public function test_pagination_is_identity_scoped_and_keeps_the_active_query(): void
    {
        $this->actingAsUser();

        $this->seedActivity(ActivityAdmin::class, 7, ['url' => '/posts/7/a', 'created_at' => '2026-11-25 09:00:00']);
        $this->seedActivity(ActivityAdmin::class, 7, ['url' => '/posts/7/b', 'created_at' => '2026-11-25 10:00:00']);
        $this->seedActivity(ActivityAdmin::class, 7, ['url' => '/posts/7/c', 'created_at' => '2026-11-25 11:00:00']);
        // A sibling identity that would inflate the count if scoping leaked.
        $this->seedActivity(ActivityAdmin::class, 8, ['url' => '/posts/8/z']);

        $first = $this->get($this->activityUrl(ActivityAdmin::class, 7, ['per_page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 1 to 2 of 3 entries', $first);
        self::assertStringContainsString('aria-current="page"', $first);
        self::assertStringContainsString('rel="next"', $first);

        $second = $this->get($this->activityUrl(ActivityAdmin::class, 7, ['per_page' => 2, 'page' => 2]))->assertOk()->getContent();
        self::assertStringContainsString('Showing 3 to 3 of 3 entries', $second);
        self::assertStringContainsString('rel="prev"', $second);
    }

    public function test_search_narrows_within_the_single_identity(): void
    {
        $this->actingAsUser();

        $hit = $this->seedActivity(ActivityAdmin::class, 7, ['url' => '/zeppelin-only-match']);
        $miss = $this->seedActivity(ActivityAdmin::class, 7, ['url' => '/posts/7/b']);

        $html = $this->get($this->activityUrl(ActivityAdmin::class, 7, ['search' => 'zeppelin']))->assertOk()->getContent();

        self::assertStringContainsString($this->route('show', $hit->id), $html);
        self::assertStringNotContainsString($this->route('show', $miss->id), $html, 'Search narrows server-side within the identity.');
        self::assertStringContainsString('value="zeppelin"', $html, 'The active search term is echoed back.');
    }

    public function test_identity_with_no_entries_renders_the_empty_state_not_a_404(): void
    {
        $this->actingAsUser();

        // The type resolves, but this identity has no activity yet.
        $html = $this->get($this->activityUrl(ActivityAdmin::class, 999))->assertOk()->getContent();

        self::assertStringContainsString('No audit activity has been recorded for this user yet.', $html);
        self::assertStringNotContainsString('Showing 1 to', $html, 'No counts are claimed for an empty identity.');
        self::assertStringContainsString('Activity for #999', $html, 'With no cached label the heading degrades to the id.');
    }

    // ------------------------------------------------------------------
    // Both themes render equivalent real activity data
    // ------------------------------------------------------------------

    public function test_tailwind_and_bootstrap_render_equivalent_activity(): void
    {
        $this->actingAsUser();
        $audit = $this->seedActivity(ActivityAdmin::class, 7, ['user_name' => 'Alice', 'auditable_type' => Article::class, 'auditable_id' => '3']);

        $tailwind = $this->get($this->activityUrl(ActivityAdmin::class, 7))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $tailwind);

        $bootstrap = $this->withTheme('bootstrap')->get($this->activityUrl(ActivityAdmin::class, 7))->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $bootstrap);

        // The same real identity data renders in both themes: heading, type
        // line, the touched record and the detail + diff links.
        foreach ([$tailwind, $bootstrap] as $html) {
            self::assertStringContainsString('Activity for Alice', $html);
            self::assertStringContainsString(ActivityAdmin::class, $html);
            self::assertStringContainsString('Article', $html, 'The touched model renders per row.');
            self::assertStringContainsString($this->route('show', $audit->id), $html);
            self::assertStringContainsString($this->route('diff', $audit->id), $html);
        }
    }

    public function test_bootstrap_renders_the_actor_scoped_empty_state(): void
    {
        $this->actingAsUser();
        $this->withTheme('bootstrap');

        $html = $this->get($this->activityUrl(ActivityAdmin::class, 123))->assertOk()->getContent();

        self::assertStringContainsString('data-at-theme="bootstrap"', $html);
        self::assertStringContainsString('No audit activity has been recorded for this user yet.', $html);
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

    private function activityUrl(string $type, string|int $id, array $query = []): string
    {
        $url = route('audit-trail.user-activity', ['type' => $type, 'id' => $id]);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function route(string $name, int|string $id): string
    {
        return route('audit-trail.' . $name, ['audit' => $id]);
    }

    /**
     * Seed one identity row. `$userId === null` produces
     * guest/system-shaped row (no identity); overrides win over the defaults.
     *
     * @param  class-string<Model>|string  $userType
     * @param  array<string, mixed>  $attributes
     */
    private function seedActivity(string $userType, int|string|null $userId, array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => Article::class,
            'auditable_id' => (string) $sequence,
            'old_values' => ['title' => 'old-title'],
            'new_values' => ['title' => 'Alpha'],
            'changed_fields' => ['title'],
            'user_id' => $userId,
            'user_type' => $userId === null ? null : $userType,
            'user_name' => $userId === null ? null : 'Harness Actor',
            'user_email' => $userId === null ? null : 'actor@example.test',
            'ip_address' => '203.0.113.1',
            'url' => '/activity/' . $sequence,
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
 * Actor fixtures (convention: the models live in the test file). They
 * are plain Eloquent models — deliberately NOT audited — to prove the bounded
 * decision that the `{type}` segment does not require the audited allow-list:
 * an actor class need not be an audited subject. No table is required because
 * the activity page never loads a user row.
 */
class ActivityAdmin extends Model
{
    /** @var string */
    protected $table = 'activity_admins';
}

/**
 * A second actor type with colliding ids, to prove identity never merges
 * across user models.
 */
class ActivityMember extends Model
{
    /** @var string */
    protected $table = 'activity_members';
}
