<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use RuntimeException;
use Tests\TestCase;

class ProductionConfigurationSecurityTest extends TestCase
{
    public function test_production_boot_rejects_debug_mode(): void
    {
        $application = app();
        $previousEnvironment = $application->environment();

        $application->detectEnvironment(fn () => 'production');
        config(['app.debug' => true]);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'APP_DEBUG must be false when APP_ENV=production.'
            );

            (new AppServiceProvider($application))->boot();
        } finally {
            $application->detectEnvironment(fn () => $previousEnvironment);
        }
    }

    public function test_production_boot_allows_debug_mode_to_remain_disabled(): void
    {
        $application = app();
        $previousEnvironment = $application->environment();
        $previousDebug = config('app.debug');

        $application->detectEnvironment(fn () => 'production');
        config(['app.debug' => false]);

        try {
            (new AppServiceProvider($application))->boot();
            $this->assertTrue(true);
        } finally {
            $application->detectEnvironment(fn () => $previousEnvironment);
            config(['app.debug' => $previousDebug]);
        }
    }
}
