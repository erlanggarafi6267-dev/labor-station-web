<?php

namespace Tests\\Feature;

use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\RateLimiter;
use Tests\\TestCase;

class LoginRateLimitTest extends TestCase
{
    public function test_login_limiter_applies_ip_and_normalized_email_buckets(): void
    {
        $limiter = RateLimiter::limiter('login');

        $firstRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => '  Cashier@Example.com  '],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.10']
        );

        $sameAccountRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => 'cashier@example.com'],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.10']
        );

        $otherIpRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => 'cashier@example.com'],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.11']
        );

        $firstLimits = $limiter($firstRequest);
        $sameAccountLimits = $limiter($sameAccountRequest);
        $otherIpLimits = $limiter($otherIpRequest);

        $this->assertCount(2, $firstLimits);
        $this->assertSame(5, $firstLimits[0]->maxAttempts);
        $this->assertSame(10, $firstLimits[1]->maxAttempts);

        // Same source IP and normalized account share both buckets.
        $this->assertSame($firstLimits[0]->key, $sameAccountLimits[0]->key);
        $this->assertSame($firstLimits[1]->key, $sameAccountLimits[1]->key);

        // Changing IP does not bypass the per-account bucket.
        $this->assertNotSame($firstLimits[0]->key, $otherIpLimits[0]->key);
        $this->assertSame($firstLimits[1]->key, $otherIpLimits[1]->key);

        // Email is never embedded in the cache key.
        $this->assertStringNotContainsString(
            'cashier@example.com',
            $firstLimits[1]->key
        );
    }

    public function test_login_route_uses_named_login_limiter(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/login'
                && in_array('POST', $route->methods(), true));

        $this->assertNotNull($route);
        $this->assertContains('throttle:login', $route->gatherMiddleware());
    }
}
