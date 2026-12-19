<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * `throttle:N,M` counts per route: the server page's polling must not use up
 * the limit of the actions on the same page (found 2026-12-06: a move answered
 * 429 after the live figures had been polled for a minute).
 */
class RateLimitPerRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'throttle:5,1'])->get('/_test/polled', fn () => 'ok')->name('test.polled');
        Route::middleware(['web', 'throttle:2,1'])->post('/_test/action', fn () => 'ok')->name('test.action');
    }

    public function test_polling_one_route_leaves_the_limit_of_another_untouched(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->get('/_test/polled')->assertOk();
        }

        $this->actingAs($user)->getJson('/_test/polled')->assertStatus(429);

        $this->actingAs($user)->post('/_test/action')->assertOk();
    }

    public function test_route_counters_use_sha256_signatures(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/_test/polled')->assertOk();

        // Laravel first formats the authenticated user's identifier, then the middleware adds the route.
        $key = hash('sha256', 'test.polled|'.sha1((string) $user->getAuthIdentifier()));
        $this->assertSame(1, RateLimiter::attempts($key));
    }

    public function test_each_route_still_has_its_own_limit_per_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)->get('/_test/polled')->assertOk();
        $this->actingAs($user)->get('/_test/polled')->assertOk();
        $this->actingAs($user)->get('/_test/polled')->assertOk();
        $this->actingAs($user)->get('/_test/polled')->assertOk();
        $this->actingAs($user)->get('/_test/polled')->assertOk();
        $this->actingAs($user)->getJson('/_test/polled')->assertStatus(429);

        $this->actingAs($other)->get('/_test/polled')->assertOk();
    }
}
