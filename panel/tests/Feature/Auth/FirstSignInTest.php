<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * An administrator without two-factor authentication is sent to set it up right after
 * signing in: the password just typed counts as confirmed, the setup comes first, and
 * a passkey is offered only to someone who has one.
 */
class FirstSignInTest extends TestCase
{
    use RefreshDatabase;

    public function test_signing_in_with_the_password_confirms_it(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
        config(['proxmotion.require_admin_two_factor' => true]);
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHas('auth.password_confirmed_at');

        $this->get(route('admin.dashboard'))->assertRedirect(route('security.edit'));
        $this->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Security')
                ->where('twoFactorRequired', true));
    }

    public function test_the_setup_is_not_marked_required_once_done_or_when_not_required(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
        $session = ['auth.password_confirmed_at' => time()];

        config(['proxmotion.require_admin_two_factor' => false]);
        $this->actingAs(User::factory()->create())->withSession($session)->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('twoFactorRequired', false));

        config(['proxmotion.require_admin_two_factor' => true]);
        $this->actingAs(User::factory()->withTwoFactor()->create())->withSession($session)->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('twoFactorRequired', false));
    }

    public function test_a_session_without_a_password_sign_in_still_confirms(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $this->actingAs(User::factory()->create())
            ->get(route('security.edit'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_the_confirmation_offers_a_passkey_only_to_someone_who_has_one(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('password.confirm'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/ConfirmPassword')
                ->where('hasPasskeys', false));
    }
}
