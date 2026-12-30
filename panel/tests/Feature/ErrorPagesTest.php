<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use RedisException;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->get('/_test/broken', fn () => throw new RuntimeException('Broken.'));
        Route::middleware('web')->get('/_test/redis-down', fn () => throw new RedisException('Private connection details.'));
        Route::get('/api/_test/redis-down', fn () => throw new RedisException('Private connection details.'));
        Route::middleware('web')->post('/_test/expired', fn () => throw new TokenMismatchException);
        Route::middleware(['web', 'throttle:1,1'])->post('/_test/limited', fn () => back());
    }

    public function test_too_many_requests_go_back_with_a_toast_instead_of_laravels_page(): void
    {
        $this->from('/admin')->post('/_test/limited')->assertRedirect('/admin');

        $this->from('/admin')
            ->post('/_test/limited')
            ->assertRedirect('/admin')
            ->assertSessionHas('inertia.flash_data.toast.message', fn (string $message) => str_starts_with($message, 'Too many requests. Try again in '));
    }

    public function test_too_many_requests_never_go_back_to_another_site(): void
    {
        $this->post('/_test/limited');

        $this->withHeader('referer', 'https://evil.example/phish')
            ->post('/_test/limited')
            ->assertRedirect(url('/'));

        $this->withHeader('referer', '//evil.example/phish')
            ->post('/_test/limited')
            ->assertRedirect(url('/'));

        $this->withHeader('referer', url('/admin/servers'))
            ->post('/_test/limited')
            ->assertRedirect(url('/admin/servers'));
    }

    public function test_a_page_that_is_too_many_requests_keeps_its_answer_instead_of_looping(): void
    {
        Route::middleware(['web', 'throttle:1,1'])->get('/_test/limited-page', fn () => 'ok');

        $this->get('/_test/limited-page')->assertOk();
        $this->from('/_test/limited-page')
            ->get('/_test/limited-page')
            ->assertStatus(429)
            ->assertHeaderMissing('Location');
    }

    public function test_an_expired_page_never_goes_back_to_another_site(): void
    {
        $this->withHeader('referer', 'https://evil.example/phish')
            ->post('/_test/expired')
            ->assertRedirect(url('/'));
    }

    public function test_too_many_api_requests_keep_their_json_answer(): void
    {
        Route::middleware(['api', 'throttle:1,1'])->get('/api/_test/limited', fn () => ['ok' => true]);

        $this->getJson('/api/_test/limited')->assertOk();
        $this->getJson('/api/_test/limited')->assertStatus(429)->assertJsonStructure(['message']);
    }

    public function test_a_missing_record_shows_the_panels_page_with_its_props(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get('/admin/servers/00000000-0000-0000-0000-000000000000')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('errors/Show')
                ->where('status', 404)
                ->where('auth.user.email', fn (string $email) => $email !== '')
                ->has('name'));
    }

    public function test_a_missing_or_forbidden_page_speaks_the_users_language(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create(['locale' => 'tr']))
            ->get('/admin/servers/00000000-0000-0000-0000-000000000000')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'tr'));

        $this->actingAs(User::factory()->withTwoFactor()->withoutRole()->create(['locale' => 'tr']))
            ->get('/admin/servers')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'tr'));
    }

    public function test_an_unknown_address_shows_it_without_a_session(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('errors/Show')
                ->where('status', 404)
                ->where('auth.user', null)
                ->has('locale'));
    }

    public function test_a_server_error_shows_it_unless_debugging(): void
    {
        config(['app.debug' => false]);

        $this->get('/_test/broken')
            ->assertInternalServerError()
            ->assertInertia(fn (Assert $page) => $page->component('errors/Show')->where('status', 500));

        config(['app.debug' => true]);

        $this->get('/_test/broken')
            ->assertInternalServerError()
            ->assertSee('Broken.');
    }

    public function test_a_redis_outage_returns_a_standalone_retryable_browser_error(): void
    {
        config(['app.debug' => true]);

        $this->get('/_test/redis-down')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '15')
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('The panel is temporarily unavailable. Please try again shortly.')
            ->assertDontSee('Private connection details.')
            ->assertHeaderMissing('X-Inertia');
    }

    public function test_a_redis_outage_returns_a_retryable_api_error(): void
    {
        $this->getJson('/api/_test/redis-down')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '15')
            ->assertExactJson(['message' => 'The panel is temporarily unavailable. Please try again shortly.']);
    }

    public function test_an_expired_page_goes_back_with_a_toast(): void
    {
        $this->from('/admin')
            ->post('/_test/expired')
            ->assertRedirect('/admin')
            ->assertSessionHas('inertia.flash_data.toast.message', 'The page expired. Please try again.');
    }

    public function test_the_api_keeps_its_json_errors(): void
    {
        $this->getJson('/api/v1/servers/00000000-0000-0000-0000-000000000000')
            ->assertUnauthorized()
            ->assertJsonStructure(['message']);

        $this->get('/api/v1/no-such-endpoint')->assertNotFound()->assertHeaderMissing('X-Inertia');
    }
}
