<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
