<?php

namespace Tests\Feature\Settings;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_page_is_displayed()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        Features::passkeys([
            'confirmPassword' => true,
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Security')
                ->where('canManagePasskeys', true)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', true)
                ->where('twoFactorEnabled', false),
            );
    }

    public function test_security_page_requires_password_confirmation_when_enabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->create();

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_page_renders_without_two_factor_when_feature_is_disabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Security')
                ->where('canManagePasskeys', false)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation'),
            );
    }

    public function test_password_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('security.edit'));
    }

    public function test_password_update_rotates_remember_token_and_revokes_other_database_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        DB::table('sessions')->insert([
            'id' => 'other-device-session',
            'user_id' => $user->id,
            'ip_address' => '198.51.100.10',
            'user_agent' => 'Other Browser',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertNotSame('old-remember-token', $user->refresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_password_reset_rotates_remember_token_and_revokes_database_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        DB::table('sessions')->insert([
            'id' => 'active-session-id',
            'user_id' => $user->id,
            'ip_address' => '198.51.100.11',
            'user_agent' => 'Browser',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        app(ResetUserPassword::class)->reset($user, [
            'password' => 'BrandNew!Pass123',
            'password_confirmation' => 'BrandNew!Pass123',
        ]);

        $user->refresh();
        $this->assertTrue(Hash::check('BrandNew!Pass123', $user->password));
        $this->assertNotSame('old-remember-token', $user->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'active-session-id']);
    }

    public function test_password_update_invalidates_stale_sessions_on_non_database_drivers_and_destroys_previous_id(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $oldHash = $user->password;

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->withSession(['password_hash_web' => $oldHash])
            ->get(route('profile.edit'))
            ->assertOk();

        $previousId = session()->getId();

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertNotSame($previousId, session()->getId());
        $this->assertDatabaseMissing('sessions', ['id' => $previousId]);

        // Any other session (e.g. Redis) carrying the old password hash is rejected on the next request.
        config(['session.driver' => 'array']);
        $this->actingAs($user->refresh())
            ->withSession(['password_hash_web' => $oldHash])
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_password_reset_invalidates_stale_sessions_on_non_database_drivers(): void
    {
        config(['session.driver' => 'array']);

        $user = User::factory()->create();
        $oldHash = $user->password;

        app(ResetUserPassword::class)->reset($user, [
            'password' => 'BrandNew!Pass123',
            'password_confirmation' => 'BrandNew!Pass123',
        ]);

        $this->actingAs($user->refresh())
            ->withSession(['password_hash_web' => $oldHash])
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));
    }
}
