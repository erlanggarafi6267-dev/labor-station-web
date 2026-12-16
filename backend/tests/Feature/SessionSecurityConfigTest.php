<?php

namespace Tests\Feature;

use Tests\TestCase;

class SessionSecurityConfigTest extends TestCase
{
    public function test_sanctum_personal_access_tokens_have_a_bounded_default_lifetime(): void
    {
        $this->assertSame(480, config('sanctum.expiration'));
    }

    public function test_session_security_defaults_enable_encryption_http_only_and_lax_same_site(): void
    {
        $this->assertTrue(config('session.encrypt'));
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
    }

    public function test_sanctum_has_a_non_empty_stateful_domain_configuration(): void
    {
        $this->assertNotEmpty(config('sanctum.stateful'));
        $this->assertContains('localhost:3000', config('sanctum.stateful'));
    }


}
