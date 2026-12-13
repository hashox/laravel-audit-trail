<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package-owned runtime migration (the public-API decision): adds the
 * `entry_uuid` idempotency column + unique index that the queued write path
 * needs (the queue decision). Loaded by the provider at runtime when
 * `audit-trail.migrations.load` is true — deliberately NOT part of the
 * publishable `database/migrations` group, because consumers own that copy
 * and this file must keep working for installs that published the stub
 * before `entry_uuid` existed.
 *
 * Additive-only per the public-API decision: every step is guarded (`hasTable` /
 * `hasColumn` / `hasIndex`), the table name is resolved from config at run
 * time, and `down()` reverses exactly this addition — never the base table.
 * Sync-mode rows keep `entry_uuid = NULL`, which every supported engine
 * (the support decision) tolerates inside a unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');

        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'entry_uuid')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->uuid('entry_uuid')->nullable();
        });

        $index = $this->indexName($table);

        if (! Schema::hasIndex($table, $index)) {
            Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                $blueprint->unique('entry_uuid', $index);
            });
        }
    }

    public function down(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'entry_uuid')) {
            return;
        }

        $index = $this->indexName($table);

        if (Schema::hasIndex($table, $index)) {
            Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                $blueprint->dropUnique($index);
            });
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn('entry_uuid');
        });
    }

    /**
     * Deterministic index name, mirroring the base stub so a table built by
     * either path ends up with the same constraint (and both remain guarded
     * against the other's work).
     */
    private function indexName(string $table): string
    {
        return 'audit_entry_uuid_index';
    }
};
