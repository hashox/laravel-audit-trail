<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Feature;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Boot evidence for the Feature suite (the home of its later smoke checks):
 * a clean checkout boots the full Testbench app with the package provider,
 * the harness migrations are live, and authenticated HTTP requests work —
 * all without network services or ui/ prototype assets.
 *
 * Dashboard routes/controllers deliberately do not exist until their own
 * features are landed, so no package endpoints are hit here.
 */
final class FeatureSuiteSmokeTest extends TestCase
{
    public function test_application_boots_with_package_provider_registered(): void
    {
        self::assertTrue($this->app->runningInConsole());
        self::assertArrayHasKey(AuditTrailServiceProvider::class, $this->app->getLoadedProviders());
    }

    public function test_harness_tables_are_available_to_feature_tests(): void
    {
        self::assertTrue(Schema::hasTable('users'));
        self::assertTrue(Schema::hasTable('articles'));
    }

    public function test_authenticated_http_request_resolves_fixture_user(): void
    {
        $user = $this->actingAsUser();

        // Harness route (web group): proves the HTTP kernel + session/auth
        // middleware stack works end-to-end for an authenticated fixture
        // user. Package endpoints land in later dashboard.
        $this->defineHarnessRoute();

        $this->get('/_harness')->assertSuccessful();

        self::assertTrue(Auth::check());
        self::assertSame($user->getKey(), Auth::id());
    }
}
