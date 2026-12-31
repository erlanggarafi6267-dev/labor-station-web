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

            // Hash identifiers so raw emails and IPs are not embedded in cache keys.
            return [
                Limit::perMinute(5)->by('login:email:' . $emailKey),
                Limit::perMinute(5)->by('login:ip:' . $ipKey),
            ];
        });

        RateLimiter::for('authenticated-api', function (Request $request) {
            $userIdentifier = $request->user()
                ? (string) $request->user()->getAuthIdentifier()
                : (string) ($request->ip() ?? 'unknown');
            $userKey = hash('sha256', $userIdentifier);
            $ipKey = hash('sha256', (string) ($request->ip() ?? 'unknown'));

            // A generous account bucket protects authenticated endpoints from
            // one noisy client; a wider IP bucket also limits account rotation
            // behind the same source address.
            return [
                Limit::perMinute(120)->by('api:user:' . $userKey),
                Limit::perMinute(600)->by('api:ip:' . $ipKey),
            ];
        });
    }
}
