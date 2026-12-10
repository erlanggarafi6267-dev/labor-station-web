<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsSecurityTest extends TestCase
{
    public function test_allowed_spa_origin_can_send_only_required_headers(): void
    {
        $response = $this->call('OPTIONS', '/api/transactions', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token,idempotency-key',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $allowedHeaders = strtolower((string) $response->headers->get('Access-Control-Allow-Headers'));

        $this->assertStringContainsString('content-type', $allowedHeaders);
        $this->assertStringContainsString('x-xsrf-token', $allowedHeaders);
        $this->assertStringContainsString('idempotency-key', $allowedHeaders);
        $this->assertStringNotContainsString('authorization', $allowedHeaders);
    }

    public function test_unconfigured_origin_is_not_granted_credentialed_cors_access(): void
    {
        $response = $this->call('OPTIONS', '/api/transactions', [], [], [], [
            'HTTP_ORIGIN' => 'https://attacker.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $this->assertNotSame(
            'https://attacker.example',
            $response->headers->get('Access-Control-Allow-Origin')
        );
        $this->assertNotSame(
            'true',
            strtolower((string) $response->headers->get('Access-Control-Allow-Credentials'))
        );
    }
}
