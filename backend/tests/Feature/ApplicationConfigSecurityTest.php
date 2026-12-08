<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ApplicationConfigSecurityTest extends TestCase
{
    private function loadProductionAppConfig(string $appUrl): Process
    {
        $script = <<<'PHP'
require 'vendor/autoload.php';
$config = require 'config/app.php';
echo $config['url'];
PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $script],
            base_path(),
            [
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => $appUrl,
            ]
        );

        $process->run();

        return $process;
    }

    public function test_production_rejects_http_application_url(): void
    {
        $process = $this->loadProductionAppConfig('http://app.example.com');

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString(
            'APP_URL must be a canonical public HTTPS application URL in production.',
            $process->getErrorOutput()
        );
    }

    public function test_production_rejects_local_hosts_and_non_root_urls(): void
    {
        foreach ([
            'https://localhost',
            'https://internal.example.test',
            'https://app.example.com/admin',
            'https://user:password@app.example.com',
            'https://app.example.com?debug=1',
            'https://app.example.com#fragment',
        ] as $invalidUrl) {
            $process = $this->loadProductionAppConfig($invalidUrl);

            $this->assertFalse(
                $process->isSuccessful(),
                'Expected APP_URL to be rejected: ' . $invalidUrl
            );
            $this->assertStringContainsString(
                'APP_URL must be a canonical public HTTPS application URL in production.',
                $process->getErrorOutput()
            );
        }
    }

    public function test_production_accepts_public_https_root_url_with_explicit_port(): void
    {
        $expectedUrl = 'https://api.example.com:8443';
        $process = $this->loadProductionAppConfig($expectedUrl);

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame($expectedUrl, $process->getOutput());
    }
}
