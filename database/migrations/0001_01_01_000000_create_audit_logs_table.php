<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Base audit-log table — publishable, consumer-owned stub, as the public-API
 * decision settles. After `audit-trail:publish --tag=migrations` this file
 * belongs to the consumer; the package never re-publishes over a modified copy.
 *
 * The column set is the documented contract (frozen names and nullability),
 * plus the additive `entry_uuid` idempotency column the queue decision asks for
 * (shipped here so fresh installs get queued-mode dedupe immediately; installs
 * from an older copy of this stub receive it via the package-owned runtime
 * migration, never a rewrite of a published file). Indexes are the four
 * required pairs/columns — the optional ip_address/tenant_id indexes are
 * deliberately not shipped (bounded decision: consumers add them via their
 * own published copy).
 *
 * The table name is resolved from config at every run so renaming via
 * `audit-trail.table_name` never breaks upgrades (the public-API decision). Drivers:
 * MySQL 8+/MariaDB 10.3+/PostgreSQL 13+/SQLite 3.26+ (the support decision); all
 * constructs below are portable — plain JSON columns and B-tree indexes
 * within utf8mb4 composite-key limits (auditable_type+auditable_id and
 * user_id+user_type stay under 3072 bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('audit-trail.table_name', 'audit_logs');

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            // identity
            $blueprint->id();
            $blueprint->unsignedBigInteger('user_id')->nullable();
            $blueprint->string('user_type')->nullable();
            $blueprint->string('user_name')->nullable();
            $blueprint->string('user_email')->nullable();

            // subject (auditable_id is a string column: UUID-safe)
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

            // metadata / integrity + the queue decision idempotency key
            // (NULL for sync writes; every supported engine allows unlimited
            // NULLs in a unique index, so sync rows never collide).
            $blueprint->string('tenant_id')->nullable();
            $blueprint->json('metadata')->nullable();
            $blueprint->uuid('entry_uuid')->nullable();
            $blueprint->string('checksum')->nullable();

            // timing — no updated_at: rows are write-once
            $blueprint->timestamp('created_at')->nullable();

            // required indexes
            $blueprint->index(['auditable_type', 'auditable_id'], 'audit_auditable_index');
            $blueprint->index(['user_id', 'user_type'], 'audit_user_index');
            $blueprint->index('event', 'audit_event_index');
            $blueprint->index('created_at', 'audit_created_at_index');
            // The queue decision: unique arbiter for queued-mode insert-or-ignore.
            $blueprint->unique('entry_uuid', 'audit_entry_uuid_index');
        });
    }

    public function down(): void
    {
        // The public-API decision: published stub down drops exactly the configured table.
        Schema::dropIfExists(config('audit-trail.table_name', 'audit_logs'));
    }
};
