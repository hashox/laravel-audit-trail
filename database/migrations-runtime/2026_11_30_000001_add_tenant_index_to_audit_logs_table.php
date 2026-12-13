<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package-owned runtime migration (the public-API decision, the API-and-tenant decision):
 * adds the OPTIONAL `tenant_id` index that multi-tenant reads benefit
 * from. Loaded by the provider at runtime when
 * `audit-trail.migrations.load` is true — deliberately NOT part of the
 * publishable `database/migrations` group, because consumers own that copy and
 * this file must keep working for installs that published the stub before the
 * index existed. The `tenant_id` COLUMN itself is already in the frozen
 * base stub, so this migration adds behavior-supporting schema only, never a
 * column (the API-and-tenant decision "no column migration is needed").
 *
 * Additive-only per the public-API decision: every step is guarded (`hasTable` /
 * `hasColumn` / `hasIndex`), the table name is resolved from config at run time
 * and the indexed column follows `audit-trail.tenant.column` (default
 * `tenant_id`), so a host that renamed the column's semantics in their own
 * published stub still gets the right index. It is a guarded no-op when the
 * index already exists — hosts that added their own per docs/installation.md
 * are never double-indexed. `down` reverses exactly this addition, never
 * the base table. The index is non-unique (many rows share a tenant) and
 * driver-safe per the support decision. The `entry_uuid` runtime migration is the
 * shipped precedent.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');
        $column = $this->columnName();

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $index = $this->indexName();

        if (Schema::hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $index): void {
            $blueprint->index($column, $index);
        });
    }

    public function down(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $this->columnName())) {
            return;
        }

        $index = $this->indexName();

        if (! Schema::hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->dropIndex($index);
        });
    }

    /**
     * The tenant column to index — `audit-trail.tenant.column`, falling back to
     * the name. Kept conservative (bare identifier) so a malformed config
     * value can never reach the schema builder; TenantContext applies the same
     * identifier guard at query time.
     */
    private function columnName(): string
    {
        $column = config('audit-trail.tenant.column', 'tenant_id');

        return is_string($column) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $column) === 1
            ? $column
            : 'tenant_id';
    }

    /**
     * Deterministic index name, mirroring the base stub's `audit_*_index`
     * convention so a table built by either path ends up with the same
     * constraint (and both remain guarded against the other's work).
     */
    private function indexName(): string
    {
        return 'audit_tenant_index';
    }
};
