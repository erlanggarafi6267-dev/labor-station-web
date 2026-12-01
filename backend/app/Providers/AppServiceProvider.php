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
        RateLimiter::for('api', function (Request $request) {
            $userId = $request->user()?->getAuthIdentifier();
            $ipAddress = (string) ($request->ip() ?? 'unknown');

            return [
                Limit::perMinute(120)->by(
                    'api-user:' . ($userId !== null ? (string) $userId : 'guest:' . $ipAddress)
                ),
                Limit::perMinute(600)->by('api-ip:' . $ipAddress),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by(
                    'login-email:' . hash('sha256', $email)
                ),
                Limit::perMinute(30)->by(
                    'login-ip:' . (string) $request->ip()
                ),
            ];
        });
    }
}
