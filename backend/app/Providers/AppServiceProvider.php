<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Configure trusted proxies after Laravel has loaded its configuration.
        // The loopback-only fallback prevents framework auto-trust behavior on
        // managed platforms while keeping direct-origin forwarded headers untrusted.
        $trustedProxies = config('trustedproxy.proxies', []);

        if ($trustedProxies === []) {
            $trustedProxies = ['127.0.0.1'];
        }

        TrustProxies::at($trustedProxies);
        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );

        RateLimiter::for('login', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email', '')));
            $emailKey = hash_hmac(
                'sha256',
                $email,
                (string) config('app.key')
            );

            return [
                // Limit each normalized account independently so shared office
                // or cafe NAT addresses do not lock out every cashier.
                Limit::perMinute(5)->by('login-email:'.$emailKey),
                // Keep a broader IP ceiling to slow distributed account-name
                // spraying without imposing an unnecessarily low shared-IP cap.
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            ];
        });
    }
}
