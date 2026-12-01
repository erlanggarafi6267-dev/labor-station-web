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
}
