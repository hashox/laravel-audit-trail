<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harness fixture migration (owner decision 2026-12-12, deletion rollback) —
 * creates the `soft_notes` table backing tests/Fixtures/Models/SoftNote.php.
 * Loaded by tests/TestCase.php via loadMigrationsFrom() alongside `articles`;
 * test scaffolding only, never a package publishable.
 *
 * A separate table rather than a `deleted_at` column on `articles`: Article
 * must stay hard-deleting so the frozen refusal guard keeps proving
 * that a non-soft-deleting subject cannot be rolled back.
 *
 * Portable across all four supported drivers: no driver-specific types, no
 * engine/charset clauses; softDeletes() maps correctly everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soft_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soft_notes');
    }
};
