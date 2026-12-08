<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProductionOriginTrustConfigTest extends TestCase
{
    private function loadProductionTrustConfig(
        string $configFile,
        string $environmentVariable,
        string $value
    ): Process {
        $script = <<<'PHP'
require 'vendor/autoload.php';

$container = new Illuminate\Container\Container();
Illuminate\Container\Container::setInstance($container);
$container->instance('config', new Illuminate\Config\Repository([
    'app' => ['env' => 'production', 'url' => 'https://api.example.com'],
]));
$container->instance('request', Illuminate\Http\Request::create('https://api.example.com'));

$config = require $argv[1];
echo json_encode($config, JSON_THROW_ON_ERROR);
PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $script, $configFile],
            base_path(),
            [
                'APP_ENV' => 'production',
                'APP_URL' => 'https://api.example.com',
                $environmentVariable => $value,
            ]
        );

        $process->run();

        return $process;
    }

    public function test_production_cors_rejects_ip_literals_and_local_domains(): void
    {
        foreach ([
            'https://10.10.20.30',
            'https://192.168.1.10',
            'https://127.0.0.1',
            'https://localhost',
            'https://internal.example.test',
            'https://service.local',
            'https://frontend.example.com.',
            'https://.frontend.example.com',
        ] as $origin) {
            $process = $this->loadProductionTrustConfig(
                'config/cors.php',
                'CORS_ALLOWED_ORIGINS',
                $origin
            );

            $this->assertFalse(
                $process->isSuccessful(),
                'Expected production CORS origin to be rejected: ' . $origin
            );
            $this->assertStringContainsString(
                'Production CORS origins must be exact public HTTPS origins',
                $process->getErrorOutput()
            );
        }
    }

    public function test_production_cors_accepts_an_exact_public_https_origin(): void
    {
        $process = $this->loadProductionTrustConfig(
            'config/cors.php',
            'CORS_ALLOWED_ORIGINS',
            'https://frontend.example.com:8443'
        );

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertStringContainsString(
            '"https:\/\/frontend.example.com:8443"',
            $process->getOutput()
        );
    }

    public function test_production_sanctum_rejects_ip_literals_and_local_domains(): void
    {
        foreach ([
            '10.10.20.30',
            '192.168.1.10',
            '127.0.0.1',
            'localhost',
            'internal.example.test',
            'service.local',
            'frontend.example.com.',
        ] as $domain) {
            $process = $this->loadProductionTrustConfig(
                'config/sanctum.php',
                'SANCTUM_STATEFUL_DOMAINS',
                $domain
            );

            $this->assertFalse(
                $process->isSuccessful(),
                'Expected production Sanctum stateful domain to be rejected: ' . $domain
            );
            $this->assertStringContainsString(
                'Production SANCTUM_STATEFUL_DOMAINS must contain exact host[:port] entries',
                $process->getErrorOutput()
            );
        }
    }

    public function test_production_sanctum_accepts_exact_public_stateful_hosts_with_ports(): void
    {
        $process = $this->loadProductionTrustConfig(
            'config/sanctum.php',
            'SANCTUM_STATEFUL_DOMAINS',
            'frontend.example.com:3001'
        );

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertStringContainsString(
            '"frontend.example.com:3001"',
            $process->getOutput()
        );
    }
}
