<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Services\AuditIntegrityService;
use Hashox\AuditTrail\Storage\DatabaseStorage;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Tests\Fixtures\Models\Admin;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tests optional hash-chain evidence and verifiable
 * archive storage (`checksum`, the integrity decision).
 *
 * Shipped-disabled defaults + zero-cost write path + fail-closed archive
 * command; the integrity decision's content guard (canonicalization, algorithm, key
 * handling, ordering, concurrency all fixed); verification detects
 * modified rows and broken chain links and handles legacy unhashed rows
 * explicitly; idempotent, retention-eligible archiving that retains
 * hashes; archiving never deletes source rows and archived records stay
 * queryable through the storage-contract surface; the tamper-evidence
 * (not legal certification) framing is stated in ADR and config docs.
 *
 * Rows are written through the REAL storage seam (DatabaseStorage::write →
 * writeMany) so the integrity hook under test is the shipped one. The base
 * stub + the runtime migration are applied manually (the provider's
 * runtime loading stays gated on `migrations.load`, and anonymous migration
 * classes must be require'd once per process — the retention-test pattern).
 */
final class AuditIntegrityArchiveTest extends TestCase
{
    private static ?object $baseMigration = null;

    private static ?object $integrityMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        self::$integrityMigration ??= (require __DIR__ . '/../../database/migrations-runtime/2026_12_10_000001_add_integrity_and_archive_tables.php');
        self::$integrityMigration->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Test order must not decide the config: every test starts from the
        // shipped defaults (both features OFF) and opts in explicitly.
        $this->packageConfig([
            'integrity.enabled' => false,
            'integrity.chain' => true,
            'integrity.key' => null,
            'archive.enabled' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Disabled by default, zero cost while off, fail-closed archive
    // ------------------------------------------------------------------

    public function test_integrity_and_archive_ship_disabled_by_default(): void
    {
        $shipped = require __DIR__ . '/../../config/audit-trail.php';

        self::assertFalse($shipped['integrity']['enabled'], 'Integrity must default to disabled.');
        self::assertTrue($shipped['integrity']['chain'], 'Chaining is the enabled-mode default.');
        self::assertNull($shipped['integrity']['key'], 'No committed key literal — env placeholder only.');
        self::assertFalse($shipped['archive']['enabled'], 'The archive path must default to disabled.');

        // Drift guard: runtime defaults agree with the shipped file and the
        // frozen SPEC_DEFAULTS map (the ConfigPublishingTest bijection).
        foreach (['integrity.enabled', 'integrity.chain', 'integrity.key', 'archive.enabled'] as $key) {
            self::assertSame(
                AuditConfig::SPEC_DEFAULTS[$key],
                config('audit-trail.' . $key),
                "Runtime default of {$key} drifted from the documented default under the integrity decision.",
            );
        }
    }

    public function test_write_path_is_unchanged_while_integrity_is_disabled(): void
    {
        $audit = $this->writeAuditRow();

        $stored = DB::table('audit_logs')->where('id', $audit->id)->first();

        self::assertNotNull($stored);
        self::assertNull($stored->checksum, 'Checksum stays NULL while integrity.enabled is false.');
        self::assertNull($stored->prev_hash, 'No chain link is recorded while disabled.');
        self::assertFalse(
            array_key_exists('checksum', $audit->getAttributes()),
            'The write path computes nothing while disabled (byte-for-byte).',
        );
    }

    public function test_archive_command_fails_closed_while_disabled(): void
    {
        $this->seedAgedRow();

        $exit = Artisan::call('audit-trail:archive', ['--no-interaction' => true]);
        $output = Artisan::output();

        self::assertSame(1, $exit, 'Archiving must refuse to run while archive.enabled is false.');
        self::assertStringContainsString('archive.enabled is false', $output);
        self::assertSame(0, DB::table('audit_logs_archive')->count(), 'Fail-closed means nothing was copied.');
        self::assertSame(1, Audit::query()->count(), 'Fail-closed means nothing was deleted either.');
    }

    public function test_archive_command_reports_a_missing_archive_table(): void
    {
        // Consumer with migrations.load=false who never created the table
        // (the integrity decision): a migrate hint, never a raw SQL error.
        Schema::dropIfExists('audit_logs_archive');
        $this->packageConfig(['archive.enabled' => true]);

        $exit = Artisan::call('audit-trail:archive', ['--no-interaction' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('does not exist', Artisan::output());
    }

    // ------------------------------------------------------------------
    // The ADR fixes every open decision; framing is honest
    // ------------------------------------------------------------------

    public function test_adr_0006_fixes_canonicalization_algorithm_key_ordering_and_concurrency(): void
    {
        $adr = strtolower((string) file_get_contents(__DIR__ . '/../../docs/adr/0006-integrity-and-archive.md'));

        self::assertNotSame('', $adr, 'the integrity decision must exist.');

        // The five decisions the feature demands are fixed in the ADR.
        self::assertStringContainsString('at-canon-1', $adr, 'Canonicalization rules frozen.');
        self::assertStringContainsString('hmac-sha256', $adr, 'Algorithm fixed, no config surface.');
        self::assertStringContainsString('rotation is not supported', $adr, 'Key handling fixed.');
        self::assertStringContainsString('ascending `id`', $adr, 'Chain ordering fixed.');
        self::assertStringContainsString('for update', $adr, 'Concurrency behavior fixed (chain-head lock).');

        // The standing framing, in the ADR and in the shipped config docs.
        self::assertStringContainsString('not legal certification', $adr, 'Tamper evidence framing.');
        self::assertStringContainsString('unclaimed', $adr, 'External archive drivers stay extension points.');

        $configDocs = strtolower(file_get_contents(__DIR__ . '/../../config/audit-trail.php') ?: '');
        self::assertStringContainsString('tamper', $configDocs, 'Config docs carry the framing.');
        self::assertStringContainsString('never a committed literal', $configDocs, 'Safeguard: key placeholder rule documented.');
    }

    // ------------------------------------------------------------------
    // Verification: modified rows, broken links, legacy rows
    // ------------------------------------------------------------------

    public function test_chained_writes_verify_clean_and_record_prev_hash_links(): void
    {
        $this->packageConfig(['integrity.enabled' => true]);

        $first = $this->writeAuditRow();
        $second = $this->writeAuditRow(['event' => 'deleted']);
        $third = $this->writeAuditRow(['event' => 'created']);

        foreach ([$first, $second, $third] as $audit) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $audit->checksum, 'HMAC-SHA256 hex digest.');
        }

        // The integrity decision: each row records its predecessor's digest.
        self::assertNull($first->prev_hash, 'Genesis head chains from NULL.');
        self::assertSame($first->checksum, $second->prev_hash);
        self::assertSame($second->checksum, $third->prev_hash);

        $report = app(AuditIntegrityService::class)->verify();

        self::assertSame(3, $report['scanned']);
        self::assertSame(3, $report['verified']);
        self::assertSame(0, $report['unhashed']);
        self::assertSame(0, $report['checksum_mismatches'] + $report['chain_link_mismatches']);

        $exit = Artisan::call('audit-trail:verify', ['--no-interaction' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('verification passed', Artisan::output());
    }

    public function test_verification_detects_a_modified_stored_value(): void
    {
        $this->packageConfig(['integrity.enabled' => true]);

        $audit = $this->writeAuditRow();
        $this->writeAuditRow();

        // QA scenario: modify a stored value behind the package's back.
        DB::table('audit_logs')->where('id', $audit->id)
            ->update(['new_values' => json_encode(['title' => 'Tampered'])]);

        $report = app(AuditIntegrityService::class)->verify();

        self::assertSame(1, $report['checksum_mismatches'], 'A modified row is detected.');
        self::assertSame(0, $report['chain_link_mismatches']);
        self::assertSame($audit->id, $report['failures'][0]['id']);
        self::assertSame('checksum_mismatch', $report['failures'][0]['reason']);

        $exit = Artisan::call('audit-trail:verify', ['--no-interaction' => true]);

        self::assertSame(1, $exit, 'Exit code is the alerting signal.');
        self::assertStringContainsString('MODIFIED', Artisan::output());
    }

    public function test_verification_detects_a_broken_chain_link_from_a_deleted_row(): void
    {
        $this->packageConfig(['integrity.enabled' => true]);

        $this->writeAuditRow();
        $middle = $this->writeAuditRow(['event' => 'deleted']);
        $last = $this->writeAuditRow(['event' => 'created']);

        // A predecessor disappears (prune/erasure/attack): the successor's
        // recorded link no longer matches the row the walk actually sees.
        DB::table('audit_logs')->where('id', $middle->id)->delete();

        $report = app(AuditIntegrityService::class)->verify();

        self::assertSame(2, $report['scanned']);
        self::assertSame(0, $report['checksum_mismatches'], 'The surviving rows themselves are intact.');
        self::assertSame(1, $report['chain_link_mismatches'], 'The broken link is detected.');
        self::assertSame($last->id, $report['failures'][0]['id']);
        self::assertNotNull($report['failures'][0]['previous_id'], 'The failure names the walked predecessor.');

        $exit = Artisan::call('audit-trail:verify', ['--no-interaction' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('BROKEN CHAIN LINK', Artisan::output());
    }

    public function test_legacy_unhashed_rows_are_reported_explicitly_and_never_fail(): void
    {
        // Row written while the feature was off (the pre-v2.0 install shape).
        $legacy = $this->writeAuditRow();
        $this->packageConfig(['integrity.enabled' => true]);
        $hashed = $this->writeAuditRow();

        $report = app(AuditIntegrityService::class)->verify();

        self::assertSame(2, $report['scanned']);
        self::assertSame(1, $report['unhashed'], 'Legacy rows are counted explicitly.');
        self::assertSame([$legacy->id], $report['unhashed_ids']);
        self::assertSame(1, $report['verified'], 'The chained successor verifies under the genesis fallback.');
        self::assertSame(0, $report['checksum_mismatches'] + $report['chain_link_mismatches'], 'Unhashed is NEVER a failure.');

        $exit = Artisan::call('audit-trail:verify', ['--no-interaction' => true]);

        self::assertSame(0, $exit, 'Unhashed rows only warn.');
        $output = Artisan::output();
        self::assertStringContainsString('legacy row(s) carry no checksum', $output);
        self::assertStringContainsString('rechain()', $output);
        self::assertNotNull($hashed->checksum);
    }

    public function test_rechain_repairs_mismatches_and_folds_in_legacy_rows(): void
    {
        $this->packageConfig(['integrity.enabled' => true]);
        $this->writeAuditRow();
        $middle = $this->writeAuditRow(['event' => 'deleted']);
        $this->writeAuditRow(['event' => 'created']);
        DB::table('audit_logs')->where('id', $middle->id)->delete();

        $integrity = app(AuditIntegrityService::class);
        self::assertSame(1, $integrity->verify()['chain_link_mismatches']);

        $rewritten = $integrity->rechain();

        self::assertSame(1, $rewritten, 'Only the deleted row\'s successor needs re-linking; the intact head is left untouched.');

        $report = $integrity->verify();
        self::assertSame(0, $report['checksum_mismatches'] + $report['chain_link_mismatches'], 'The chain verifies clean after the sanctioned repair.');
        self::assertSame(2, $report['verified']);
    }

    public function test_unchained_mode_stores_standalone_digests_with_null_link(): void
    {
        // unchained option (the integrity decision): chain=false degrades to
        // per-row checksums; prev_hash stays NULL and verification passes.
        $this->packageConfig(['integrity.enabled' => true, 'integrity.chain' => false]);

        $first = $this->writeAuditRow();
        $second = $this->writeAuditRow(['event' => 'deleted']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $first->checksum);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $second->checksum);
        self::assertNotSame($first->checksum, $second->checksum, 'Different content yields different digests.');

        // Unchained digests are pure content functions: identical content in
        // the same second yields an identical digest (no predecessor token).
        $twin = $this->writeAuditRow();
        self::assertSame($first->checksum, $twin->checksum);
        self::assertNull($first->prev_hash);
        self::assertNull($second->prev_hash);

        $report = app(AuditIntegrityService::class)->verify();
        self::assertSame(3, $report['verified']);
        self::assertSame(0, $report['checksum_mismatches'] + $report['chain_link_mismatches']);
    }

    // ------------------------------------------------------------------
    // Archive: copies, idempotent, eligible, hashes retained,
    // source kept, records queryable
    // ------------------------------------------------------------------

    public function test_archive_copies_eligible_rows_retaining_hashes_and_keeping_source(): void
    {
        $this->packageConfig(['integrity.enabled' => true, 'archive.enabled' => true]);

        $aged = $this->seedAgedRow();
        $recent = $this->writeAuditRow();

        $sourceBefore = $this->tableSnapshot('audit_logs');

        $exit = Artisan::call('audit-trail:archive', ['--no-interaction' => true]);
        $output = Artisan::output();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Source rows were NOT deleted', $output, 'Stated on every run.');

        // The source table is untouched — byte-for-byte.
        self::assertSame($sourceBefore, $this->tableSnapshot('audit_logs'));
        self::assertSame(2, Audit::query()->count());

        // Exactly the eligible row was copied, hashes retained verbatim.
        $archived = DB::table('audit_logs_archive')->get();
        self::assertCount(1, $archived);
        self::assertSame($aged->id, (int) $archived[0]->id, 'The source id IS the archive PK.');
        self::assertSame($aged->checksum, $archived[0]->checksum, 'Checksums are retained.');
        self::assertSame($aged->prev_hash, $archived[0]->prev_hash, 'Chain links are retained.');
        self::assertNotNull($archived[0]->archived_at);

        // the archived copies verify through the same seam.
        $report = app(AuditIntegrityService::class)->verify(archive: true);
        self::assertSame(1, $report['verified']);
        self::assertSame(0, $report['checksum_mismatches'] + $report['chain_link_mismatches']);

        $exit = Artisan::call('audit-trail:verify', ['--archive' => true, '--no-interaction' => true]);
        self::assertSame(0, $exit);
        self::assertNotNull($recent->checksum);
    }

    public function test_archiving_the_same_rows_twice_is_idempotent(): void
    {
        $this->packageConfig(['integrity.enabled' => true, 'archive.enabled' => true]);

        $this->seedAgedRow();
        $this->seedAgedRow(['event' => 'deleted']);

        // QA scenario: archive the same eligible set twice and compare.
        Artisan::call('audit-trail:archive', ['--no-interaction' => true]);
        $firstOutput = Artisan::output();
        $archiveAfterFirst = $this->tableSnapshot('audit_logs_archive');
        $sourceAfterFirst = $this->tableSnapshot('audit_logs');

        $exit = Artisan::call('audit-trail:archive', ['--no-interaction' => true]);
        $secondOutput = Artisan::output();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Archived 2 of 2', $firstOutput);
        self::assertStringContainsString('Archived 0 of 2', $secondOutput, 'The retry copies nothing new.');
        self::assertStringContainsString('2 already archived', $secondOutput);

        // No duplicates, archived_at of the first archival is the
        // evidence and is never refreshed.
        self::assertSame($archiveAfterFirst, $this->tableSnapshot('audit_logs_archive'));
        self::assertSame(2, DB::table('audit_logs_archive')->count());
        self::assertSame($sourceAfterFirst, $this->tableSnapshot('audit_logs'), 'Source untouched by both runs.');

        // Verification results are stable across the double archive.
        $source = app(AuditIntegrityService::class)->verify();
        $archive = app(AuditIntegrityService::class)->verify(archive: true);
        self::assertSame(0, $source['checksum_mismatches'] + $source['chain_link_mismatches']);
        self::assertSame(2, $archive['verified']);
        self::assertSame(0, $archive['checksum_mismatches'] + $archive['chain_link_mismatches']);
    }

    public function test_archive_respects_retention_eligibility_and_keep_forever_models(): void
    {
        $this->packageConfig([
            'archive.enabled' => true,
            'retention.days' => 90,
            'retention.keep_forever_models' => [Admin::class],
        ]);

        $cutoff = Carbon::now()->subDays(90);
        $before = $this->seedAgedRow(['created_at' => $cutoff->copy()->subMinute()->format('Y-m-d H:i:s')]);
        $at = $this->seedAgedRow(['created_at' => $cutoff->format('Y-m-d H:i:s')]);
        $protected = $this->seedAgedRow(['auditable_type' => Admin::class]);

        Artisan::call('audit-trail:archive', ['--no-interaction' => true]);

        $archivedIds = DB::table('audit_logs_archive')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        self::assertSame([$before->id], $archivedIds, 'Strictly-older rule + keep-forever exclusion, exactly like prune.');
        self::assertSame(3, Audit::query()->count(), 'Nothing was deleted.');
        self::assertNotNull($at->id);
        self::assertNotNull($protected->id);
    }

    public function test_archived_records_stay_queryable_through_the_storage_contract_surface(): void
    {
        $this->packageConfig(['integrity.enabled' => true, 'archive.enabled' => true]);

        $aged = $this->seedAgedRow();
        Artisan::call('audit-trail:archive', ['--no-interaction' => true]);

        // The integrity decision: the Audit-shaped builder hydrates archived rows
        // with the frozen casts and the model's accessors.
        $archived = app(AuditIntegrityService::class)->archiveQuery()->whereKey($aged->id)->first();

        self::assertInstanceOf(Audit::class, $archived);
        self::assertSame('updated', $archived->event);
        self::assertSame(Article::class, $archived->auditable_type);
        self::assertSame(['title' => 'Beta'], $archived->new_values, 'The frozen  JSON casts apply to archived rows.');
        self::assertSame($aged->checksum, $archived->checksum, 'The retained hash hydrates unchanged.');
        self::assertInstanceOf(Carbon::class, $archived->created_at);
    }

    public function test_privacy_erasure_covers_archived_copies(): void
    {
        $this->packageConfig(['integrity.enabled' => true, 'archive.enabled' => true]);

        $aged = $this->seedAgedRow([
            'user_id' => 7,
            'user_type' => 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\User',
            'user_name' => 'Erasure Target',
            'user_email' => 'target@example.test',
        ]);
        Artisan::call('audit-trail:archive', ['--no-interaction' => true]);
        self::assertSame(1, DB::table('audit_logs_archive')->count());

        // The integrity decision: erasure that missed archived copies would be
        // a compliance trap — deleteByUser covers both tables.
        $deleted = (new DatabaseStorage())->deleteByUser(7, 'Hashox\\AuditTrail\\Tests\\Fixtures\\Models\\User');

        self::assertSame(2, $deleted, 'The count is the sum over both tables.');
        self::assertSame(0, Audit::query()->whereKey($aged->id)->count());
        self::assertSame(0, DB::table('audit_logs_archive')->count(), 'The archived copy is erased with the source.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function packageConfig(array $overrides): void
    {
        $config = [];

        foreach ($overrides as $key => $value) {
            data_set($config, $key, $value);
        }

        $this->app['config']->set('audit-trail', array_replace_recursive((array) config('audit-trail'), $config));
    }

    /**
     * Write one audit row through the REAL storage seam so
     * integrity hook (DatabaseStorage::writeMany) is the code under test.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function writeAuditRow(array $attributes = []): Audit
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

        (new DatabaseStorage())->write($audit);

        return $audit;
    }

    /**
     * One retention-eligible (aged past the default 90-day window) row.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedAgedRow(array $attributes = []): Audit
    {
        return $this->writeAuditRow(array_merge([
            'created_at' => Carbon::now()->subDays(120)->format('Y-m-d H:i:s'),
        ], $attributes));
    }

    /**
     * Full ordered table snapshot for the "nothing changed" comparisons the
     * QA scenarios demand (source kept, archive not duplicated).
     *
     * @return array<int, array<string, mixed>>
     */
    private function tableSnapshot(string $table): array
    {
        return array_map(
            static fn (object $row): array => (array) $row,
            DB::table($table)->orderBy('id')->get()->all(),
        );
    }
}
