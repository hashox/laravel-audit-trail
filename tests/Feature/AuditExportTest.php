<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Actions\ExportAuditLogs;
use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Http\Controllers\ExportAuditController;
use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Testing\TestResponse;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Tests filtered CSV/JSON export
 *
 *
 * Only configured CSV/JSON accepted (XLSX not implemented); exports use
 * the dashboard's own search/filters/sort; the configured export permission
 * is required; the 5000-row default is enforced, configurable inside a safe
 * cap; hidden/masked values stay protected and content types deterministic.
 *
 * Two consumption paths are exercised: the routed dashboard surface (real HTTP
 * through the group middleware stack) and direct action calls (the shape a host
 * reusing the seam sees). Dashboard/export parity is proven by running the *same*
 * request class through a probe route and comparing id sequences, never by
 * asserting a hand-copied expectation.
 *
 * Request-note: query parameters ride the URI (Laravel's test `get($uri,
 * $headers)` takes headers, not query input); validation failures are asserted
 * through `getJson`, because a ValidationException renders 422 only for a
 * request that expects JSON — an HTML client gets the standard redirect-back.
 */
final class AuditExportTest extends TestCase
{
    private static ?object $baseMigration = null;

    private bool $probeRegistered = false;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test order may decide the config: start from the shipped
        // defaults and the accepted sensitive-field floors, then opt in.
        $this->packageConfig([
            'export.enabled' => true,
            'export.formats' => ['csv', 'json'],
            'export.max_rows' => 5000,
            'export.permission_required' => true,
            'permissions.export' => 'audit-trail.export',
            'permissions.view' => 'audit-trail.view',
            'hidden_fields' => AuditConfig::SPEC_DEFAULTS['hidden_fields'],
            'exclude_fields' => AuditConfig::SPEC_DEFAULTS['exclude_fields'],
            'masked_fields' => [],
            'include_fields' => [],
            'models' => [],
            'restore.enabled' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Only configured CSV and JSON are accepted
    // ------------------------------------------------------------------

    public function test_csv_and_json_downloads_succeed_with_their_own_content_types(): void
    {
        $this->seedAudit(id: 'INV-1', model: 'App\\Model\\Invoice');
        $this->actingAsUser();

        $csv = $this->getExport(['format' => 'csv']);
        $csv->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', (string) $csv->headers->get('Content-Type'));
        $this->assertSame('csv', $csv->headers->get('X-Audit-Export-Format'));
        $this->assertStringStartsWith('attachment; filename="audit-trail-', (string) $csv->headers->get('Content-Disposition'));
        $this->assertStringEndsWith('.csv"', (string) $csv->headers->get('Content-Disposition'));
        $this->assertStringContainsString('INV-1', $csv->streamedContent());

        $json = $this->getExport(['format' => 'json']);
        $json->assertOk();
        $this->assertSame('application/json; charset=UTF-8', (string) $json->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename="audit-trail-', (string) $json->headers->get('Content-Disposition'));
        $this->assertStringEndsWith('.json"', (string) $json->headers->get('Content-Disposition'));
        $this->assertSame(['INV-1'], array_column($this->jsonRows($json->streamedContent()), 'auditable_id'));
    }

    public function test_an_unimplemented_format_is_rejected_before_any_byte_is_written(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->actingAsUser();

        // XLSX is not implemented, and naming it in the config does not
        // make it routable either (first-version scope).
        $response = $this->getExportJson(['format' => 'xlsx']);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors('format');
        $this->assertStringNotContainsString('INV-1', (string) $response->getContent());
        $this->assertNotSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('The requested export format is not supported.', $response->json('errors.format.0'));

        $this->packageConfig(['export.formats' => ['csv', 'json', 'xlsx']]);

        $this->assertSame(
            ['csv', 'json'],
            $this->export()->allowedFormats(),
            'Config may extend the format list only with formats that exist.',
        );
        $this->getExportJson(['format' => 'xlsx'])->assertStatus(422);
    }

    public function test_a_configured_but_disabled_format_is_rejected_with_a_distinct_message(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->actingAnUserWithView();

        $this->packageConfig(['export.formats' => ['csv']]);

        $this->getExport(['format' => 'csv'])->assertOk();

        $denied = $this->getExportJson(['format' => 'json']);
        $denied->assertStatus(422);
        $denied->assertJsonValidationErrors('format');
        $this->assertSame('The export format is not enabled in this application.', $denied->json('errors.format.0'));
        $this->assertSame(['csv'], $this->export()->allowedFormats());
    }

    public function test_an_export_of_an_empty_result_set_is_a_valid_document(): void
    {
        $this->actingAsUser();

        $csv = $this->getExport(['format' => 'csv'])->streamedContent();
        $this->assertSame([ExportAuditLogs::COLUMNS], $this->parseCsv($csv));

        $payload = json_decode($this->getExport(['format' => 'json'])->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $payload['data']);
        $this->assertSame(0, $payload['meta']['total_matching']);
        $this->assertFalse($payload['meta']['truncated']);
    }

    // ------------------------------------------------------------------
    // The same search and filters as the dashboard
    // ------------------------------------------------------------------

    public function test_export_rows_equal_the_filtered_dashboard_query(): void
    {
        $this->seedAudit(id: 'INV-1', model: 'App\\Model\\Invoice', event: 'updated', createdAt: '2026-01-03 10:00:00');
        $this->seedAudit(id: 'INV-2', model: 'App\\Model\\Invoice', event: 'updated', createdAt: '2026-01-05 10:00:00');
        $this->seedAudit(id: 'INV-3', model: 'App\\Model\\Invoice', event: 'created', createdAt: '2026-01-04 10:00:00');
        $this->seedAudit(id: 'PRJ-1', model: 'App\\Model\\Project', event: 'updated', createdAt: '2026-01-06 10:00:00');
        $this->seedAudit(id: 'INV-4', model: 'App\\Model\\Invoice', event: 'updated', createdAt: '2026-02-09 10:00:00');

        $query = [
            'search' => 'Invoice',
            'events' => ['updated'],
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'sort' => 'oldest',
        ];

        $this->actingAsUser();

        // Independent restatement of the same predicate through the query seam.
        $expected = (new AuditLogQuery())
            ->search('Invoice')
            ->filters(['events' => ['updated'], 'date_from' => '2026-01-01', 'date_to' => '2026-01-31'])
            ->sort('oldest')
            ->toBase()
            ->pluck('auditable_id')
            ->all();

        $this->assertSame(['INV-1', 'INV-2'], $expected, 'The filtered predicate selects exactly the in-range updated invoices.');

        // The visible dashboard page, built by the list page's own request class.
        $this->assertSame($expected, $this->dashboardIds($query));

        $this->assertSame($expected, array_column($this->csvRows($this->getExport($query + ['format' => 'csv'])->streamedContent()), 'auditable_id'), 'CSV export diverged from the dashboard query.');
        $this->assertSame($expected, array_column($this->jsonRows($this->getExport($query + ['format' => 'json'])->streamedContent()), 'auditable_id'), 'JSON export diverged from the dashboard query.');
    }

    public function test_export_carries_user_model_ip_and_source_filters_identically_to_the_dashboard(): void
    {
        $user = $this->makeUser(['name' => 'Ada Lovelace', 'email' => 'ada@example.test']);

        $this->seedAudit(id: 'A1', user: ['id' => $user->getKey(), 'name' => 'Ada Lovelace'], model: 'App\\Model\\Invoice', event: 'updated', ip: '203.0.113.7', source: 'http');
        $this->seedAudit(id: 'A2', user: ['id' => $user->getKey(), 'name' => 'Ada Lovelace'], model: 'App\\Model\\Invoice', event: 'updated', ip: '198.51.100.4', source: 'console');
        $this->seedAudit(id: 'A3', user: ['id' => 999, 'name' => 'Bob'], model: 'App\\Model\\Invoice', event: 'updated', ip: '203.0.113.7', source: 'http');

        $cases = [
            ['user_id' => (string) $user->getKey()],
            ['model' => 'App\\Model\\Invoice', 'ip' => '203.0.113.7'],
            ['source' => 'console'],
            ['search' => 'Bob'],
        ];

        $this->actingAsUser();

        foreach ($cases as $index => $filters) {
            $expected = $this->dashboardIds($filters);
            $this->assertNotEmpty($expected, "Case {$index} filtered everything away; the fixture is wrong.");

            $this->assertSame($expected, array_column($this->csvRows($this->getExport($filters + ['format' => 'csv'])->streamedContent()), 'auditable_id'), "Case {$index} CSV diverged from the dashboard query.");
            $this->assertSame($expected, array_column($this->jsonRows($this->getExport($filters + ['format' => 'json'])->streamedContent()), 'auditable_id'), "Case {$index} JSON diverged from the dashboard query.");
        }
    }

    public function test_a_malformed_filter_is_rejected_on_export_exactly_as_on_the_list_page(): void
    {
        $this->actingAsUser();

        // Same AuditListRequest vocabulary: an impossible date never reaches SQL.
        $this->getExportJson(['format' => 'csv', 'date_from' => '2026-02-30'])->assertStatus(422);
        $this->getExportJson(['format' => 'csv', 'sort' => 'sneaky'])->assertStatus(422);
        $this->getExportJson(['format' => 'csv', 'per_page' => 500])->assertStatus(422);
        $this->getExportJson(['format' => 'csv', 'source' => 'nope'])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // The configured export permission is required
    // ------------------------------------------------------------------

    public function test_the_configured_export_ability_governs_the_download(): void
    {
        $this->seedAudit(id: 'INV-1');

        Gate::define('audit-trail.export', static fn (): bool => false);
        Gate::define('audit-trail.view', static fn (): bool => true);
        $this->actingAsUser();

        $this->getExport(['format' => 'csv'])->assertForbidden();

        // Redefining an ability overwrites its callback (Gate::define), which
        // is how a permission package flips a verdict between requests.
        Gate::define('audit-trail.export', static fn (): bool => true);
        $this->getExport(['format' => 'csv'])->assertOk();
    }

    public function test_the_export_permission_name_is_configurable(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->packageConfig(['permissions.export' => 'custom.audit.export']);

        // The default name must not be consulted once the config renames it.
        Gate::define('audit-trail.export', static fn (): bool => false);
        Gate::define('custom.audit.export', static fn (): bool => true);
        Gate::define('audit-trail.view', static fn (): bool => true);
        $this->actingAsUser();

        $this->getExport(['format' => 'csv'])->assertOk();

        Gate::define('custom.audit.export', static fn (): bool => false);
        $this->getExport(['format' => 'csv'])->assertForbidden();
    }

    public function test_an_unauthenticated_visitor_cannot_reach_an_export(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->defineLoginRoute();
        $this->asGuest();

        // Default config: the group `auth` middleware redirects; no rows leave.
        $this->getExport(['format' => 'csv'])->assertRedirect('/login');
    }

    public function test_a_guest_dashboard_still_cannot_export(): void
    {
        $this->seedAudit(id: 'INV-1');

        // The conservative guest pair opens the routes (AUTH/), but
        // export is a destructive action under read_only_for_guest.
        $this->bootExportRoutes([
            'dashboard.requires_login' => false,
            'dashboard.allow_guest' => true,
            'dashboard.guest_ip_allowlist' => ['127.0.0.1'],
            'read_only_for_guest' => true,
        ]);
        $this->asGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getExport(['format' => 'csv'])
            ->assertForbidden();
    }

    public function test_disabling_the_export_permission_still_requires_the_view_ability(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->bootExportRoutes(['export.permission_required' => false]);

        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->actingAsUser();
        $this->getExport(['format' => 'csv'])->assertForbidden();

        Gate::define('audit-trail.view', static fn (): bool => true);
        Gate::define('audit-trail.export', static fn (): bool => false);

        // permission_required = false drops the *dedicated* export ability,
        // never authorization itself (bounded decision, docs/export.md).
        $this->getExport(['format' => 'csv'])->assertOk();

        // The controller-side rule, isolated from route registration: a
        // host-mounted route with no authorize middleware still admits the
        // `view`-allowed, `export`-denied user and nothing else.
        $router = $this->app['router'];
        $router->get('/host/bare-export', ExportAuditController::class)
            ->middleware(['web', 'auth'])
            ->name('host.bare.export');
        $router->getRoutes()->refreshNameLookups();

        $this->get('/host/bare-export?format=csv')->assertOk();

        $this->packageConfig(['export.permission_required' => true]);
        $this->get('/host/bare-export?format=csv')->assertForbidden();
    }

    public function test_export_disabled_by_config_is_not_routable_and_refuses_a_host_route(): void
    {
        $this->seedAudit(id: 'INV-1');
        $this->bootExportRoutes(['export.enabled' => false]);

        $this->assertNull($this->app['router']->getRoutes()->getByName('audit-trail.export'));
        $this->actingAsUser();
        $this->getExport(['format' => 'csv'])->assertNotFound();

        // Host-mounted route: the action re-checks the switch.
        $this->mountExportRoute();
        $this->get('/host/export?format=csv')->assertForbidden();
    }

    public function test_a_host_mounted_route_enforces_the_export_ability_itself(): void
    {
        $this->seedAudit(id: 'INV-1');

        Gate::define('audit-trail.export', static fn (): bool => false);
        Gate::define('audit-trail.view', static fn (): bool => true);
        $this->actingAsUser();

        // The host forgot the authorize middleware: the gate re-assert in the
        // controller still denies (defense in depth).
        $router = $this->app['router'];
        $router->get('/host/export', ExportAuditController::class)
            ->middleware(['web', 'auth'])
            ->name('host.export.bare');
        $router->getRoutes()->refreshNameLookups();

        $this->get('/host/export?format=csv')->assertForbidden();
        $this->assertNotContains(
            'audit-trail.authorize:export',
            $router->getRoutes()->getByName('host.export.bare')->gatherMiddleware(),
            'The premise of the check: the host route really omits the authorize middleware.',
        );
    }

    // ------------------------------------------------------------------
    // The row maximum is enforced and configurable in a cap
    // ------------------------------------------------------------------

    public function test_the_default_row_cap_is_five_thousand_and_configurable(): void
    {
        $this->assertSame(5000, AuditConfig::SPEC_DEFAULTS['export.max_rows']);
        $this->assertSame(5000, config('audit-trail.export.max_rows'));
        $this->assertSame(5000, $this->export()->resolveLimit());

        $this->packageConfig(['export.max_rows' => 2]);
        $this->assertSame(2, $this->export()->resolveLimit());

        $this->packageConfig(['export.max_rows' => 1200]);
        $this->assertSame(1200, $this->export()->resolveLimit());
    }

    public function test_a_result_set_larger_than_the_cap_is_truncated_and_says_so(): void
    {
        $this->packageConfig(['export.max_rows' => 3]);

        foreach (range(1, 6) as $n) {
            $this->seedAudit(id: 'R' . $n, createdAt: '2026-01-0' . ((int) ($n / 2) + 1) . ' 10:00:00');
        }

        $expected = (new AuditLogQuery())->sort('newest')->toBase()->take(3)->pluck('auditable_id')->all();

        $this->actingAsUser();

        $csv = $this->getExport(['format' => 'csv']);
        $csv->assertOk();
        $this->assertSame('true', (string) $csv->headers->get('X-Audit-Export-Truncated'));
        $this->assertSame('3', (string) $csv->headers->get('X-Audit-Export-Rows'));

        $rows = $this->parseCsv($csv->streamedContent());
        $this->assertCount(5, $rows, 'header + 3 exported rows + the truncation notice line');
        $this->assertSame('# truncated: true', $rows[4][0]);
        $this->assertSame('total matching: 6', $rows[4][1]);
        $this->assertSame($expected, array_column($this->csvRows($csv->streamedContent()), 'auditable_id'), 'The truncated export keeps the newest rows in dashboard order.');

        $json = $this->getExport(['format' => 'json']);
        $this->assertSame('true', (string) $json->headers->get('X-Audit-Export-Truncated'));
        $payload = json_decode($json->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(3, $payload['data']);
        $this->assertTrue($payload['meta']['truncated']);
        $this->assertSame(6, $payload['meta']['total_matching']);
        $this->assertSame(3, $payload['meta']['exported']);
        $this->assertSame($expected, array_column($payload['data'], 'auditable_id'));
    }

    public function test_max_rows_above_the_safe_cap_is_clamped_and_a_smaller_budget_may_lower_it(): void
    {
        foreach (range(1, 4) as $n) {
            $this->seedAudit(id: 'R' . $n, createdAt: '2026-01-0' . $n . ' 10:00:00');
        }

        $this->packageConfig(['export.max_rows' => 999999]);
        $this->assertSame(
            ExportAuditLogs::HARD_MAX_ROWS,
            $this->export()->resolveLimit(),
            'A host cannot configure past the safe cap.',
        );

        $this->actingAsUser();
        $payload = json_decode($this->getExport(['format' => 'json'])->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(ExportAuditLogs::HARD_MAX_ROWS, $payload['meta']['max_rows']);
        $this->assertCount(4, $payload['data']);
        $this->assertFalse($payload['meta']['truncated']);

        // A request may lower the budget but never raise it.
        $this->assertSame(2, $this->export()->resolveLimit(2));
        $this->assertSame(ExportAuditLogs::HARD_MAX_ROWS, $this->export()->resolveLimit(999999));
        $this->assertSame(1, $this->export()->resolveLimit(0));

        $lowered = json_decode($this->getExport(['format' => 'json', 'rows' => 2])->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(2, $lowered['data']);
        $this->assertSame(2, $lowered['meta']['max_rows']);
        $this->assertTrue($lowered['meta']['truncated']);
    }

    public function test_rows_are_read_in_sorted_pages_across_the_chunk_boundary(): void
    {
        // CHUNK_SIZE + 100 rows: proves the writer pages the sorted predicate
        // instead of assuming one slice holds everything (the memory risk).
        $total = ExportAuditLogs::CHUNK_SIZE + 100;
        $this->seedBulk($total);
        $this->packageConfig(['export.max_rows' => $total + 50]);

        $expected = (new AuditLogQuery())->sort('oldest')->toBase()->pluck('auditable_id')->all();
        $this->assertCount($total, $expected);

        $this->actingAsUser();

        $csv = $this->getExport(['format' => 'csv', 'sort' => 'oldest']);
        $this->assertSame((string) $total, (string) $csv->headers->get('X-Audit-Export-Rows'));
        $this->assertSame('false', (string) $csv->headers->get('X-Audit-Export-Truncated'));

        $ids = array_column($this->csvRows($csv->streamedContent()), 'auditable_id');
        $this->assertSame($expected, $ids, 'Chunked reads must preserve the dashboard order across the slice boundary.');
        $this->assertSame('BULK-00001', $ids[0]);
        $this->assertSame('BULK-00600', $ids[$total - 1]);

        $this->assertSame($ids, array_column($this->jsonRows($this->getExport(['format' => 'json', 'sort' => 'oldest'])->streamedContent()), 'auditable_id'));
    }

    // ------------------------------------------------------------------
    // Hidden and masked values stay protected
    // ------------------------------------------------------------------

    public function test_hidden_and_masked_values_stay_protected_in_both_formats(): void
    {
        $this->packageConfig(['masked_fields' => ['email']]);

        // Seeded straight into the columns: the export must not be a way to
        // read back a value the presentation layer is supposed to strip.
        $this->seedAudit(
            id: 'INV-1',
            old: ['password' => 'p@ssw0rd-raw', 'api_token' => 'tok@en-raw', 'email' => 'ada@example.test', 'title' => 'Alpha'],
            new: ['password' => 'p@ssw0rd-new', 'email' => 'ada@example.test', 'credit_card_number' => '4111111111111111', 'title' => 'Beta'],
            metadata: ['reason' => 'annual review', 'secret' => 'sec-raw', 'nested' => ['access_token' => 'nest@ed-raw']],
        );

        $this->actingAsUser();

        foreach (['csv', 'json'] as $format) {
            $body = $this->getExport(['format' => $format])->streamedContent();

            foreach (['p@ssw0rd-raw', 'p@ssw0rd-new', 'tok@en-raw', 'sec-raw', 'nest@ed-raw', '4111111111111111', 'ada@example.test'] as $leak) {
                $this->assertStringNotContainsString($leak, $body, "The {$format} export leaked a protected value.");
            }

            $this->assertStringContainsString('a***@example.test', $body, "The {$format} export must carry the configured mask.");
            $this->assertStringContainsString('annual review', $body, 'Non-sensitive payload still exports.');
            $this->assertStringContainsString('Beta', $body);
        }
    }

    public function test_exported_row_shape_is_the_fixed_column_order_in_both_formats(): void
    {
        $this->seedAudit(id: 'INV-1', model: 'App\\Model\\Invoice', event: 'updated', ip: '203.0.113.7');
        $this->actingAsUser();

        $rows = $this->csvRows($this->getExport(['format' => 'csv'])->streamedContent());
        $this->assertSame(ExportAuditLogs::COLUMNS, $this->parseCsv($this->getExport(['format' => 'csv'])->streamedContent())[0]);
        $this->assertSame(ExportAuditLogs::COLUMNS, array_keys($rows[0]));

        $row = $this->jsonRows($this->getExport(['format' => 'json'])->streamedContent())[0];
        $this->assertSame(ExportAuditLogs::COLUMNS, array_keys($row));
        $this->assertSame('203.0.113.7', $row['ip_address']);
        $this->assertSame('2026-11-25 09:00:00', $row['created_at']);
        $this->assertSame(['name'], $row['changed_fields']);
        // (the API-and-tenant decision): tenant_id is now a written seam and joins the
        // export column order; checksum stays out (still unwritten, v1.0 sign-off).
        $this->assertArrayNotHasKey('checksum', $row);
        $this->assertArrayHasKey('tenant_id', $row);
    }

    public function test_same_predicate_yields_byte_identical_csv_and_stable_json_meta(): void
    {
        $this->seedAudit(id: 'INV-1', model: 'App\\Model\\Invoice');
        $this->seedAudit(id: 'PRJ-1', model: 'App\\Model\\Project');
        $this->actingAsUser();

        $first = $this->getExport(['format' => 'csv'])->streamedContent();
        $second = $this->getExport(['format' => 'csv'])->streamedContent();
        $this->assertNotSame('', $first);
        $this->assertSame($first, $second, 'CSV output is deterministic for a stable predicate.');
        $this->assertCount(3, $this->parseCsv($first), 'header + two records, no forged extras');
        $this->assertStringEndsWith(ExportAuditLogs::CSV_EOL, $first);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $first, 'Every line ending is the RFC 4180 CRLF.');

        $payload = json_decode($this->getExport(['format' => 'json'])->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('generated_at', $payload['meta']);
        $this->assertSame('json', $payload['meta']['format']);
        $this->assertSame(
            ['csv' => 'text/csv; charset=UTF-8', 'json' => 'application/json; charset=UTF-8'],
            ExportAuditLogs::CONTENT_TYPES,
            'Exactly one content type per format.',
        );
    }

    public function test_spreadsheet_formula_and_separator_bearing_values_are_neutralized(): void
    {
        $this->seedAudit(
            id: '=SUM(1,2)',
            user: ['name' => '@cmd|calc'],
            new: ['title' => '=HYPERLINK("http://evil.test")', 'notes' => "line one\nline two, with comma"],
        );
        $this->actingAsUser();

        $body = $this->getExport(['format' => 'csv'])->streamedContent();
        $rows = $this->parseCsv($body);
        $column = static fn (string $name): int => array_search($name, ExportAuditLogs::COLUMNS, true);

        $this->assertCount(2, $rows, 'A stored newline or comma must not forge an extra CSV record.');
        $this->assertStringStartsWith("'", $rows[1][$column('auditable_id')], 'A leading = must not survive as a formula.');
        $this->assertStringStartsWith("'@", $rows[1][$column('user_name')], 'A leading @ must not survive as a formula.');
        $this->assertStringNotContainsString(',=SUM', $body);
        $this->assertStringNotContainsString(',@cmd', $body);

        // Structures are JSON-encoded into the cell, so separators and
        // newlines round-trip inside one quoted field instead of spilling.
        // Object member order is not asserted: MySQL re-sorts JSON keys.
        $decoded = json_decode($rows[1][$column('new_values')], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSameJsonMembers(['title' => '=HYPERLINK("http://evil.test")', 'notes' => "line one\nline two, with comma"], $decoded);
    }

    public function test_the_action_refuses_a_disabled_switch_and_an_unsupported_format_directly(): void
    {
        $this->seedAudit(id: 'INV-1');
        $export = $this->export();

        $this->packageConfig(['export.enabled' => false]);

        $this->expectException(RuntimeException::class);
        $export->document(new AuditLogQuery(), 'csv');
    }

    public function test_the_action_throws_a_validation_exception_for_an_unknown_format(): void
    {
        $this->expectException(ValidationException::class);

        $this->export()->document(new AuditLogQuery(), 'pdf');
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function export(): ExportAuditLogs
    {
        return app(ExportAuditLogs::class);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function getExport(array $query = []): TestResponse
    {
        return $this->get($this->exportUri($query));
    }

    /**
     * The same request with `Accept: application/json`, so a validation
     * failure renders 422 instead of the HTML redirect.
     *
     * @param  array<string, mixed>  $query
     */
    private function getExportJson(array $query = []): TestResponse
    {
        return $this->getJson($this->exportUri($query));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function exportUri(array $query): string
    {
        return '/audit-trail/export' . ($query === [] ? '' : '?' . http_build_query($query));
    }

    private function actingAnUserWithView(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => true);

        $this->actingAsUser();
    }

    /**
     * Re-register the package routes after a config flip — the code-level
     * equivalent of "set the value, then rebuild the route cache"
     * (mirrors AuditDashboardRoutesTest::rebootPackageRoutes()).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function bootExportRoutes(array $overrides = []): void
    {
        $this->packageConfig($overrides);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection());
        (new AuditTrailServiceProvider($this->app))->boot();
        $router->getRoutes()->refreshNameLookups();

        // The route table was rebuilt, so the probe route is gone too.
        $this->probeRegistered = false;
    }

    /**
     * Host-mounted variant that isolates the action's own
     * feature gate and permission re-assert from package route registration.
     */
    private function mountExportRoute(): void
    {
        $router = $this->app['router'];
        $router->get('/host/export', ExportAuditController::class)
            ->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:export'])
            ->name('host.export');
        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * The visible dashboard row ids for the same parameters, produced by the
     * list-page request class (validation, normalization and pagination
     * included) through a probe route registered once per test.
     *
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function dashboardIds(array $query): array
    {
        if (! $this->probeRegistered) {
            $this->probeRegistered = true;

            Route::middleware(['web', 'auth'])->get('/_probe/dashboard', static function (AuditListRequest $request): array {
                return $request->auditQuery()->paginate()->getCollection()->pluck('auditable_id')->all();
            })->name('probe.dashboard');
            $this->app['router']->getRoutes()->refreshNameLookups();
        }

        $response = $this->get('/_probe/dashboard?' . http_build_query($query));
        $response->assertOk();

        return array_values(array_map('strval', $response->json() ?? []));
    }

    /**
     * Dot-key config writes: a list override replaces the shipped list instead
     * of merging into it index by index.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function packageConfig(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('audit-trail.' . $key, $value);
        }

        // Anything caching a config snapshot must be rebuilt with it.
        $this->app->forgetInstance(AuditConfig::class);
        $this->app->forgetInstance(AuditGate::class);
        $this->app->forgetInstance(ExportAuditLogs::class);
    }

    private function defineLoginRoute(): void
    {
        $this->app['router']->get('/login', fn (): string => 'login')->name('login');
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $metadata
     */
    private function seedAudit(
        string $id = 'rec',
        string $event = 'updated',
        array $user = [],
        string $model = 'App\\Model\\Thing',
        array $old = ['name' => 'old'],
        array $new = ['name' => 'new'],
        array $metadata = [],
        ?string $ip = null,
        ?string $source = null,
        string $createdAt = '2026-11-25 09:00:00',
    ): Audit {
        $audit = Audit::newFromEvent([
            'event' => $event,
            'auditable_type' => $model,
            'auditable_id' => $id,
            'old_values' => $old,
            'new_values' => $new,
            'changed_fields' => array_keys($new),
            'metadata' => $metadata,
            'user_id' => $user['id'] ?? null,
            'user_type' => isset($user['id']) ? \Hashox\AuditTrail\Tests\Fixtures\Models\User::class : null,
            'user_name' => $user['name'] ?? null,
            'user_email' => $user['email'] ?? null,
            'ip_address' => $ip,
            'url' => '/probe',
            'method' => 'POST',
            'source' => $source,
            'guard' => 'web',
            'created_at' => $createdAt,
        ]);

        $audit->save();

        return $audit;
    }

    /**
     * Bulk seed without 600 individual Eloquent writes. Ids and timestamps
     * rise together, so the `oldest` sort has one deterministic answer.
     */
    private function seedBulk(int $count): void
    {
        $rows = [];

        foreach (range(1, $count) as $n) {
            $rows[] = [
                'event' => 'updated',
                'auditable_type' => 'App\\Model\\Bulk',
                'auditable_id' => sprintf('BULK-%05d', $n),
                'old_values' => json_encode(['title' => 'old ' . $n]),
                'new_values' => json_encode(['title' => 'new ' . $n]),
                'changed_fields' => json_encode(['title']),
                'created_at' => sprintf('2026-01-01 %02d:%02d:00', intdiv($n, 60) % 24, $n % 60),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table((string) config('audit-trail.table_name'))->insert($chunk);
        }
    }

    /**
     * RFC 4180 reader for the emitted document: CRLF records, quoted fields
     * may carry commas and newlines, "" is an escaped quote. Hand-rolled
     * because `str_getcsv`'s escape semantics are version-dependent (and
     * deprecated since PHP 8.4), and JSON-bearing cells contain backslashes.
     *
     * @return list<list<string>>
     */
    private function parseCsv(string $body): array
    {
        $rows = [];
        $row = [];
        $field = '';
        $quoted = false;
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($quoted) {
                if ($char !== '"') {
                    $field .= $char;

                    continue;
                }

                if (($body[$i + 1] ?? '') === '"') {
                    $field .= '"';
                    ++$i;

                    continue;
                }

                $quoted = false;

                continue;
            }

            if ($char === '"' && $field === '') {
                $quoted = true;

                continue;
            }

            if ($char === ',') {
                $row[] = $field;
                $field = '';

                continue;
            }

            if ($char === "\r" && ($body[$i + 1] ?? '') === "\n") {
                ++$i;
            } elseif ($char !== "\n") {
                $field .= $char;

                continue;
            }

            $row[] = $field;
            $rows[] = $row;
            $row = [];
            $field = '';
        }

        if ($field !== '' || $row !== []) {
            $rows[] = array_merge($row, [$field]);
        }

        return $rows;
    }

    /**
     * Data rows of a CSV export as column-keyed arrays; notice lines (first
     * cell starting with `#`) are skipped by design.
     *
     * @return list<array<string, string>>
     */
    private function csvRows(string $body): array
    {
        $lines = $this->parseCsv($body);
        $header = array_shift($lines);

        $rows = [];

        foreach ($lines as $line) {
            if ($line === [] || ($line[0] ?? '') === '' || str_starts_with($line[0], '#')) {
                continue;
            }

            $row = [];

            foreach ((array) $header as $index => $column) {
                $row[(string) $column] = (string) ($line[$index] ?? '');
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonRows(string $body): array
    {
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        return $decoded['data'] ?? [];
    }
}
