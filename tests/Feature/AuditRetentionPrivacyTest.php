<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Admin;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests retention pruning and privacy erasure
 *
 *
 * Shipped defaults (disabled / 90 / daily / empty keep-list); cutoff
 * semantics + keep_forever_models protection; schedule registration gated
 * on retention.enabled; delete vs anonymize erasure scoped to one
 * identity. (docs) is asserted by content review, not a unit test.
 *
 * Schedule registration is a booted callback. The negative tests assert
 * the REAL cold-boot state (defaults register nothing; a runtime flip after
 * boot registers nothing — the same boot-time-only invariant the route layer
 * enforces). The positive tests re-invoke the provider's
 * registerRetentionSchedule() against a freshly-forgotten Schedule singleton
 * after setting config, which is exactly what a cold boot with that config
 * does (the library has no artisan binary and the framework Schedule is only
 * rebuilt on demand — see referenceExpression()/pruneEventsAfterRegistration).
 *
 * Commands run through Artisan::call / the console Kernel; --force mirrors the
 * scheduler's non-interactive invocation, while the unattended tests pass
 * --no-interaction and NO --force to prove nothing is deleted unconfirmed.
 */
final class AuditRetentionPrivacyTest extends TestCase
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
        // shipped retention defaults and opts in explicitly.
        $this->packageConfig([
            'retention.enabled' => false,
            'retention.days' => 90,
            'retention.keep_forever_models' => [],
            'retention.schedule' => 'daily',
        ]);
    }

    // ------------------------------------------------------------------
    // Retention defaults to disabled, 90 days, daily schedule
    // ------------------------------------------------------------------

    public function test_retention_ships_disabled_with_90_days_and_a_daily_schedule(): void
    {
        $shipped = require __DIR__ . '/../../config/audit-trail.php';

        self::assertFalse($shipped['retention']['enabled'], 'Pruning must default to disabled.');
        self::assertSame(90, $shipped['retention']['days']);
        self::assertSame('daily', $shipped['retention']['schedule']);
        self::assertSame([], $shipped['retention']['keep_forever_models']);

        // Drift guard: the runtime defaults agree with the shipped file and
        // the frozen SPEC_DEFAULTS map.
        foreach (['retention.enabled', 'retention.days', 'retention.keep_forever_models', 'retention.schedule'] as $key) {
            self::assertSame(
                AuditConfig::SPEC_DEFAULTS[$key],
                config('audit-trail.' . $key),
                "Runtime default of {$key} drifted from the documented contract default.",
            );
        }
    }

    // ------------------------------------------------------------------
    // Pruning respects the cutoff and keep_forever_models
    // ------------------------------------------------------------------

    public function test_prune_deletes_only_rows_strictly_before_the_cutoff(): void
    {
        // QA scenario: records immediately before, exactly at, and after the
        // 90-day cutoff. "Older than X days" is a strict `<`, so the
        // row exactly at the cutoff is inside the retention window.
        $cutoff = Carbon::now()->subDays(90);
        $before = $this->seedAuditRow(['created_at' => $cutoff->copy()->subMinute()->format('Y-m-d H:i:s')]);
        $at = $this->seedAuditRow(['created_at' => $cutoff->format('Y-m-d H:i:s')]);
        $after = $this->seedAuditRow(['created_at' => $cutoff->copy()->addMinute()->format('Y-m-d H:i:s')]);
        $recent = $this->seedAuditRow();

        Artisan::call('audit-trail:prune', ['--force' => true]);

        $this->assertAuditRowGone($before, 'A row older than the cutoff must be pruned.');
        self::assertTrue(Audit::query()->whereKey($at->id)->exists(), 'A row exactly at the cutoff stays (strictly-older rule).');
        self::assertTrue(Audit::query()->whereKey($after->id)->exists());
        self::assertTrue(Audit::query()->whereKey($recent->id)->exists());
        self::assertSame(3, Audit::query()->count());
    }

    public function test_prune_honors_the_days_option_over_configured_retention(): void
    {
        $this->packageConfig(['retention.days' => 90]);
        $old = $this->seedAuditRow(['created_at' => Carbon::now()->subDays(45)->format('Y-m-d H:i:s')]);
        $newer = $this->seedAuditRow(['created_at' => Carbon::now()->subDays(15)->format('Y-m-d H:i:s')]);

        // "custom retention days": a 30-day run reaches the 45-day row
        // the 90-day config would have kept, but not the 15-day one.
        Artisan::call('audit-trail:prune', ['--days' => '30', '--force' => true]);

        $this->assertAuditRowGone($old);
        self::assertTrue(Audit::query()->whereKey($newer->id)->exists());
    }

    public function test_prune_never_touches_keep_forever_models(): void
    {
        $this->packageConfig(['retention.days' => 30, 'retention.keep_forever_models' => [Article::class]]);
        $stale = Carbon::now()->subDays(365)->format('Y-m-d H:i:s');

        $protected = $this->seedAuditRow(['auditable_type' => Article::class, 'created_at' => $stale]);
        $prunable = $this->seedAuditRow(['auditable_type' => Admin::class, 'created_at' => $stale]);

        Artisan::call('audit-trail:prune', ['--force' => true]);

        self::assertTrue(
            Audit::query()->whereKey($protected->id)->exists(),
            'Keep_forever_models rows survive any cutoff.',
        );
        $this->assertAuditRowGone($prunable, 'Non-protected stale rows still prune.');
    }

    public function test_prune_rejects_a_non_positive_or_non_integer_window(): void
    {
        $row = $this->seedAuditRow(['created_at' => Carbon::now()->subYear()->format('Y-m-d H:i:s')]);

        foreach ([['--days' => '0'], ['--days' => '-5'], ['--days' => 'abc']] as $params) {
            self::assertSame(1, Artisan::call('audit-trail:prune', $params + ['--force' => true]));
            self::assertTrue(Audit::query()->whereKey($row->id)->exists(), 'An invalid window must delete nothing.');
        }

        $this->packageConfig(['retention.days' => 0]);
        self::assertSame(1, Artisan::call('audit-trail:prune', ['--force' => true]));
        self::assertTrue(Audit::query()->whereKey($row->id)->exists());
    }

    public function test_prune_without_force_never_deletes_in_an_unattended_run(): void
    {
        $row = $this->seedAuditRow(['created_at' => Carbon::now()->subYear()->format('Y-m-d H:i:s')]);

        // The scheduler and CI pipes are non-interactive: without --force the
        // confirmation defaults to "no", so the irreversible delete aborts.
        $output = $this->artisanUnattended('audit-trail:prune');

        self::assertStringContainsString('aborted', $output);
        self::assertTrue(Audit::query()->whereKey($row->id)->exists(), 'Known risk: no accidental unattended deletion.');
    }

    // ------------------------------------------------------------------
    // The schedule registers only when retention is enabled
    // ------------------------------------------------------------------

    public function test_no_prune_schedule_is_registered_by_default(): void
    {
        self::assertFalse((bool) config('audit-trail.retention.enabled'));
        self::assertSame([], $this->pruneEvents(), 'The real cold boot with defaults registers no scheduled event.');
    }

    public function test_a_runtime_retention_flip_does_not_register_a_schedule_after_boot(): void
    {
        $this->packageConfig(['retention.enabled' => true]);

        self::assertSame(
            [],
            $this->pruneEvents(),
            'Registration is boot-time only (route-registration invariant): stale/runtime config never grows the schedule.',
        );
    }

    public function test_enabling_retention_registers_the_daily_forced_prune_schedule(): void
    {
        $events = $this->pruneEventsAfterRegistration([
            'retention.enabled' => true,
            'retention.schedule' => 'daily',
        ]);

        self::assertCount(1, $events, 'Retention on = exactly one scheduled prune.');
        self::assertStringContainsString('audit-trail:prune', $events[0]->command);
        self::assertStringContainsString('--force', $events[0]->command, 'The scheduler is non-interactive; the config opt-in is the confirmation.');
        self::assertSame($this->referenceExpression('daily'), $events[0]->expression, ' default cadence: daily.');
    }

    public function test_the_configured_schedule_keyword_maps_to_its_frequency(): void
    {
        $events = $this->pruneEventsAfterRegistration([
            'retention.enabled' => true,
            'retention.schedule' => 'weekly',
        ]);

        self::assertCount(1, $events);
        self::assertSame($this->referenceExpression('weekly'), $events[0]->expression);
    }

    public function test_a_null_or_unknown_schedule_registers_nothing_even_with_retention_enabled(): void
    {
        foreach ([null, '', 'fortnightly'] as $schedule) {
            $events = $this->pruneEventsAfterRegistration([
                'retention.enabled' => true,
                'retention.schedule' => $schedule,
            ]);

            self::assertSame([], $events, 'A null/unknown schedule keyword must never invent a cadence for an irreversible job.');
        }
    }

    // ------------------------------------------------------------------
    // User erasure: delete or anonymize, unrelated rows preserved
    // ------------------------------------------------------------------

    public function test_anonymize_removes_identity_and_keeps_unrelated_rows(): void
    {
        $mineA = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test'));
        $mineB = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test', Admin::class));
        $other = $this->seedAuditRow($this->identity(9002, User::class, 'Other User', 'other@example.test'));
        $guest = $this->seedAuditRow(['user_id' => null, 'user_type' => null, 'user_name' => null, 'user_email' => null]);

        Artisan::call('audit-trail:anonymize', ['user' => '9001', '--force' => true]);

        foreach ([$mineA, $mineB] as $row) {
            $fresh = Audit::query()->whereKey($row->id)->first();
            self::assertNotNull($fresh, '"keep logs but remove user identity": rows survive.');
            self::assertNull($fresh->user_id);
            self::assertNull($fresh->user_type);
            self::assertSame(DatabaseStorage::ANONYMIZED_PLACEHOLDER, $fresh->user_name);
            self::assertSame(DatabaseStorage::ANONYMIZED_PLACEHOLDER, $fresh->user_email);
            self::assertSame($row->event, $fresh->event, 'Event data is untouched.');
            self::assertSame((array) $row->new_values, (array) $fresh->new_values);
        }

        $untouchedOther = Audit::query()->whereKey($other->id)->first();
        self::assertNotNull($untouchedOther);
        self::assertSame(9002, (int) $untouchedOther->user_id, 'Another user\'s rows are never touched.');
        self::assertSame('other@example.test', $untouchedOther->user_email);

        $untouchedGuest = Audit::query()->whereKey($guest->id)->first();
        self::assertNotNull($untouchedGuest);
        self::assertNull($untouchedGuest->user_name, 'Guest rows (NULL identity) stay NULL, not placeholder-ed.');
        self::assertSame(4, Audit::query()->count());
    }

    public function test_delete_mode_hard_deletes_only_the_target_users_rows(): void
    {
        $mine = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test'));
        $mineOtherSubject = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test', Admin::class));
        $other = $this->seedAuditRow($this->identity(9002, User::class, 'Other User', 'other@example.test'));

        Artisan::call('audit-trail:anonymize', ['user' => '9001', '--delete' => true, '--force' => true]);

        $this->assertAuditRowGone($mine);
        $this->assertAuditRowGone($mineOtherSubject);
        self::assertTrue(Audit::query()->whereKey($other->id)->exists(), 'Unrelated audit rows survive.');
        self::assertSame(1, Audit::query()->count());
    }

    public function test_erasure_can_be_scoped_to_one_user_type(): void
    {
        // Same numeric id under two user models (scenario):
        // --user-type must never merge them.
        $asUser = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test'));
        $asAdmin = $this->seedAuditRow($this->identity(9001, Admin::class, 'Harness Admin', 'admin@example.test'));

        Artisan::call('audit-trail:anonymize', [
            'user' => '9001',
            '--user-type' => User::class,
            '--delete' => true,
            '--force' => true,
        ]);

        $this->assertAuditRowGone($asUser);
        $freshAdmin = Audit::query()->whereKey($asAdmin->id)->first();
        self::assertNotNull($freshAdmin, 'The Admin row with the same numeric id must survive.');
        self::assertSame(9001, (int) $freshAdmin->user_id);
        self::assertSame('admin@example.test', $freshAdmin->user_email);
    }

    public function test_erasure_rejects_an_invalid_user_argument(): void
    {
        $row = $this->seedAuditRow($this->identity(9001, User::class, 'Harness User', 'user@example.test'));

        foreach (['abc', '', '123456789012345678901'] as $invalid) {
            self::assertSame(1, Artisan::call('audit-trail:anonymize', ['user' => $invalid, '--force' => true]));
        }

        self::assertSame(9001, (int) Audit::query()->whereKey($row->id)->first()->user_id, 'A rejected argument changes nothing.');
    }

    public function test_erasure_without_force_never_runs_unattended(): void
    {
        $row = $this->seedAuditRow($identity = $this->identity(9001, User::class, 'Harness User', 'user@example.test'));

        $deleteOutput = $this->artisanUnattended('audit-trail:anonymize', ['user' => '9001', '--delete' => true]);
        self::assertStringContainsString('aborted', $deleteOutput);
        self::assertTrue(Audit::query()->whereKey($row->id)->exists());

        $anonymizeOutput = $this->artisanUnattended('audit-trail:anonymize', ['user' => '9001']);
        self::assertStringContainsString('aborted', $anonymizeOutput);
        self::assertSame($identity['user_email'], Audit::query()->whereKey($row->id)->first()->user_email);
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
     * Seed one audit row through the model's internal hydration path (the
     * publish-only stub migration created the table in
     * defineDatabaseMigrations()).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAuditRow(array $attributes = []): Audit
    {
        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => Article::class,
            'auditable_id' => '1',
            'old_values' => ['title' => 'Alpha'],
            'new_values' => ['title' => 'Beta'],
            'changed_fields' => ['title'],
            'source' => 'http',
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ], $attributes));

        $audit->save();

        return $audit;
    }

    /**
     * Actor-identity column set for one seeded user.
     *
     * @return array<string, mixed>
     */
    private function identity(
        int $userId,
        string $userType,
        string $name,
        string $email,
        string $auditableType = Article::class,
    ): array {
        return [
            'user_id' => $userId,
            'user_type' => $userType,
            'user_name' => $name,
            'user_email' => $email,
            'auditable_type' => $auditableType,
        ];
    }

    private function assertAuditRowGone(Audit $row, string $message = ''): void
    {
        self::assertFalse(Audit::query()->whereKey($row->id)->exists(), $message);
    }

    /**
     * Run a command non-interactively and WITHOUT --force — the unattended
     * path (scheduler, CI pipe, `--no-interaction`). Symfony's confirmation
     * helper returns the default (no) when input is not interactive, which is
     * exactly the run the commands must survive without deleting anything.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function artisanUnattended(string $command, array $parameters = []): string
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $output = new BufferedOutput();

        $kernel->call($command, $parameters + ['--no-interaction' => true], $output);

        return $output->fetch();
    }

    /**
     * Scheduled events belonging to the package prune job, read from the
     * container's Schedule singleton (the same instance the provider boots
     * against).
     *
     * @return list<Event>
     */
    private function pruneEvents(): array
    {
        if (! $this->app->bound(Schedule::class)) {
            return [];
        }

        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains($event->command ?? '', 'audit-trail:prune'),
        ));
    }

    /**
     * Positive path: apply retention config, drop the cached Schedule so
     * the framework rebuilds an empty one on demand, then re-run the
     * provider's registerRetentionSchedule() — the exact code a cold boot with
     * this config executes — and return the resulting prune events.
     *
     * @param  array<string, mixed>  $overrides
     * @return list<Event>
     */
    private function pruneEventsAfterRegistration(array $overrides): array
    {
        $this->packageConfig($overrides);
        $this->app->forgetInstance(Schedule::class);

        $provider = new AuditTrailServiceProvider($this->app);
        $register = new ReflectionMethod(AuditTrailServiceProvider::class, 'registerRetentionSchedule');
        $register->setAccessible(true);
        $register->invoke($provider);

        return $this->pruneEvents();
    }

    /**
     * Cron expression a frequency keyword produces on a bare event — the
     * reference side of the schedule-frequency assertions (compares against
     * the framework's own mapping instead of hardcoding cron strings). The
     * Schedule constructor takes a timezone (null here); daily/weekly/...
     * cron strings are timezone-independent.
     */
    private function referenceExpression(string $keyword): string
    {
        $event = (new Schedule())->command('audit-trail:prune --force');

        match ($keyword) {
            'hourly' => $event->hourly(),
            'weekly' => $event->weekly(),
            'monthly' => $event->monthly(),
            default => $event->daily(),
        };

        return $event->expression;
    }
}
