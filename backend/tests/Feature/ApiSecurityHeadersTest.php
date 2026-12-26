<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ApiSecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_responses_use_security_headers_and_disable_caching(): void
    {
        $this->getJson('/api/me')
            ->assertUnauthorized()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader(
                'Referrer-Policy',
                'strict-origin-when-cross-origin'
            )
            ->assertHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=()'
            )
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0');
    }

    public function test_hsts_header_is_only_added_for_production_environment(): void
    {
        Config::set('app.env', 'production');

        $this->getJson('/api/me')
            ->assertUnauthorized()
            ->assertHeader(
                'Strict-Transport-Security',
                'max-age=31536000'
            );
    }

    public function test_cors_configuration_uses_explicit_origins_with_credentials(): void
    {
        $this->assertTrue(config('cors.supports_credentials'));
        $this->assertNotEmpty(config('cors.allowed_origins'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $this->assertSame([], config('cors.allowed_origins_patterns'));
        $this->assertSame(
            ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
            config('cors.allowed_methods')
        );
        $this->assertSame(
            ['Accept', 'Authorization', 'Content-Type', 'X-XSRF-TOKEN'],
            config('cors.allowed_headers')
        );
    }


}
