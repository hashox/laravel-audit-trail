<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package-owned runtime migration (the public-API decision): the two additive
 * annotation tables needs — `{audit-trail.table_name}_comments`
 * and `{audit-trail.table_name}_tags`. Loaded by the
 * provider at runtime when `audit-trail.migrations.load` is true —
 * deliberately NOT part of the publishable `database/migrations` group (frozen
 * to the base stub only, ServiceProviderTest asserts the exact file list), so
 * installs that published the stub before v2.0 still receive both tables
 * without touching their owned copy (the integrity/archive precedent).
 *
 * Both tables are INERT SCHEMA while `annotations.enabled` is false: the
 * annotation routes never register and the controller refuses to run, so a
 * default install creates the tables but reads/writes nothing — exactly how
 * the archive table shipped before `archive.enabled` was flipped.
 *
 * Additive-only per the public-API decision: every step is `hasTable`-guarded, both names
 * are DERIVED from `audit-trail.table_name` at every run (a renamed audit table
 * renames its annotation tables with it; never hardcoded), and `down()` reverses
 * exactly these additions — never the source audit table.
 *
 * Design (bounded decision, owner-confirmed):
 * - `audit_id` is a plain unsignedBigInteger index, NOT a foreign key: the
 * audit table is consumer-owned and may be renamed or absent on a
 * publish-only install, so a hard FK would break portability across the
 * The supported drivers (the archive table carries no FKs either). The parent
 * record's existence AND tenant visibility are re-checked in the controller
 * on every operation, so referential integrity is enforced at the seam that
 * already owns the tenant verdict.
 * - `tenant_id` mirrors the parent audit row's tenant (the API-and-tenant decision) so
 * annotation reads can compose the same isolation predicate; rows are
 * write-once (created_at only, no updated_at — parity with the audit
 * rows they annotate).
 * - tags carry a UNIQUE (audit_id, tag) arbiter so attach is an idempotent
 * insert-or-ignore (a replayed attach never duplicates), and `tag` is a
 * plain string bounded by the configurable taxonomy, not by the schema.
 *
 * Comment bodies and tag values are stored RAW; escaping is an output concern
 * owned by the JSON encoder and the `{{ }}`-escaped Blade component, so
 * no column here pre-sanitizes content.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createCommentsTable();
        $this->createTagsTable();
    }

    public function down(): void
    {
        // Reverses exactly these additions — the source audit table itself
        // (base stub / consumer-owned) is never touched.
        Schema::dropIfExists($this->tagsTable());
        Schema::dropIfExists($this->commentsTable());
    }

    /**
     * `{table_name}_comments`, `hasTable`-guarded and derived from
     * config. One row per auditor note with its author + timestamp metadata
     *
     */
    private function createCommentsTable(): void
    {
        $table = $this->commentsTable();

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();

            // Parent audit record (id is bigIncrements). Index, not FK —
            // see the class docblock portability note.
            $blueprint->unsignedBigInteger('audit_id');

            // Author metadata — mirrors the identity columns so a
            // comment attributes to the same actor shape the audit row uses.
            $blueprint->unsignedBigInteger('user_id')->nullable();
            $blueprint->string('user_type')->nullable();
            $blueprint->string('user_name')->nullable();

            // The note body. Stored raw, escaped on output;
            // length is bounded by annotations.comments.max_length, not here.
            $blueprint->text('body');

            // Tenant scope (the API-and-tenant decision) inherited from the parent row.
            $blueprint->string('tenant_id')->nullable();

            // Write-once timing (parity — no updated_at).
            $blueprint->timestamp('created_at')->nullable();

            $blueprint->index('audit_id', 'audit_comments_audit_id_index');
            $blueprint->index('tenant_id', 'audit_comments_tenant_id_index');
            $blueprint->index('created_at', 'audit_comments_created_at_index');
        });
    }

    /**
     * `{table_name}_tags`, `hasTable`-guarded and derived from
     * config. One row per (audit record, tag) attachment.
     */
    private function createTagsTable(): void
    {
        $table = $this->tagsTable();

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->unsignedBigInteger('audit_id');

            // A taxonomy value (annotations.tags.allowed). Stored raw and
            // escaped on output; the closed vocabulary is enforced in the
            // controller, so the column is a plain bounded string.
            $blueprint->string('tag');

            $blueprint->string('tenant_id')->nullable();
            $blueprint->timestamp('created_at')->nullable();

            // Idempotent attach arbiter: a replayed attach of the same
            // tag on the same record can never duplicate.
            $blueprint->unique(['audit_id', 'tag'], 'audit_tags_audit_id_tag_unique');
            $blueprint->index('tenant_id', 'audit_tags_tenant_id_index');
        });
    }

    /**
     * Derived comment-table name: `{table_name}_comments`, resolved from config
     * at run time so a renamed audit table renames its annotations with it.
     */
    private function commentsTable(): string
    {
        return config('audit-trail.table_name', 'audit_logs') . '_comments';
    }

    /**
     * Derived tag-table name: `{table_name}_tags`.
     */
    private function tagsTable(): string
    {
        return config('audit-trail.table_name', 'audit_logs') . '_tags';
    }
};
