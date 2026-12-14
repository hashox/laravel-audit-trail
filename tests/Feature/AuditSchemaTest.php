<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tests column completeness,
 * required indexes, JSON round-trip + string/integer auditable_id
 * mass-assignment resistance, and migrate/rollback +
 * storage-contract behavior on the active driver (CI runs this
 * suite against every database in the support matrix via DB_* env).
 *
 * The base migration is the publishable consumer-owned stub, so it is not
 * auto-loaded by the provider; each test executes the stub file the same
 * way `php artisan migrate` would after publishing (the library has no
 * artisan binary — Testbench harness convention).
 */
final class AuditSchemaTest extends TestCase
{
    private const MIGRATION_FILE = __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php';

    /**
     * The stub returns an anonymous class; re-`require`ing the file in one
     * PHP process would re-declare it, so the instance is cached and its
     * up()/down() are simply re-invoked like artisan does across commands.
     */
    private static ?object $baseMigration = null;

    private function baseMigration(): object
    {
        return self::$baseMigration ??= (require self::MIGRATION_FILE);
    }

    /**
     * Run the publishable stub's up() against the current connection.
     */
    private function migrateUp(): void
    {
        $this->baseMigration()->up();
    }

    private function migrateDown(): void
    {
        $this->baseMigration()->down();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAudit(array $overrides = []): Audit
    {
        return Audit::newFromEvent(array_merge([
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '1',
            'event' => 'created',
            'created_at' => '2026-11-24 10:00:00',
        ], $overrides));
    }

    // ------------------------------------------------------------------
    // Entity fields
    // ------------------------------------------------------------------

    public function test_schema_contains_every_required_section_13_1_column(): void
    {
        $this->migrateUp();

        foreach ([
            'id', 'user_id', 'user_type', 'user_name', 'user_email',
            'auditable_type', 'auditable_id', 'event',
            'old_values', 'new_values', 'changed_fields',
            'ip_address', 'user_agent', 'url', 'method', 'source', 'request_id', 'guard',
            'tenant_id', 'metadata', 'checksum', 'created_at',
        ] as $column) {
            self::assertTrue(
                Schema::hasColumn('audit_logs', $column),
                "column [{$column}] missing from the audit table.",
            );
        }

        // Write-once rows: defines no updated_at and freezes.
        self::assertFalse(Schema::hasColumn('audit_logs', 'updated_at'));
    }

    // ------------------------------------------------------------------
    // Required indexes
    // ------------------------------------------------------------------

    public function test_required_section_13_2_indexes_are_present(): void
    {
        $this->migrateUp();

        foreach ([
            'audit_auditable_index',   // auditable_type + auditable_id
            'audit_user_index',        // user_id + user_type
            'audit_event_index',       // event
            'audit_created_at_index',  // created_at
        ] as $index) {
            self::assertTrue(
                Schema::hasIndex('audit_logs', $index),
                "index [{$index}] missing.",
            );
        }
    }

    // ------------------------------------------------------------------
    // JSON round-trip, string + integer auditable_id
    // ------------------------------------------------------------------

    public function test_json_values_round_trip_through_the_storage_contract(): void
    {
        $this->migrateUp();

        $audit = $this->makeAudit([
            'old_values' => ['title' => 'First', 'nested' => ['a' => 1, 'b' => [2, 3]]],
            'new_values' => ['title' => 'Second'],
            'changed_fields' => ['title'],
            'metadata' => ['locale' => 'en', 'flags' => ['x', 'y']],
        ]);

        $this->app->make(AuditStorage::class)->write($audit);
        self::assertNotNull($audit->id, 'write() must hydrate the primary key.');

        $fresh = Audit::query()->findOrFail($audit->id);

        // Members/values must survive untouched; object member order is not part
        // of the contract (MySQL stores JSON objects key-sorted), while the JSON
        // array in changed_fields keeps its positional meaning.
        self::assertSameJsonMembers(['title' => 'First', 'nested' => ['a' => 1, 'b' => [2, 3]]], $fresh->old_values);
        self::assertSame(['title' => 'Second'], $fresh->new_values);
        self::assertSame(['title'], $fresh->changed_fields);
        self::assertSameJsonMembers(['locale' => 'en', 'flags' => ['x', 'y']], $fresh->metadata);
    }

    public function test_auditable_id_supports_string_and_integer_keys(): void
    {
        $this->migrateUp();
        $storage = $this->app->make(AuditStorage::class);

        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $storage->write($this->makeAudit(['auditable_type' => 'App\\UuidModel', 'auditable_id' => $uuid]));
        $storage->write($this->makeAudit(['auditable_type' => 'App\\IntModel', 'auditable_id' => '42']));

        self::assertSame($uuid, Audit::query()->where('auditable_type', 'App\\UuidModel')->value('auditable_id'));
        self::assertSame('42', (string) Audit::query()->where('auditable_type', 'App\\IntModel')->value('auditable_id'));
    }

    // ------------------------------------------------------------------
    // Mass-assignment resistance
    // ------------------------------------------------------------------

    public function test_normal_mass_assignment_cannot_create_or_edit_audit_logs(): void
    {
        $this->migrateUp();

        $payload = [
            'user_id' => 1,
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '7',
            'event' => 'updated',
            'new_values' => ['title' => 'hijacked'],
            'created_at' => '2026-11-24 10:00:00',
        ];

        // An empty $fillable makes the model totally guarded: fill() either
        // throws (MassAssignmentException, fast path) or discards every
        // key — in both cases no attribute may be set.
        $model = new Audit();
        $fillThrew = false;

        try {
            $model->fill($payload);
        } catch (MassAssignmentException) {
            $fillThrew = true;
        }

        self::assertTrue($fillThrew || $model->getAttributes() === [], 'fill() must reject or discard every key.');

        // create() therefore cannot persist a row: rejected before the insert
        // (totally guarded / strict) or by the NOT NULL columns (lenient).
        try {
            Audit::create($payload);
            self::fail('Mass-assigned create() must not persist an audit row.');
        } catch (QueryException | MassAssignmentException) {
            // Both outcomes prove; which one fires depends on the
            // host app's strictness flags — never a silent write either way.
        }

        self::assertSame(0, Audit::query()->count(), 'No audit row may exist after a mass-assigned create().');

        // Editing an existing row through the model's assignment path is
        // impossible: rejected outright (or silently discarded in lenient
        // apps) and never persisted.
        $stored = $this->makeAudit(['event' => 'created']);
        $this->app->make(AuditStorage::class)->write($stored);

        try {
            $stored->fill(['event' => 'tampered'])->save();
        } catch (MassAssignmentException) {
            // Expected under total guard / strict mode — nothing was written.
        }

        self::assertSame('created', Audit::query()->findOrFail($stored->id)->event);
    }

    // ------------------------------------------------------------------
    // Migration/rollback + configurable table on the active driver
    // ------------------------------------------------------------------

    public function test_migrate_and_rollback_round_trip_on_the_active_driver(): void
    {
        $this->migrateUp();
        self::assertTrue(Schema::hasTable('audit_logs'));

        $this->migrateDown();
        self::assertFalse(Schema::hasTable('audit_logs'));

        // Re-runnable (guarded up()): rollback → migrate again succeeds.
        $this->migrateUp();
        self::assertTrue(Schema::hasTable('audit_logs'));
    }

    public function test_configured_table_name_is_honored_by_migration_model_and_storage(): void
    {
        config(['audit-trail.table_name' => 'custom_audit_trail']);

        $this->migrateUp();
        self::assertTrue(Schema::hasTable('custom_audit_trail'));
        self::assertFalse(Schema::hasTable('audit_logs'));

        $audit = $this->makeAudit();
        $this->app->make(AuditStorage::class)->write($audit);

        self::assertSame('custom_audit_trail', $audit->getTable());
        self::assertSame(1, DB::table('custom_audit_trail')->count(), 'Storage must write to the configured table.');
    }

    public function test_storage_writes_many_and_privacy_seams_scope_to_the_configured_table(): void
    {
        $this->migrateUp();
        $storage = $this->app->make(AuditStorage::class);
        self::assertInstanceOf(DatabaseStorage::class, $storage);
        self::assertSame($storage, $this->app->make(AuditManager::class)->storage(), 'Manager storage seam resolves the bound driver.');

        $batch = [
            $this->makeAudit(['user_id' => 101, 'user_type' => 'App\\User', 'user_name' => 'Alice', 'user_email' => 'alice@example.test']),
            $this->makeAudit(['user_id' => 101, 'user_type' => 'App\\User', 'event' => 'updated']),
            $this->makeAudit(['user_id' => 202, 'user_type' => 'App\\User', 'event' => 'deleted']),
        ];
        $storage->writeMany($batch);

        foreach ($batch as $audit) {
            self::assertNotNull($audit->id, 'writeMany() must hydrate ids.');
        }
        self::assertSame(3, Audit::query()->count());
        self::assertNotNull(Audit::query()->orderBy('id')->first()?->created_at, 'created_at defaults on write ( required).');

        // anonymize: identity gone, events kept.
        $anonymized = $storage->anonymizeByUser(101, 'App\\User');
        self::assertSame(2, $anonymized);

        $row = Audit::query()->where('event', 'created')->firstOrFail();
        self::assertNull($row->user_id);
        self::assertNull($row->user_type);
        self::assertSame(DatabaseStorage::ANONYMIZED_PLACEHOLDER, $row->user_name);
        self::assertSame(DatabaseStorage::ANONYMIZED_PLACEHOLDER, $row->user_email);

        // delete: only the named user's rows are removed.
        $removed = $storage->deleteByUser(202);
        self::assertSame(1, $removed);
        self::assertSame(2, Audit::query()->count(), 'Anonymized (user_id null) rows must survive deleteByUser().');
    }

    protected function tearDown(): void
    {
        try {
            $this->migrateDown();
        } catch (Throwable) {
            // Table already dropped by the rollback test — hermetic either way.
        }

        parent::tearDown();
    }
}
