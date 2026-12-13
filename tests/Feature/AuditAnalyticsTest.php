<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\BuildAuditAnalytics;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Contracts\TenantResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Tests optional analytics widgets + explainable
 * anomaly signals (v2.0).
 *
 * The five widgets (active users, changed models, changes per
 * day, failed events, top IPs) report exactly the seeded counts.
 * Each rule fires on abnormal fixtures, stays silent on
 * normal ones, and carries the rule params the page explains in words;
 * disabled rules are absent, never silent-and-invisible.
 * The page enforces login + the `view` ability, composes the
 * tenant predicate on every aggregate (widgets AND signal lookbacks),
 * masks actor emails, and rejects out-of-bounds windows with a field
 * error instead of truncating.
 * The feature is disabled by default (no route, 404 on the URL, empty
 * signals) and every aggregate is a bounded GROUP BY / EXISTS counter
 * with top_n / sample_limit caps — the page never loads the row set.
 *
 * Aggregate assertions run against BuildAuditAnalytics::build() directly (the
 * feature's "compare every aggregate with expected counts"); the HTTP tests
 * cover the switch, authorization, tenant scoping, window rejection and both
 * theme renders. No SIEM / streaming / ML behavior is asserted because none
 * is claimed (out-of-scope).
 */
final class AuditAnalyticsTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // The read paths query the real audit table, so the publishable
        // consumer stub is executed exactly as `migrate` would after publishing
        // (anonymous class cached — a re-require would re-declare it).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: shipped defaults, analytics OFF,
        // tenancy OFF, resolver static cleared.
        AnalyticsTenantResolver::$current = null;

        $this->packageConfig([
            'permissions.view' => 'audit-trail.view',
            'analytics.enabled' => false,
            'analytics.default_window_days' => 30,
            'analytics.max_window_days' => 92,
            'analytics.top_n' => 10,
            'analytics.sample_limit' => 5,
            'analytics.failed_event_patterns' => ['failed', '*.failed', '*_failed'],
            'analytics.anomalies.unusual_ip.enabled' => false,
            'analytics.anomalies.unusual_ip.lookback_days' => 30,
            'analytics.anomalies.unusual_time.enabled' => false,
            'analytics.anomalies.unusual_time.from' => '22:00',
            'analytics.anomalies.unusual_time.to' => '06:00',
            'analytics.anomalies.unusual_volume.enabled' => false,
            'analytics.anomalies.unusual_volume.threshold' => 100,
            'analytics.anomalies.unusual_behavior.enabled' => false,
            'analytics.anomalies.unusual_behavior.lookback_days' => 30,
            'tenant.enabled' => false,
            'tenant.resolver' => null,
            'tenant.column' => 'tenant_id',
            'tenant.include_null' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Disabled by default
    // ------------------------------------------------------------------

    public function test_analytics_are_disabled_by_default_and_the_route_is_absent(): void
    {
        self::assertFalse(Route::has('audit-trail.analytics'), 'No analytics route while the switch is off.');
        self::assertFalse(BuildAuditAnalytics::enabled());

        // The URL 404s even for an authorized viewer (the `/{audit}` detail
        // route's numeric constraint keeps 'analytics' from matching it).
        $this->actingAsUser();
        $this->get('/audit-trail/analytics')->assertNotFound();
    }

    public function test_no_signal_is_reported_while_every_rule_is_disabled(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();

        // Even with rows that WOULD trip every rule: the default config keeps
        // all four rules off, so the report carries no signals at all.
        $this->seedAnalytics(['created_at' => '2026-12-02 23:30:00', 'ip_address' => '10.0.0.9']);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);

        self::assertSame([], $report['signals']);

        // …and the page says so in words instead of rendering an empty hole.
        $html = $this->get(route('audit-trail.analytics'))->assertOk()->getContent();
        self::assertStringContainsString('No anomaly rules are enabled', $html);
    }

    // ------------------------------------------------------------------
    // Authorization: login + the `view` ability
    // ------------------------------------------------------------------

    public function test_guests_are_redirected_from_the_analytics_page(): void
    {
        $this->enableAnalytics();
        $this->asGuest();

        // The web+auth route middleware redirects unauthenticated callers
        // to the login route (standard Laravel behavior —).
        $this->get('/audit-trail/analytics')->assertRedirect('/login');
    }

    public function test_a_registered_denying_view_gate_blocks_the_page(): void
    {
        $this->enableAnalytics();
        Gate::define('audit-trail.view', static fn (User $user): bool => false);
        $this->actingAsUser();

        $this->get(route('audit-trail.analytics'))->assertForbidden();
    }

    public function test_a_registered_allowing_view_gate_passes(): void
    {
        $this->enableAnalytics();
        Gate::define('audit-trail.view', static fn (User $user): bool => true);
        $this->actingAsUser();

        $this->get(route('audit-trail.analytics'))->assertOk();
    }

    // ------------------------------------------------------------------
    // The five widgets against seeded, known counts
    // ------------------------------------------------------------------

    public function test_widgets_report_exactly_the_seeded_counts(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();

        // Known activity inside 2026-12-01..2026-12-07: Alice (user 41) makes
        // three Article changes across two days and two IPs, Bob (user 42) one,
        // plus one guest row (null user_id) that the user widget must skip.
        $this->seedAnalytics([
            'user_id' => 41, 'user_type' => User::class, 'user_name' => 'Alice',
            'user_email' => 'alice@example.test', 'ip_address' => '10.1.1.1',
            'created_at' => '2026-12-01 09:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 41, 'user_type' => User::class, 'user_name' => 'Alice',
            'user_email' => 'alice@example.test', 'ip_address' => '10.1.1.1',
            'created_at' => '2026-12-01 10:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 41, 'user_type' => User::class, 'user_name' => 'Alice',
            'user_email' => 'alice@example.test', 'ip_address' => '10.1.1.2',
            'auditable_type' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Comment',
            'created_at' => '2026-12-02 11:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 42, 'user_type' => User::class, 'user_name' => 'Bob',
            'user_email' => 'bob@example.test', 'ip_address' => '10.1.1.1',
            'created_at' => '2026-12-01 12:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => null, 'user_type' => null, 'user_name' => null, 'user_email' => null,
            'ip_address' => '10.9.9.9', 'source' => 'console',
            'created_at' => '2026-12-03 08:00:00',
        ]);
        // Outside the window: must not appear in any aggregate.
        $this->seedAnalytics([
            'user_id' => 43, 'user_type' => User::class, 'user_name' => 'Carol',
            'user_email' => 'carol@example.test', 'ip_address' => '10.7.7.7',
            'created_at' => '2026-11-01 08:00:00',
        ]);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);

        self::assertSame('2026-12-01', $report['range_from']);
        self::assertSame('2026-12-07', $report['range_to']);

        // Active users: authenticated identities only, count-ordered; the
        // cached email leaves the action masked, the raw value never.
        self::assertSame(
            [
                ['label' => 'Alice', 'email' => 'a***@example.test', 'total' => 3],
                ['label' => 'Bob', 'email' => 'b***@example.test', 'total' => 1],
            ],
            $report['active_users'],
        );

        // Changed models: stored auditable_type as data, count-ordered.
        // The guest row (null user_id) also has Article::class as its type.
        self::assertSame(
            [
                ['label' => Article::class, 'total' => 4],
                ['label' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Comment', 'total' => 1],
            ],
            $report['changed_models'],
        );

        // Changes per day: one row per day holding entries, ascending.
        self::assertSame(
            [
                ['day' => '2026-12-01', 'total' => 3],
                ['day' => '2026-12-02', 'total' => 1],
                ['day' => '2026-12-03', 'total' => 1],
            ],
            $report['changes_per_day'],
        );

        // Failed events: nothing in this fixture matches the name patterns.
        self::assertSame(['total' => 0, 'by_event' => []], $report['failed_events']);

        // Top IPs: nulls excluded from the user widget but counted here.
        self::assertSame(
            [
                ['ip' => '10.1.1.1', 'total' => 3],
                ['ip' => '10.1.1.2', 'total' => 1],
                ['ip' => '10.9.9.9', 'total' => 1],
            ],
            $report['top_ips'],
        );

        // No raw email anywhere in the serialized report (masking).
        $encoded = json_encode($report, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('alice@example.test', $encoded);
        self::assertStringNotContainsString('bob@example.test', $encoded);
    }

    public function test_failed_events_counts_only_names_matching_the_configured_patterns(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();

        // Default patterns ['failed', '*.failed', '*_failed'], case-insensitive
        // exact + whole-name glob (the exclude_fields semantics).
        $this->seedAnalytics(['event' => 'payment_failed', 'created_at' => '2026-12-01 09:00:00']);
        $this->seedAnalytics(['event' => 'FAILED', 'created_at' => '2026-12-01 09:10:00']);
        $this->seedAnalytics(['event' => 'job.failed', 'created_at' => '2026-12-01 09:20:00']);
        $this->seedAnalytics(['event' => 'created', 'created_at' => '2026-12-01 09:30:00']);
        $this->seedAnalytics(['event' => 'updated', 'created_at' => '2026-12-01 09:40:00']);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);

        self::assertSame(3, $report['failed_events']['total'], 'Exactly the three matching names.');
        self::assertSame(
            [
                ['event' => 'FAILED', 'total' => 1],
                ['event' => 'job.failed', 'total' => 1],
                ['event' => 'payment_failed', 'total' => 1],
            ],
            $report['failed_events']['by_event'],
        );

        // Empty patterns count nothing (the bounded decision's `[]` case).
        // array_replace_recursive cannot empty an array — set directly.
        config()->set('audit-trail.analytics.failed_event_patterns', []);
        $empty = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        self::assertSame(['total' => 0, 'by_event' => []], $empty['failed_events']);
    }

    // ------------------------------------------------------------------
    // Bounded date ranges: rejected, never truncated
    // ------------------------------------------------------------------

    public function test_a_window_wider_than_the_maximum_is_rejected_not_truncated(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();

        // 2026-01-01..2026-12-07 is far past max_window_days=92.
        $this->get(route('audit-trail.analytics', ['date_from' => '2026-01-01', 'date_to' => '2026-12-07']))
            ->assertSessionHasErrors('date_from');

        // A lowered bound binds too: 10 days > max_window_days=7.
        $this->packageConfig(['analytics.max_window_days' => 7]);
        $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-10']))
            ->assertSessionHasErrors('date_from');

        // Exactly at the bound is allowed (inclusive), not an error.
        $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk();
    }

    public function test_an_inverted_window_is_rejected(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();

        $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-07', 'date_to' => '2026-12-01']))
            ->assertSessionHasErrors('date_to');
    }

    // ------------------------------------------------------------------
    // Each rule with normal and abnormal fixtures, explained
    // ------------------------------------------------------------------

    public function test_unusual_ip_flags_first_seen_addresses_and_explains_the_lookback(): void
    {
        $this->enableAnalytics(['analytics.anomalies.unusual_ip.enabled' => true]);
        $this->actingAsUser();

        // Normal: user 21 used 10.0.0.1 during the lookback (before the
        // window), so window entries from it are NOT unusual.
        $this->seedAnalytics([
            'user_id' => 21, 'user_type' => User::class, 'user_name' => 'Ines',
            'ip_address' => '10.0.0.1', 'created_at' => '2026-11-20 09:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 21, 'user_type' => User::class, 'user_name' => 'Ines',
            'ip_address' => '10.0.0.1', 'created_at' => '2026-12-02 09:00:00',
        ]);
        // Abnormal: the same actor appears in-window from a first-seen IP.
        $this->seedAnalytics([
            'user_id' => 21, 'user_type' => User::class, 'user_name' => 'Ines',
            'ip_address' => '10.0.0.2', 'created_at' => '2026-12-02 10:00:00',
        ]);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        $signal = $this->signalFor($report, 'unusual_ip');

        self::assertSame(1, $signal['count'], 'Only the first-seen address matches.');
        self::assertSame(['lookback_days' => 30], $signal['params'], 'The explanation carries the exact rule parameter.');
        self::assertCount(1, $signal['samples']);
        self::assertSame('10.0.0.2', $signal['samples'][0]['ip_address']);
        self::assertSame('Ines', $signal['samples'][0]['user_name']);

        // The page explains the rule in words with its parameter.
        $html = $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk()->getContent();
        self::assertStringContainsString('Unusual IP address', $html);
        self::assertStringContainsString('not seen using during the previous 30 days', $html);
        self::assertStringContainsString('10.0.0.2', $html);
    }

    public function test_unusual_time_flags_quiet_hours_entries_only(): void
    {
        $this->enableAnalytics(['analytics.anomalies.unusual_time.enabled' => true]);
        $this->actingAsUser();

        // Normal: a working-hours entry. Abnormal: 23:30, inside 22:00–06:00.
        $this->seedAnalytics(['created_at' => '2026-12-02 10:00:00']);
        $this->seedAnalytics(['created_at' => '2026-12-02 23:30:00']);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        $signal = $this->signalFor($report, 'unusual_time');

        self::assertSame(1, $signal['count'], 'Only the quiet-hours entry matches.');
        self::assertSame(['from' => '22:00', 'to' => '06:00'], $signal['params']);
        self::assertCount(1, $signal['samples']);
        self::assertStringContainsString('23:30', (string) $signal['samples'][0]['created_at']);
    }

    public function test_unusual_volume_reports_actors_over_the_threshold_with_their_exact_counts(): void
    {
        $this->enableAnalytics(['analytics.anomalies.unusual_volume.enabled' => true, 'analytics.anomalies.unusual_volume.threshold' => 3]);
        $this->actingAsUser();

        // Abnormal: user 11 with 4 in-window entries (>= threshold 3).
        for ($i = 0; $i < 4; $i++) {
            $this->seedAnalytics([
                'user_id' => 11, 'user_type' => User::class, 'user_name' => 'Vera',
                'created_at' => sprintf('2026-12-0%d 09:0%d:00', $i + 1, $i),
            ]);
        }
        // Normal: user 12 stays below the threshold.
        $this->seedAnalytics([
            'user_id' => 12, 'user_type' => User::class, 'user_name' => 'Wolf',
            'created_at' => '2026-12-01 10:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 12, 'user_type' => User::class, 'user_name' => 'Wolf',
            'created_at' => '2026-12-02 10:00:00',
        ]);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        $signal = $this->signalFor($report, 'unusual_volume');

        self::assertSame(['threshold' => 3], $signal['params']);
        self::assertSame([['label' => 'Vera', 'total' => 4]], $signal['breakdown'], 'The over-threshold actor with her exact count.');
        self::assertSame(4, $signal['count']);
    }

    public function test_unusual_behavior_flags_first_seen_actor_event_model_triples(): void
    {
        $this->enableAnalytics(['analytics.anomalies.unusual_behavior.enabled' => true]);
        $this->actingAsUser();

        // Normal: user 31 updated Articles during the lookback, so an in-window
        // Article update is seen behavior.
        $this->seedAnalytics([
            'user_id' => 31, 'user_type' => User::class, 'user_name' => 'Nils',
            'event' => 'updated', 'auditable_type' => Article::class,
            'created_at' => '2026-11-20 09:00:00',
        ]);
        $this->seedAnalytics([
            'user_id' => 31, 'user_type' => User::class, 'user_name' => 'Nils',
            'event' => 'updated', 'auditable_type' => Article::class,
            'created_at' => '2026-12-02 09:00:00',
        ]);
        // Abnormal: the same actor + event on a model never seen in lookback.
        $this->seedAnalytics([
            'user_id' => 31, 'user_type' => User::class, 'user_name' => 'Nils',
            'event' => 'updated', 'auditable_type' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Comment',
            'created_at' => '2026-12-02 10:00:00',
        ]);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        $signal = $this->signalFor($report, 'unusual_behavior');

        self::assertSame(1, $signal['count'], 'Only the first-seen triple matches.');
        self::assertSame(['lookback_days' => 30], $signal['params']);
        self::assertCount(1, $signal['samples']);
        self::assertSame('Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\Comment', $signal['samples'][0]['auditable_type']);
    }

    public function test_an_enabled_rule_with_no_match_is_reported_as_zero_not_hidden(): void
    {
        $this->enableAnalytics(['analytics.anomalies.unusual_time.enabled' => true]);
        $this->actingAsUser();

        // Only daytime activity: the enabled rule finds nothing.
        $this->seedAnalytics(['created_at' => '2026-12-02 10:00:00']);

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);
        $signal = $this->signalFor($report, 'unusual_time');
        self::assertSame(0, $signal['count']);

        $html = $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk()->getContent();
        self::assertStringContainsString('Unusual time of activity', $html, 'The enabled rule is named even with zero hits.');
        self::assertStringContainsString('Nothing matched this rule in the selected window.', $html);
    }

    // ------------------------------------------------------------------
    // Tenant isolation on widgets AND signal lookbacks
    // ------------------------------------------------------------------

    public function test_widgets_and_signals_are_tenant_scoped(): void
    {
        $this->enableAnalytics([
            'analytics.anomalies.unusual_ip.enabled' => true,
            'tenant.enabled' => true,
            'tenant.resolver' => AnalyticsTenantResolver::class,
        ]);
        $this->actingAsUser();

        // Same actor id + same "prior" IP in ANOTHER tenant: an unscoped
        // lookback would let globex history suppress acme's signal.
        $this->seedAnalytics([
            'tenant_id' => 'globex', 'user_id' => 22, 'user_type' => User::class,
            'user_name' => 'Globex Actor', 'ip_address' => '10.0.0.5',
            'auditable_id' => 'GLOBEX-1', 'created_at' => '2026-11-21 09:00:00',
        ]);
        $this->seedAnalytics([
            'tenant_id' => 'acme', 'user_id' => 22, 'user_type' => User::class,
            'user_name' => 'Acme Actor', 'ip_address' => '10.0.0.5',
            'auditable_id' => 'ACME-1', 'created_at' => '2026-11-20 09:00:00',
        ]);
        $this->seedAnalytics([
            'tenant_id' => 'acme', 'user_id' => 22, 'user_type' => User::class,
            'user_name' => 'Acme Actor', 'ip_address' => '10.0.0.5',
            'auditable_id' => 'ACME-2', 'created_at' => '2026-12-02 09:00:00',
        ]);

        AnalyticsTenantResolver::$current = 'acme';

        $report = $this->build(['date_from' => '2026-12-01', 'date_to' => '2026-12-07']);

        // Widgets: only acme rows inside the window (Dec 1–7) aggregate.
        // ACME-1 (Nov 20) is outside the window but inside the lookback.
        self::assertSame([['label' => 'Acme Actor', 'email' => null, 'total' => 1]], $report['active_users']);
        self::assertSame([['ip' => '10.0.0.5', 'total' => 1]], $report['top_ips']);

        // Signal: acme's own lookback (11-20) suppresses the IP — proving the
        // scoped subquery sees acme history and NOT globex's identical row.
        self::assertSame(0, $this->signalFor($report, 'unusual_ip')['count']);

        // The rendered page never shows the other tenant's data.
        $html = $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk()->getContent();
        self::assertStringNotContainsString('Globex Actor', $html);
        self::assertStringNotContainsString('GLOBEX-1', $html);

        // Flip the scope: globex's identical-looking history is evaluated on
        // its own rows only (its 11-21 prior also suppresses its signal).
        AnalyticsTenantResolver::$current = 'globex';
        $globexReport = $this->build(['date_from' => '2026-11-21', 'date_to' => '2026-12-07']);
        self::assertSame([['label' => 'Globex Actor', 'email' => null, 'total' => 1]], $globexReport['active_users']);
    }

    public function test_a_null_scope_caller_is_denied_on_the_analytics_page(): void
    {
        $this->enableAnalytics([
            'tenant.enabled' => true,
            'tenant.resolver' => AnalyticsTenantResolver::class,
        ]);
        $this->actingAsUser();
        $this->seedAnalytics(['tenant_id' => 'acme']);

        // Isolation on but the caller resolves to no tenant: fail closed,
        // exactly like the list page (the API-and-tenant decision).
        AnalyticsTenantResolver::$current = null;
        $this->get(route('audit-trail.analytics'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Page render — both themes, bounded window line, switch re-check
    // ------------------------------------------------------------------

    public function test_the_page_renders_in_both_themes_with_the_resolved_window(): void
    {
        $this->enableAnalytics();
        $this->actingAsUser();
        $this->seedAnalytics([
            'user_id' => 51, 'user_type' => User::class, 'user_name' => 'Tessa',
            'user_email' => 'tessa@example.test', 'ip_address' => '10.2.2.2',
            'created_at' => '2026-12-02 09:00:00',
        ]);

        $tailwind = $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="tailwind"', $tailwind);
        self::assertStringContainsString('Analytics', $tailwind);
        self::assertStringContainsString('Analysis window: 2026-12-01 to 2026-12-07', $tailwind);
        self::assertStringContainsString('Most active users', $tailwind);
        self::assertStringContainsString('Tessa', $tailwind);
        self::assertStringContainsString('t***@example.test', $tailwind, 'The page shows the masked email.');
        self::assertStringNotContainsString('tessa@example.test', $tailwind, 'The raw email never renders.');

        $this->packageConfig(['ui.theme' => 'bootstrap']);
        $bootstrap = $this->get(route('audit-trail.analytics', ['date_from' => '2026-12-01', 'date_to' => '2026-12-07']))
            ->assertOk()->getContent();
        self::assertStringContainsString('data-at-theme="bootstrap"', $bootstrap);
        self::assertStringContainsString('Analysis window: 2026-12-01 to 2026-12-07', $bootstrap);
        self::assertStringContainsString('Most active users', $bootstrap);
        self::assertStringContainsString('t***@example.test', $bootstrap);
    }

    public function test_a_stale_route_cannot_keep_the_disabled_feature_reachable(): void
    {
        // Request-time re-check: register the route while enabled, then
        // flip the switch off WITHOUT re-registering — the controller still
        // 404s, mirroring the export/restore switch discipline.
        $this->enableAnalytics();
        $this->actingAsUser();
        $this->get(route('audit-trail.analytics'))->assertOk();

        $this->packageConfig(['analytics.enabled' => false]);
        $this->get('/audit-trail/analytics')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Enable analytics (plus overrides) and re-register the package routes —
     * the switch-bound route only exists when the config is on at boot, so
     * this is the code-level equivalent of "set analytics.enabled, then
     * rebuild the route cache" (mirrors TenantIsolationTest::bootRestore).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableAnalytics(array $overrides = []): void
    {
        $this->packageConfig(array_merge(['analytics.enabled' => true], $overrides));

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();

        // The `auth` middleware redirects guests to route('login'); define a
        // stub so the redirect resolves in tests.
        $router->get('/login', fn () => '')->name('login');
        $router->getRoutes()->refreshNameLookups();
    }

    private function packageConfig(array $overrides): void
    {
        $config = [];

        foreach ($overrides as $key => $value) {
            data_set($config, $key, $value);
        }

        $this->app['config']->set('audit-trail', array_replace_recursive((array) config('audit-trail'), $config));
        $this->app->forgetInstance(AuditConfig::class);
    }

    /**
     * Run the action over a validated-shaped payload with tenancy OFF by
     * default (the widget/signal queries compose TenantContext::scope(),
     * which is a passthrough while disabled).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function build(array $validated): array
    {
        return app(BuildAuditAnalytics::class)->build($validated);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function signalFor(array $report, string $rule): array
    {
        foreach ($report['signals'] as $signal) {
            if ($signal['rule'] === $rule) {
                return $signal;
            }
        }

        self::fail("Expected an enabled '{$rule}' signal in the report.");
    }

    /**
     * Seed one audit row; attributes override the defaults exactly as in the
     * TenantIsolationTest helper (never holds a secret — placeholder values).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAnalytics(array $attributes = []): Audit
    {
        static $sequence = 0;

        ++$sequence;

        $audit = Audit::newFromEvent(array_merge([
            'event' => 'updated',
            'auditable_type' => Article::class,
            'auditable_id' => 'REC-' . $sequence,
            'old_values' => ['title' => 'old'],
            'new_values' => ['title' => 'new'],
            'changed_fields' => ['title'],
            'user_id' => null,
            'user_type' => null,
            'user_name' => null,
            'user_email' => null,
            'ip_address' => '203.0.113.9',
            'url' => '/probe/' . $sequence,
            'method' => 'POST',
            'source' => 'http',
            'guard' => 'web',
            'tenant_id' => null,
            'created_at' => '2026-12-02 09:00:00',
        ], $attributes));

        $audit->save();

        return $audit;
    }
}

/**
 * A controllable {@see TenantResolver} fixture (the TenantIsolationTest
 * pattern under a file-unique name): the current tenant is a static the test
 * flips per scenario, so the real provider binding is exercised end to end.
 */
final class AnalyticsTenantResolver implements TenantResolver
{
    public static int|string|null $current = null;

    public function resolve(): int|string|null
    {
        return self::$current;
    }
}
