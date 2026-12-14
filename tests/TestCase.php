<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as TestbenchTestCase;

/**
 * Base Testbench harness for hashox/laravel-audit-trail.
 *
 * Every test boots the real package via provider discovery + explicit
 * registration and runs Testbench's framework migrations (Schema::create for
 * the fixtures rides on that — see tests/Fixtures/database/migrations).
 * With no environment overrides the suite uses an in-memory SQLite DB,
 * so a clean checkout needs no network services and no ui/ prototype assets.
 *
 * CI matrix (the support decision) retargets the driver purely through the DB_*
 * environment variables declared in phpunit.xml (placeholder credentials —
 * CI injects real ones as job env / secrets).
 */
abstract class TestCase extends TestbenchTestCase
{
    /**
     * Register the package under test exactly as a host app would receive it.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [AuditTrailServiceProvider::class];
    }

    /**
     * Configure the application under test.
     *
     * Uses defineEnvironment() (stable Testbench API in both supported majors;
     * getEnvironmentSetUp() is deprecated since Testbench 10).
     */
    protected function defineEnvironment($app): void
    {
        $this->configureDatabase($app);

        // Non-secret, fixed placeholder key so the `web` group's EncryptCookies
        // works across requests in a test (a constant — never a real credential).
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('A', 32)));

        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('auth.guards.web.provider', 'users');
    }

    /**
     * Default: in-memory SQLite (no external services —). When DB_CONNECTION
     * names another driver (CI matrix), the matching Laravel connection is
     * defined from DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD before
     * parent::setUp() resolves the default connection.
     */
    protected function configureDatabase($app): void
    {
        $connection = (string) (getenv('DB_CONNECTION') ?: 'sqlite');
        $database = (string) (getenv('DB_DATABASE') ?: ':memory:');

        if ($connection === 'sqlite') {
            // Testbench's own "sqlite" connection config is stale on some
            // Laravel versions; register a dedicated one and point at it.
            $app['config']->set('database.connections.audit-trail-sqlite', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
            $app['config']->set('database.default', 'audit-trail-sqlite');

            return;
        }

        $port = getenv('DB_PORT') ?: null;

        // MySQL/MariaDB want utf8mb4; PostgreSQL rejects it as client_encoding (the
        // connector emits ";client_encoding='{charset}'" into the DSN), so only the
        // MySQL family gets charset/collation -- pgsql keeps its UTF-8 default.
        $isMysql = $connection === 'mysql';

        $app['config']->set("database.connections.{$connection}", array_filter([
            'driver' => $connection,
            'url' => null,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => $port !== null && $port !== false ? $port : null,
            'database' => $database,
            'username' => getenv('DB_USERNAME') ?: '',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => $isMysql ? 'utf8mb4' : null,
            'prefix' => '',
            'collation' => $isMysql ? 'utf8mb4_unicode_ci' : null,
        ], static fn ($value): bool => $value !== null));

        $app['config']->set('database.default', $connection);
    }

    /**
     * Testbench hook (HandlesDatabases, @api): run Laravel's framework
     * migrations (users/sessions/cache/jobs —) plus the fixture
     * migrations in tests/Fixtures/database/migrations (creates `articles`).
     * MigrateProcessors registered here are rolled back automatically on
     * teardown (InteractsWithMigrations::tearDownInteractsWithMigrations).
     */
    protected function defineDatabaseMigrations(): void
    {
        // A persistent CI server DB (the `databases` matrix) is shared across every
        // test, unlike the in-memory :memory: SQLite which Testbench recreates per
        // test. Tables built outside the migrator -- audit_logs via ->up() and the
        // raw Schema::create fixtures -- are not rolled back, so on a server they
        // would collide ("already exists") or leak rows into the next test. Drop
        // every table first so each test starts from a clean schema, exactly like
        // the SQLite default. The sqlite branch uses a fresh in-memory DB and is
        // left untouched (this whole block is skipped there).
        $connection = (string) (getenv('DB_CONNECTION') ?: 'sqlite');
        if ($connection !== 'sqlite') {
            Schema::connection($connection)->dropAllTables();
        }

        $this->loadLaravelMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/Fixtures/database/migrations');
    }

    /**
     * Register a minimal `web`-group route for HTTP plumbing checks while the
     * package owns no routes (guard). Later dashboard pages
     * replace its use with the real audit-trail.* routes.
     */
    protected function defineHarnessRoute(string $uri = '/_harness'): void
    {
        $this->app['router']
            ->middleware('web')
            ->get($uri, fn (): string => 'harness');
    }

    /**
     * Persist an authenticated user and log it in on the default guard.
     * Supports "permission allowed / login required" scenarios.
     */
    protected function actingAsUser(array $attributes = []): User
    {
        $user = $this->makeUser($attributes);

        $this->actingAs($user);

        return $user;
    }

    /**
     * Create a persisted user without authenticating; guarantees the app is in
     * a guest state (supports "guest disabled/enabled").
     */
    protected function asGuest(): void
    {
        Auth::guard()->logout();

        $this->assertFalse(Auth::guard()->check(), 'Harness must be in an unauthenticated (guest) state.');
    }

    protected function makeUser(array $attributes = []): User
    {
        static $sequence = 0;

        ++$sequence;

        return User::query()->create(array_merge([
            'name' => "Harness User {$sequence}",
            'email' => "user{$sequence}@example.test",
            'password' => 'secret-placeholder',
        ], $attributes));
    }

    protected function makeArticle(array $attributes = []): Article
    {
        static $sequence = 0;

        ++$sequence;

        return Article::query()->create(array_merge([
            'title' => "Harness Article {$sequence}",
            'body' => "Body of article {$sequence}.",
        ], $attributes));
    }

    /**
     * Assert a decoded JSON object holds exactly these members, ignoring member
     * order. MySQL stores a native JSON object with its keys re-sorted (shortest
     * key first, then by bytes), so a map written into a json column can come
     * back in another order than it went in; SQLite/PostgreSQL (and MariaDB, which
     * keeps JSON as text) preserve insertion order. Key order is not part of the
     * storage contract -- the ordered surfaces are the JSON *arrays*
     * (`changed_fields`), which every driver preserves and which tests must keep
     * comparing with plain assertSame.
     *
     * @param array<array-key, mixed> $expected
     * @param array<array-key, mixed> $actual
     */
    protected static function assertSameJsonMembers(array $expected, array $actual, string $message = ''): void
    {
        self::assertSame(self::sortedJsonMembers($expected), self::sortedJsonMembers($actual), $message);
    }

    /**
     * Recursive ksort for object members; integer-keyed lists keep their order.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function sortedJsonMembers(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortedJsonMembers($item);
            }
        }

        ksort($value);

        return $value;
    }
}
