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
        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email', '')));
            $emailKey = hash('sha256', $email);
            $ipKey = hash('sha256', (string) ($request->ip() ?? 'unknown'));

            // Keep the previous per-IP protection and add a separate
            // account bucket so rotating source IPs cannot bypass login limits.
            // Hash identifiers to avoid storing raw emails or IPs in cache keys.
            return [
                Limit::perMinute(5)->by('login:email:' . $emailKey),
                Limit::perMinute(5)->by('login:ip:' . $ipKey),
            ];
        });
    }
}
