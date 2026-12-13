<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tests the harness itself boots, migrates, and its
 * fixture models behave for authenticated and unauthenticated scenarios.
 * → test_testbench_framework_migrations_ran; → fixture tests;
 * → every assertion here runs on in-memory SQLite with no network.
 */
final class HarnessTest extends TestCase
{
    public function test_testbench_framework_migrations_ran(): void
    {
        // Users (Testbench framework migrations) + articles (fixture
        // migrations) both exist on the default connection.
        self::assertTrue(Schema::hasTable('users'));
        self::assertTrue(Schema::hasTable('articles'));
        self::assertTrue(Schema::hasTable('migrations'));
    }

    public function test_harness_defaults_to_driver_with_json_support(): void
    {
        // The support decision: the default (sqlite) run must prove JSON1 is
        // available so later filtering tests are meaningful here.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('JSON1 assertion is SQLite-specific; other drivers assert native JSON types in their matrix jobs.');
        }

        $result = DB::selectOne("SELECT json_extract('{\"a\": 7}', '$.a') AS value");

        self::assertSame(7, (int) $result->value);
    }

    public function test_article_fixture_persists_relates_and_updates(): void
    {
        $user = $this->makeUser();
        $article = $this->makeArticle(['user_id' => $user->getKey()]);

        self::assertTrue($article->exists);
        self::assertSame($user->getKey(), $article->user->getKey());
        self::assertSame($article->getKey(), $user->articles->first()->getKey());

        $article->update(['title' => 'Changed title', 'status' => 'published']);

        self::assertSame('Changed title', $article->fresh()->title);
        self::assertNotNull($article->fresh()->updated_at);
    }

    public function test_status_default_applies_without_driver_specific_sql(): void
    {
        self::assertSame('draft', $this->makeArticle()->fresh()->status);
    }

    public function test_user_fixture_authenticates_for_authenticated_scenarios(): void
    {
        // (authenticated): guard-backed user with hashed password.
        $user = $this->actingAsUser(['email' => 'editor@example.test']);

        self::assertTrue(auth()->check());
        self::assertSame($user->getKey(), auth()->id());
        self::assertInstanceOf(User::class, auth()->user());
        self::assertNotSame('secret-placeholder', $user->getAuthPassword(), 'Passwords must be hashed, never stored raw.');
        self::assertArrayNotHasKey('password', $user->toArray(), 'Password hidden from serialization.');
    }

    public function test_guest_scenario_leaves_guard_unauthenticated(): void
    {
        // (unauthenticated): user exists but no login — guest capture,
        // login-required and tests build on this state.
        $user = $this->makeUser();
        $this->asGuest();

        self::assertFalse(auth()->check());
        self::assertNull(auth()->id());
        self::assertNotSame($user->getKey(), auth()->id());
    }
}
