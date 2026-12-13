<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/**
 * Tests the reusable audit query, filter schema,
 * sorting and pagination.
 *
 * Query-layer behavior is exercised directly against the harness driver;
 * request-layer validation/authorization is exercised through a temporary
 * `web`-group route that type-hints {@see AuditListRequest}, so the full
 * form-request pipeline (auth gate → normalize → validate) runs exactly as
 * the dashboard routes will once they land.
 *
 * Audit rows are seeded through the internal write-once factory
 * ({@see Audit::newFromEvent()}) — the same hydration path the capture
 * seam uses — so the tests read real stored data, never fabricated shapes.
 */
final class AuditQueryTest extends TestCase
{
    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();
    }

    // ------------------------------------------------------------------
    // Search covers the eight targets
    // ------------------------------------------------------------------

    public function test_search_matches_every_documented_target_column(): void
    {
        $this->seedAudit(event: 'updated', user: ['name' => 'Ada Lovelace', 'email' => 'ada@example.test'], model: 'App\\Model\\Invoice', id: 'INV-9001', ip: '203.0.113.7', url: '/invoices/9001', changed: ['total']);
        $this->seedAudit(event: 'created', user: ['name' => 'Grace Hopper', 'email' => 'grace@example.test'], model: 'App\\Model\\Project', id: 'PRJ-1', ip: '198.51.100.4', url: '/projects', changed: ['title']);

        foreach ([
            'Lovela' => 'user name',
            'grace@example.test' => 'email',
            'Invoice' => 'model type',
            'INV-9001' => 'record id',
            '203.0.113.7' => 'ip',
            '/invoices/9001' => 'url',
            'created' => 'event',
            'title' => 'changed field',
        ] as $term => $label) {
            $hits = (new AuditLogQuery())->search($term)->toBase()->get();

            self::assertGreaterThanOrEqual(1, $hits->count(), "Search over {$label} ({$term}) must match.");
        }
    }

    public function test_search_returns_only_matching_rows_and_nothing_for_a_miss(): void
    {
        $this->seedAudit(model: 'App\\Model\\Invoice', id: 'INV-1');
        $this->seedAudit(model: 'App\\Model\\Widget', id: 'WDG-2');

        $invoices = (new AuditLogQuery())->search('Invoice')->toBase()->get();
        self::assertCount(1, $invoices);

        $misses = (new AuditLogQuery())->search('NonexistentTerm')->toBase()->get();
        self::assertCount(0, $misses, 'A term present in no column yields an empty, valid page.');
    }

    public function test_like_metacharacters_in_a_search_term_are_matched_literally(): void
    {
        $this->seedAudit(id: 'ORDER-100', user: ['name' => 'A%B']);
        $this->seedAudit(id: 'ORDER-999', user: ['name' => 'Plain']);

        // A literal "100%" must not wildcard-match ORDER-999 — the term is
        // escaped, so a stray % behaves as data, not a wildcard/SQL token.
        $hits = (new AuditLogQuery())->search('100%')->toBase()->get();
        self::assertCount(0, $hits);
    }

    // ------------------------------------------------------------------
    // Filters cover the documented filter set
    // ------------------------------------------------------------------

    public function test_date_range_filter_is_inclusive_and_day_bounded(): void
    {
        $this->seedAudit(id: 'r1', createdAt: '2026-01-05 00:00:30');
        $this->seedAudit(id: 'r2', createdAt: '2026-01-10 12:00:00');
        $this->seedAudit(id: 'r3', createdAt: '2026-02-01 23:59:59');

        $inRange = (new AuditLogQuery())
            ->filters(['date_from' => '2026-01-05', 'date_to' => '2026-01-10'])
            ->toBase()->get();

        self::assertEqualsCanonicalizing(['r1', 'r2'], $inRange->pluck('auditable_id')->all(), 'Both boundary days are inclusive; the range covers whole days.');
    }

    public function test_identity_and_context_filters_narrow_the_result_set(): void
    {
        $user = $this->makeUser(['name' => 'Ada', 'email' => 'ada@example.test']);

        $this->seedAudit(id: 'a1', user: ['id' => $user->getKey(), 'type' => $user::class, 'name' => 'Ada'], event: 'created', model: 'App\\Model\\Invoice', ip: '10.0.0.1', url: '/inv', source: 'http', guard: 'web', changed: ['total']);
        $this->seedAudit(id: 'b2', user: ['id' => 999, 'type' => $user::class, 'name' => 'Bob'], event: 'updated', model: 'App\\Model\\Project', ip: '10.0.0.2', url: '/prj', source: 'console', guard: 'admin', changed: ['status']);

        $cases = [
            ['user_id', (string) $user->getKey(), 1, 'user'],
            ['model', 'App\\Model\\Invoice', 1, 'model'],
            ['events', ['updated'], 1, 'event'],
            ['ip', '10.0.0.1', 1, 'ip'],
            ['url', '/prj', 1, 'url'],
            ['field', 'total', 1, 'changed field'],
            ['source', 'console', 1, 'source'],
            ['guard', 'web', 1, 'guard'],
        ];

        foreach ($cases as [$key, $value, $expected, $label]) {
            $count = (new AuditLogQuery())->filters([$key => $value])->count();
            self::assertSame($expected, $count, "Filter on {$label} must isolate the matching row.");
        }
    }

    public function test_source_filter_translates_the_web_ui_vocabulary_to_stored_values(): void
    {
        $this->seedAudit(id: 'w1', source: 'http');
        $this->seedAudit(id: 'c1', source: 'console');

        self::assertSame(1, (new AuditLogQuery())->filters(['source' => 'web'])->count(), 'UI "web" maps to the stored "http" source.');
        self::assertSame(1, (new AuditLogQuery())->filters(['source' => 'api'])->count(), 'UI "api" also maps to "http" (indistinguishable in the source column).');
        self::assertSame(1, (new AuditLogQuery())->filters(['source' => 'console'])->count());
    }

    public function test_filters_combine_with_and_semantics(): void
    {
        $this->seedAudit(id: 'x1', event: 'updated', model: 'App\\Model\\Invoice', changed: ['total']);
        $this->seedAudit(id: 'x2', event: 'created', model: 'App\\Model\\Invoice', changed: ['total']);
        $this->seedAudit(id: 'x3', event: 'updated', model: 'App\\Model\\Project', changed: ['total']);

        $combined = (new AuditLogQuery())
            ->filters(['event' => null, 'model' => 'App\\Model\\Invoice'])
            ->filters(['events' => ['updated']])
            ->count();

        self::assertSame(1, $combined, 'Multiple filters AND together.');
    }

    // ------------------------------------------------------------------
    // Allowlisted sorting with deterministic ties
    // ------------------------------------------------------------------

    public function test_sort_keys_are_allowlisted_and_order_results(): void
    {
        $this->seedAudit(id: 'early', createdAt: '2026-01-01 08:00:00', user: ['name' => 'Zoe'], model: 'App\\B', event: 'created');
        $this->seedAudit(id: 'late', createdAt: '2026-06-01 08:00:00', user: ['name' => 'Ann'], model: 'App\\A', event: 'deleted');

        $newest = (new AuditLogQuery())->sort('newest')->toBase()->get()->pluck('auditable_id')->all();
        $oldest = (new AuditLogQuery())->sort('oldest')->toBase()->get()->pluck('auditable_id')->all();
        self::assertSame(['late', 'early'], $newest);
        self::assertSame(['early', 'late'], $oldest);

        $byUser = (new AuditLogQuery())->sort('user')->toBase()->get()->pluck('user_name')->all();
        self::assertSame(['Ann', 'Zoe'], $byUser, 'user sort orders by name ascending.');

        $byModel = (new AuditLogQuery())->sort('model')->toBase()->get()->pluck('auditable_type')->all();
        self::assertSame(['App\\A', 'App\\B'], $byModel);

        $byEvent = (new AuditLogQuery())->sort('event')->toBase()->get()->pluck('event')->all();
        self::assertSame(['created', 'deleted'], $byEvent);
    }

    public function test_sorting_breaks_ties_deterministically_on_the_primary_key(): void
    {
        // Identical created_at across rows — the id tiebreaker must make the
        // order stable and repeatable, not dependent on storage order.
        $ts = '2026-03-03 12:00:00';
        foreach (['t1', 't2', 't3', 't4'] as $id) {
            $this->seedAudit(id: $id, createdAt: $ts);
        }

        $first = (new AuditLogQuery())->sort('newest')->toBase()->get()->pluck('auditable_id')->all();
        $second = (new AuditLogQuery())->sort('newest')->toBase()->get()->pluck('auditable_id')->all();

        self::assertSame($first, $second, 'Tie-broken ordering is deterministic across runs.');
        self::assertSame(['t4', 't3', 't2', 't1'], $first, 'Equal timestamps fall back to id desc.');
    }

    public function test_an_unknown_sort_key_is_rejected_not_silently_defaulted(): void
    {
        $this->expectException(ValidationException::class);
        (new AuditLogQuery())->sort('password');
    }

    public function test_a_raw_sql_sort_fragment_never_reaches_the_query(): void
    {
        $this->expectException(ValidationException::class);
        (new AuditLogQuery())->sort('created_at); DROP TABLE audit_logs; --');
    }

    // ------------------------------------------------------------------
    // Pagination: default 25, empty and out-of-range pages are safe
    // ------------------------------------------------------------------

    public function test_pagination_defaults_to_the_configured_page_size(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->seedAudit(id: (string) $i);
        }

        $page = (new AuditLogQuery())->paginate();

        self::assertInstanceOf(LengthAwarePaginator::class, $page);
        self::assertCount(25, $page->items(), 'Default page size is 25.');
        self::assertSame(30, $page->total());
        self::assertSame(2, $page->lastPage());
    }

    public function test_empty_result_set_paginates_to_an_empty_first_page(): void
    {
        $page = (new AuditLogQuery())->filters(['model' => 'App\\NothingHere'])->paginate();

        self::assertCount(0, $page->items());
        self::assertSame(0, $page->total());
        self::assertSame(1, $page->currentPage(), 'An empty set still yields a valid page 1.');
    }

    public function test_out_of_range_pages_are_clamped_safely(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->seedAudit(id: (string) $i);
        }

        // Page beyond the end renders the last real page, not an error.
        $beyond = (new AuditLogQuery())->paginate(9999);
        self::assertSame(2, $beyond->currentPage());
        self::assertCount(5, $beyond->items());

        // Page below 1 normalizes to page 1.
        $below = (new AuditLogQuery())->paginate(-3);
        self::assertSame(1, $below->currentPage());
        self::assertCount(25, $below->items());
    }

    public function test_explicit_page_size_is_honored_within_bounds(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->seedAudit(id: (string) $i);
        }

        $page = (new AuditLogQuery())->perPage(5)->paginate();
        self::assertCount(5, $page->items());
    }

    public function test_page_size_beyond_the_max_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new AuditLogQuery())->perPage(AuditLogQuery::MAX_PER_PAGE + 1);
    }

    // ------------------------------------------------------------------
    // Invalid values rejected/normalized consistently (query layer)
    // ------------------------------------------------------------------

    public function test_malformed_dates_are_rejected_by_the_query_layer(): void
    {
        $rejected = 0;
    
        foreach (['2026-13-40', 'not-a-date', '2026-02-30', '01-05-2026', '2026-00-15'] as $bad) {
            try {
                (new AuditLogQuery())->filters(['date_from' => $bad])->count();
                self::fail("Expected {$bad} to be rejected.");
            } catch (ValidationException) {
                $rejected++;
            }
        }
    
        self::assertSame(5, $rejected, 'Every malformed wire value is rejected before SQL runs.');
    }

    public function test_inverted_date_range_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new AuditLogQuery())->filters(['date_from' => '2026-05-01', 'date_to' => '2026-01-01'])->count();
    }

    public function test_non_numeric_identifier_filters_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new AuditLogQuery())->filters(['user_id' => '1 OR 1=1'])->count();
    }

    // ------------------------------------------------------------------
    // Request layer — authorization + validation via a real route
    // ------------------------------------------------------------------

    public function test_unauthenticated_request_is_denied_by_default_secure_config(): void
    {
        $this->registerRequestRoute();

        $response = $this->getJson('/_audit_list');

        $response->assertStatus(403, 'Guests are denied while requires_login is on.');
    }

    public function test_authenticated_request_passes_when_no_permission_gate_is_defined(): void
    {
        $this->registerRequestRoute();
        $this->actingAsUser();

        $response = $this->getJson('/_audit_list');

        $response->assertOk()->assertJsonStructure(['total', 'current_page']);
    }

    public function test_defined_view_permission_gate_is_enforced(): void
    {
        Gate::define('audit-trail.view', static fn (): bool => false);
        $this->registerRequestRoute();
        $this->actingAsUser();

        $this->getJson('/_audit_list')->assertStatus(403);
    }

    public function test_request_rejects_invalid_sort_and_malformed_date_range(): void
    {
        $this->registerRequestRoute();
        $this->actingAsUser();

        $response = $this->getJson('/_audit_list?sort=DROP&date_from=2026-13-40&date_to=bad');

        $response->assertStatus(422);
        $errors = $response->json('errors');
        self::assertArrayHasKey('sort', $errors);
        self::assertArrayHasKey('date_from', $errors);
        self::assertArrayHasKey('date_to', $errors);
    }

    public function test_request_normalizes_missing_pagination_values_to_defaults(): void
    {
        $this->registerRequestRoute();
        $this->actingAsUser();

        for ($i = 1; $i <= 30; $i++) {
            $this->seedAudit(id: (string) $i);
        }

        $response = $this->getJson('/_audit_list');

        $response->assertOk();
        self::assertSame(25, $response->json('per_page'), 'Omitted per_page normalizes to the 25 default.');
        self::assertSame(1, $response->json('current_page'));
    }

    public function test_request_rejects_out_of_range_page_size_and_negative_page(): void
    {
        $this->registerRequestRoute();
        $this->actingAsUser();

        $this->getJson('/_audit_list?per_page=500')->assertStatus(422);
        $this->getJson('/_audit_list?page=0')->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Schema exposure — themes render controls without duplicating logic
    // ------------------------------------------------------------------

    public function test_schema_exposes_the_full_filter_sort_and_pagination_vocabulary(): void
    {
        $schema = AuditLogQuery::schema();

        self::assertCount(8, $schema['search']['fields'], 'eight search targets.');

        $filterKeys = array_column($schema['filters'], 'key');
        foreach (AuditLogQuery::FILTER_KEYS as $key) {
            self::assertContains($key, $filterKeys, "Filter {$key} must be described for the themes.");
        }

        self::assertSame(['newest', 'oldest', 'user', 'model', 'event'], $schema['sorts']['options']);
        self::assertSame(25, $schema['pagination']['default_size']);
        self::assertSame(AuditLogQuery::MAX_PER_PAGE, $schema['pagination']['max_size']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $user
     * @param  list<string>  $changed
     */
    private function seedAudit(
        string $id = 'rec',
        string $event = 'updated',
        array $user = [],
        string $model = 'App\\Model\\Thing',
        ?string $ip = null,
        ?string $url = null,
        ?string $source = null,
        ?string $guard = null,
        array $changed = ['name'],
        string $createdAt = '2026-11-25 09:00:00',
    ): Audit {
        $audit = Audit::newFromEvent([
            'event' => $event,
            'auditable_type' => $model,
            'auditable_id' => $id,
            'old_values' => ['name' => 'old'],
            'new_values' => ['name' => 'new'],
            // changed_fields is stored exactly as handed (the capture-time
            // event gating is an concern, not a query concern; these
            // tests read the JSON column directly).
            'changed_fields' => $changed,
            'user_id' => $user['id'] ?? null,
            'user_type' => $user['type'] ?? null,
            'user_name' => $user['name'] ?? null,
            'user_email' => $user['email'] ?? null,
            'ip_address' => $ip,
            'url' => $url,
            'method' => $url === null ? null : 'POST',
            'source' => $source,
            'guard' => $guard,
            'created_at' => $createdAt,
        ]);

        $audit->save();

        return $audit;
    }

    /**
     * A throwaway web-group route that resolves the FormRequest, so the real
     * authorization + validation pipeline runs. Returns the paginated shape
     * the dashboard controller will eventually produce.
     */
    private function registerRequestRoute(): void
    {
        Route::middleware('web')->get('/_audit_list', function (AuditListRequest $request): array {
            $page = $request->auditQuery()->paginate($request->integer('page'));

            return [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'data' => $page->items(),
            ];
        });
    }
}
