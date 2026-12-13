<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harness fixture migration — creates the `articles` table backing
 * tests/Fixtures/Models/Article.php. Loaded by tests/TestCase.php via
 * loadMigrationsFrom(); it is test scaffolding, NOT a package publishable
 * feature (the package's own create_audit_logs_table stub lands with the
 * migration set under database/migrations).
 *
 * Portable across all four supported drivers: no driver-specific types,
 * no engine/charset clauses; timestamps() maps correctly everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
};
