<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get(route('login'));

        $response->assertOk();
    }

    public function test_sessions_are_encrypted_by_default(): void
    {
        $this->assertTrue(config('session.encrypt'));
        $this->assertInstanceOf(EncryptedStore::class, app('session')->driver());
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('admin.dashboard', absolute: false));
    }

    public function test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->withTwoFactor()->create();

        $response = $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.login'));
        $response->assertSessionHas('login.id', $user->id);
        $this->assertGuest();
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_admin_history_is_encrypted_over_https_and_loopback_http(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        foreach (['https://panel.example.test', 'http://localhost', 'http://127.0.0.1'] as $origin) {
            $response = $this->get($origin.'/admin')->assertOk();
            $this->assertTrue($response->viewData('page')['encryptHistory']);
        }
    }

    public function test_admin_history_encryption_requires_a_trustworthy_origin(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $response = $this->get('http://panel.example.test/admin')->assertOk();
        $this->assertFalse($response->viewData('page')['encryptHistory'] ?? false);
    }

    public function test_signing_out_clears_the_browsers_page_history()
    {
        $user = User::factory()->create();

        $this->assertFalse($this->get(route('login'))->viewData('page')['clearHistory'] ?? false);

        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));

        // The next page tells Inertia to drop its history and the key that
        // encrypted it, so going back cannot show pages of the session.
        $this->assertTrue($this->get(route('login'))->viewData('page')['clearHistory'] ?? false);
        $this->assertFalse($this->get(route('login'))->viewData('page')['clearHistory'] ?? false);
    }

    public function test_users_are_rate_limited()
    {
        $user = User::factory()->create();

        RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        // The login page gets a toast instead of Laravel's 429 page (ErrorPages).
        $response->assertRedirect(route('login'))
            ->assertSessionHas('inertia.flash_data.toast.message', fn (string $message) => str_starts_with($message, 'Too many requests.'));
        $this->assertGuest();
    }
}
