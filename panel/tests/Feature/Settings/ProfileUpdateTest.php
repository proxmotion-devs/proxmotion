<?php

namespace Tests\Feature\Settings;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        Notification::fake();

        $user = User::factory()->create();
        $oldEmail = $user->email;

        $response = $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(AuditLog::query()->where('action', 'user.email_changed')->exists());
        Notification::assertSentOnDemand(AdminAlert::class, fn (AdminAlert $n, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === $oldEmail);
    }

    public function test_changing_email_requires_recent_password_confirmation()
    {
        Notification::fake();

        $user = User::factory()->create();
        $oldEmail = $user->email;

        $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'attacker@example.com',
            ])
            ->assertRedirect(route('password.confirm'));

        $this->assertSame($oldEmail, $user->refresh()->email);
        Notification::assertNothingSent();
        $this->assertFalse(AuditLog::query()->where('action', 'user.email_changed')->exists());
    }

    public function test_duplicate_email_in_different_case_is_rejected_by_validation()
    {
        $existing = User::factory()->create(['email' => 'admin@example.com']);
        $user = User::factory()->create();

        $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'email' => strtoupper($existing->email),
            ])
            ->assertSessionHasErrors('email');
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_users_cannot_delete_their_own_account()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete('/settings/profile', ['password' => 'password'])
            ->assertMethodNotAllowed();

        $this->assertNotNull($user->fresh());
    }
}
