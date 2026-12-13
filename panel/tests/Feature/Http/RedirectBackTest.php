<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\IpPool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * `back()` without a Referer (App\Http\Middleware\StartSession): it returns to
 * the page an action came from, never to a JSON answer or the dashboard.
 */
class RedirectBackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::get('/_test/page/{page}', fn (string $page) => $page)->name('test.page');
            Route::get('/_test/json', fn () => ['stats' => null])->name('test.json');
            Route::post('/_test/action', fn () => back())->name('test.action');
        });
    }

    /** @return array<string, string> */
    private function inertia(array $extra = []): array
    {
        return [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
            ...$extra,
        ];
    }

    public function test_an_inertia_page_visit_is_where_back_returns(): void
    {
        $this->get('/_test/page/first')->assertOk();
        $this->withHeaders($this->inertia())->get('/_test/page/second')->assertOk();

        $this->flushHeaders()->post('/_test/action')->assertRedirect('/_test/page/second');
    }

    public function test_json_requests_are_not_where_back_returns(): void
    {
        $this->withHeaders($this->inertia())->get('/_test/page/server')->assertOk();
        // The server page's statistics, fetched without X-Requested-With.
        $this->flushHeaders()->withHeader('Accept', 'application/json')->get('/_test/json')->assertOk();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->get('/_test/json')->assertOk();

        $this->flushHeaders()->post('/_test/action')->assertRedirect('/_test/page/server');
    }

    public function test_partial_reloads_keep_the_page_remembered(): void
    {
        $this->withHeaders($this->inertia())->get('/_test/page/pool')->assertOk();
        $this->withHeaders($this->inertia([
            'X-Inertia-Partial-Component' => 'admin/Dashboard',
            'X-Inertia-Partial-Data' => 'live',
        ]))->get('/_test/page/dashboard')->assertOk();

        $this->flushHeaders()->post('/_test/action')->assertRedirect('/_test/page/pool');
    }

    public function test_deleting_an_address_returns_to_its_pool(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $pool = IpPool::factory()->create();
        $address = $pool->addresses()->make()->forceFill(['address' => '192.0.2.10']);
        $address->save();

        $this->get(route('admin.dashboard'))->assertOk();
        $this->withHeaders($this->inertia())->get(route('admin.ip-pools.show', $pool))->assertOk();

        $this->flushHeaders()
            ->delete(route('admin.ip-addresses.destroy', $address))
            ->assertRedirect(route('admin.ip-pools.show', $pool));
    }
}
