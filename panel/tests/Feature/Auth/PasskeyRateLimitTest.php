<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasskeyRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_credential_id_on_every_attempt_does_not_escape_the_limit(): void
    {
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $status = $this->postJson('/passkeys/login', ['credential' => ['id' => Str::random(32)]])->status();
            $this->assertNotSame(429, $status, "Attempt {$attempt} was throttled too early.");
        }

        $this->postJson('/passkeys/login', ['credential' => ['id' => Str::random(32)]])
            ->assertStatus(429);
    }

    public function test_a_credential_id_that_is_not_a_string_is_not_a_server_error(): void
    {
        $this->postJson('/passkeys/login', ['credential' => ['id' => ['a', 'b']]])
            ->assertStatus(422);
    }

    public function test_a_login_name_that_is_not_a_string_is_not_a_server_error(): void
    {
        $this->post('/login', ['email' => ['a@example.com'], 'password' => 'secret'])
            ->assertSessionHasErrors('email');
    }
}
