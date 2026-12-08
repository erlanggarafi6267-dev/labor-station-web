<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class TrustedProxyConfigTest extends TestCase
{
    private function loadTrustedProxyConfig(string $trustedProxies): Process
    {
        $script = <<<'PHP'
require 'vendor/autoload.php';
$config = require 'config/trustedproxy.php';
echo json_encode($config['proxies'], JSON_THROW_ON_ERROR);
PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $script],
            base_path(),
            [
                'APP_ENV' => 'production',
                'TRUSTED_PROXIES' => $trustedProxies,
            ]
        );

        $process->run();

        return $process;
    }

    public function test_empty_proxy_allowlist_trusts_no_forwarded_headers(): void
    {
        $process = $this->loadTrustedProxyConfig('');

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame('[]', $process->getOutput());
    }

    public function test_proxy_allowlist_accepts_explicit_ipv4_ipv6_and_cidr_entries(): void
    {
        $allowlist = '10.20.30.40,192.168.10.0/24,2001:db8::10,fd00::/64';
        $process = $this->loadTrustedProxyConfig($allowlist);

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame(
            json_encode(
                ['10.20.30.40', '192.168.10.0/24', '2001:db8::10', 'fd00::/64'],
                JSON_THROW_ON_ERROR
            ),
            $process->getOutput()
        );
    }

    public function test_proxy_allowlist_rejects_wildcards_hosts_and_unbounded_ranges(): void
    {
        foreach ([
            '*',
            '**',
            'proxy.internal.example.com',
            '10.0.0.1/0',
            '10.0.0.1/33',
            'fd00::1/129',
            '999.1.1.1',
            '10.0.0.1/24/extra',
        ] as $invalidEntry) {
            $process = $this->loadTrustedProxyConfig($invalidEntry);

            $this->assertFalse(
                $process->isSuccessful(),
                'Expected trusted proxy entry to be rejected: ' . $invalidEntry
            );
            $this->assertStringContainsString(
                'TRUSTED_PROXIES',
                $process->getErrorOutput()
            );
        }
    }
}
