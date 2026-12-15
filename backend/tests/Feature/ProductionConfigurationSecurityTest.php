<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Application;
use RuntimeException;
use Tests\TestCase;

class ProductionConfigurationSecurityTest extends TestCase
{
    private function withSecureProductionConfiguration(callable $callback): void
    {
        $application = app();
        $previousEnvironment = $application->environment();

        $keys = [
            'app.debug',
            'app.key',
            'app.url',
            'session.secure',
            'session.domain',
            'session.http_only',
            'session.encrypt',
            'session.same_site',
            'cors.allowed_origins',
            'cors.allowed_origins_patterns',
            'sanctum.stateful',
        ];

        $previousConfig = [];
        foreach ($keys as $key) {
            $previousConfig[$key] = config($key);
        }

        $application->detectEnvironment(fn () => 'production');
        config([
            'app.debug' => false,
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://api.example.test',
            'session.secure' => true,
            'session.domain' => '.example.test',
            'session.http_only' => true,
            'session.encrypt' => true,
            'session.same_site' => 'lax',
            'cors.allowed_origins' => ['https://app.example.test'],
            'cors.allowed_origins_patterns' => [],
            'sanctum.stateful' => ['app.example.test'],
        ]);

        try {
            $callback($application);
        } finally {
            $application->detectEnvironment(fn () => $previousEnvironment);
            config($previousConfig);
        }
    }

    public function test_production_boot_rejects_debug_mode(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['app.debug' => true]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'APP_DEBUG must be false when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_requires_secure_encrypted_http_only_cookies(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['session.secure' => false]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_SECURE_COOKIE must be true when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_http_cors_origins(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['cors.allowed_origins' => ['http://app.example.test']]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Every CORS_ALLOWED_ORIGINS entry must be an exact HTTPS origin without credentials, paths, or query strings.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_local_sanctum_stateful_hosts(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['sanctum.stateful' => ['localhost:3000']]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SANCTUM_STATEFUL_DOMAINS must not contain empty or local development hosts in production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_accepts_valid_secure_configuration(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            (new AppServiceProvider($application))->boot();
            $this->assertTrue(true);
        });
    }

    public function test_production_boot_rejects_non_http_only_session_cookies(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['session.http_only' => false]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_HTTP_ONLY must be true when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_unencrypted_session_storage(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['session.encrypt' => false]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_ENCRYPT must be true when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_same_site_none_without_a_cross_site_design(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['session.same_site' => 'none']);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_SAME_SITE must be lax or strict for the supported same-site SPA deployment.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_non_https_application_urls(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['app.url' => 'http://api.example.test']);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'APP_URL must be an HTTPS URL when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_wildcard_cors_patterns(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['cors.allowed_origins_patterns' => ['https://*.example.test']]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'CORS_ALLOWED_ORIGINS_PATTERNS must be empty in production; use exact origins.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_wildcard_cors_origins_and_origin_paths(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['cors.allowed_origins' => ['https://*.example.test']]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Every CORS_ALLOWED_ORIGINS entry must be an exact HTTPS origin without credentials, paths, or query strings.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_rejects_paths_in_sanctum_stateful_hosts(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['sanctum.stateful' => ['app.example.test/path']]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SANCTUM_STATEFUL_DOMAINS must not contain empty or local development hosts in production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }



    public function test_production_boot_rejects_missing_application_encryption_key(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['app.key' => '']);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'APP_KEY must be configured when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }


    public function test_production_boot_rejects_application_key_with_invalid_length(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 16))]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'APP_KEY must be a valid key for APP_CIPHER when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }


    public function test_production_boot_rejects_stateful_spa_origin_missing_from_cors_allowlist(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['cors.allowed_origins' => []]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Every cross-origin SANCTUM_STATEFUL_DOMAINS host must have a matching exact CORS_ALLOWED_ORIGINS entry.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_requires_shared_cookie_domain_for_cross_subdomain_spa(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config(['session.domain' => null]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_DOMAIN must be the shared parent domain for cross-subdomain SPA authentication.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

    public function test_production_boot_allows_same_origin_spa_without_cors_or_cookie_domain(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config([
                'app.url' => 'https://app.example.test',
                'cors.allowed_origins' => [],
                'session.domain' => null,
                'sanctum.stateful' => ['app.example.test'],
            ]);

            (new AppServiceProvider($application))->boot();
            $this->assertTrue(true);
        });
    }


    public function test_production_boot_rejects_unnecessarily_broad_cookie_domain_on_same_host(): void
    {
        $this->withSecureProductionConfiguration(function (Application $application): void {
            config([
                'app.url' => 'https://app.example.test',
                'cors.allowed_origins' => [],
                'session.domain' => '.example.test',
                'sanctum.stateful' => ['app.example.test'],
            ]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'SESSION_DOMAIN must be empty for same-host SPA deployments; use a host-only cookie.'
            );

            (new AppServiceProvider($application))->boot();
        });
    }

}
