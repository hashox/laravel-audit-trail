<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package-owned runtime migration (the public-API decision, the integrity decision):
 * the two additive schema pieces needs — the `prev_hash` chain-link
 * column on the audit table and the separate archive table
 * `{audit-trail.table_name}_archive`. Loaded by the
 * provider at runtime when `audit-trail.migrations.load` is true —
 * deliberately NOT part of the publishable `database/migrations` group
 * (frozen to the base stub only, ServiceProviderTest asserts the exact file
 * list), so installs that published the stub before v2.0 still receive both
 * additions without touching their owned copy.
 *
 * Additive-only per the public-API decision: every step is guarded (`hasTable` /
 * `hasColumn`), names are DERIVED from `audit-trail.table_name` at every run
 * (the integrity decision — a renamed audit table renames its archive with it; never
 * hardcoded), and `down()` reverses exactly these additions — never the
 * source table. Both pieces are inert schema while `integrity.enabled` /
 * `archive.enabled` are false, mirroring how `entry_uuid` shipped
 * before the queued path consumed it. The base stub keeps its frozen shape
 * (a bounded decision under the integrity work): `prev_hash` travels exclusively through
 * this runtime migration.
 *
 * `prev_hash` (the integrity decision): nullable `string(64)` — one HMAC-SHA256 hex
 * digest, the prev token the row's `checksum` was computed with (the
 * recorded chain link, "each log can include the hash of the previous
 * log"). NULL on legacy rows, unchained-mode writes and genesis heads; the
 * link check treats NULL as "skip" so it can never cause a false failure.
 *
 * Archive table shape (the integrity decision, frozen): the source row's `id` is the
 * archive PRIMARY KEY without auto-increment (an archive row IS the source
 * row under its original identity — the PK is the insertOrIgnore dedupe
 * arbiter that makes archiving idempotent under retry), every column
 * plus `entry_uuid`, `checksum` and `prev_hash` mirrors the base stub types
 * exactly (hashes are RETAINED, so `audit-trail:verify --archive` proves the
 * copies were not altered either), and the one additive column `archived_at`
 * records when the copy was made. Indexes mirror the pairs the
 * archive-side privacy (via DatabaseStorage) and query paths use; no
 * unique index on `entry_uuid` (the PK already dedupes and a re-archive must
 * never collide on it). All constructs are portable across the supported
 * drivers.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addPrevHashColumn();
        $this->createArchiveTable();
    }

    public function down(): void
    {
        // Reverses exactly these additions: the archive table is dropped and
        // the chain-link column removed — the source audit table itself
        // (base stub / consumer-owned) is never touched beyond that.
        Schema::dropIfExists($this->archiveTable());

        $table = config('audit-trail.table_name', 'audit_logs');

        if (Schema::hasTable($table) && Schema::hasColumn($table, 'prev_hash')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('prev_hash');
            });
        }
    }

    /**
     * Additive `prev_hash` chain-link column on the audit table, per the integrity
     * decision, `hasColumn`-guarded so a consumer that created it manually is
     * never double-added.
     */
    private function addPrevHashColumn(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');

        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'prev_hash')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('prev_hash', 64)->nullable();
        });
    }

    /**
     * The separate archive table (the integrity decision), `hasTable`-guarded and
     * derived from config.
     */
    private function createArchiveTable(): void
    {
        $archive = $this->archiveTable();

        if (Schema::hasTable($archive)) {
            return;
        }

        Schema::create($archive, function (Blueprint $blueprint): void {
            // The integrity decision: source id as PK, no auto-increment — identity and
            // idempotency come from the source row itself.
            $blueprint->unsignedBigInteger('id')->primary();

            // identity (mirrors the base stub types exactly)
            $blueprint->unsignedBigInteger('user_id')->nullable();
            $blueprint->string('user_type')->nullable();
            $blueprint->string('user_name')->nullable();
            $blueprint->string('user_email')->nullable();

            // subject
            $blueprint->string('auditable_type');
            $blueprint->string('auditable_id');

            // event + values
            $blueprint->string('event');
            $blueprint->json('old_values')->nullable();
            $blueprint->json('new_values')->nullable();
            $blueprint->json('changed_fields')->nullable();

            // request context
            $blueprint->string('ip_address', 45)->nullable();
            $blueprint->text('user_agent')->nullable();
            $blueprint->string('url')->nullable();
            $blueprint->string('method', 10)->nullable();
            $blueprint->string('source')->nullable();
            $blueprint->string('request_id')->nullable();
            $blueprint->string('guard')->nullable();

            // metadata / integrity — `checksum` and the `prev_hash`
            // chain link are retained verbatim (archiving preserves
            // verification metadata, the integrity decision).
            $blueprint->string('tenant_id')->nullable();
            $blueprint->json('metadata')->nullable();
            $blueprint->uuid('entry_uuid')->nullable();
            $blueprint->string('checksum')->nullable();
            $blueprint->string('prev_hash', 64)->nullable();

            // timing (write-once rows: no updated_at) + the one
            // additive archive column (the integrity decision).
            $blueprint->timestamp('created_at')->nullable();
            $blueprint->timestamp('archived_at')->nullable();

            // pairs the archive-side privacy/query paths use, under the
            // archive table's own deterministic names.
            $blueprint->index(['auditable_type', 'auditable_id'], 'audit_archive_auditable_index');
            $blueprint->index(['user_id', 'user_type'], 'audit_archive_user_index');
            $blueprint->index('created_at', 'audit_archive_created_at_index');
        });
    }

    /**
     * Derived archive-table name (the integrity decision): `{table_name}_archive`,
     * resolved from config at run time so a renamed audit table renames its
     * archive with it.
     */
    private function archiveTable(): string
    {
        return config('audit-trail.table_name', 'audit_logs') . '_archive';
    }
};
