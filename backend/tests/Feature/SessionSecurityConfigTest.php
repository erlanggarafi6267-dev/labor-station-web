<?php

namespace Tests\Feature;

use Tests\TestCase;

class SessionSecurityConfigTest extends TestCase
{
    public function test_sanctum_personal_access_tokens_have_a_bounded_default_lifetime(): void
    {
        $this->assertSame(480, config('sanctum.expiration'));
    }

    public function test_session_payload_encryption_is_enabled_by_default(): void
    {
        $this->assertTrue(config('session.encrypt'));
    }

    public function test_sanctum_has_a_non_empty_stateful_domain_configuration(): void
    {
        $this->assertNotEmpty(config('sanctum.stateful'));
        $this->assertContains('localhost:3000', config('sanctum.stateful'));
    }


}
