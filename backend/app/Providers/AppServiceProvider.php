<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use RuntimeException;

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
        // Fail closed: production must never expose detailed debug responses.
            throw new RuntimeException(
            throw new \\RuntimeException(
                'APP_DEBUG must be false when APP_ENV=production.'
            );
        }
    }
}
