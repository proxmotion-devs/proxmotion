<?php

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Http\Authorization\RoutePermissions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Default deny of the admin panel (docs/adr/0067 §1.5): every admin route is
 * mapped, refused without its permission and allowed past the check with it.
 */
class RoutePermissionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<Route>
     */
    private static function adminRoutes(): array
    {
        return array_values(array_filter(
            Router::getRoutes()->getRoutes(),
            fn (Route $route): bool => str_starts_with((string) $route->getName(), 'admin.'),
        ));
    }

    public function test_every_admin_route_is_mapped_and_every_mapping_is_a_route(): void
    {
        $names = array_map(fn (Route $route): string => (string) $route->getName(), self::adminRoutes());
        $mapped = array_keys(RoutePermissions::map());

        $this->assertNotEmpty($names);
        $this->assertSame([], array_values(array_diff($names, $mapped)), 'Admin routes without permissions in RoutePermissions');
        $this->assertSame([], array_values(array_diff($mapped, $names)), 'RoutePermissions entries without a route');
    }

    public function test_every_admin_route_runs_behind_the_permission_middleware(): void
    {
        foreach (self::adminRoutes() as $route) {
            $this->assertContains('admin.permission', $route->gatherMiddleware(), $route->getName().' skips admin.permission');
        }
    }

    public function test_a_user_without_the_permission_is_refused_before_any_record_is_looked_up(): void
    {
        $user = User::factory()->withoutRole()->withTwoFactor()->create();
        $wrong = [];

        foreach (self::adminRoutes() as $route) {
            $rule = RoutePermissions::map()[(string) $route->getName()];
            $status = $this->actingAs($user)->call($route->methods()[0], $this->url($route))->getStatusCode();

            if ($rule === RoutePermissions::ANYONE ? $status === 403 : $status !== 403) {
                $wrong[] = $route->getName().' answered '.$status;
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_a_user_with_the_permission_passes_the_check(): void
    {
        config(['proxmotion.theme_admins' => '*']);
        $wrong = [];

        foreach (self::adminRoutes() as $route) {
            $rule = RoutePermissions::map()[(string) $route->getName()];
            $permissions = match (true) {
                $rule === RoutePermissions::ANYONE => [],
                $rule instanceof Permission => [$rule],
                $rule instanceof \Closure => [Permission::ServersPowerStart],
                isset($rule['any']) => [$rule['any'][0]],
                default => $rule['all'],
            };
            $user = User::factory()->withPermissions($permissions)->withTwoFactor()->create();

            // Past the check, a made-up identifier is a 404 and a page renders or redirects.
            $status = $this->actingAs($user)->call($route->methods()[0], $this->url($route))->getStatusCode();
            if ($status === 403) {
                $wrong[] = $route->getName();
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_a_power_action_needs_its_own_permission(): void
    {
        $user = User::factory()->withPermissions([Permission::ServersPowerStart])->withTwoFactor()->create();
        $server = Str::uuid();

        $this->actingAs($user)->post("/admin/servers/{$server}/power/stop")->assertForbidden();
        $this->actingAs($user)->post("/admin/servers/{$server}/power/unknown")->assertNotFound();
        $this->actingAs($user)->post("/admin/servers/{$server}/power/start")->assertNotFound();
    }

    public function test_a_deny_wins_over_the_role(): void
    {
        $user = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();
        $user->forceFill(['permissions_deny' => [Permission::ServersView->value]])->save();

        $this->actingAs($user)->get('/admin/servers')->assertForbidden();
    }

    private function url(Route $route): string
    {
        $uri = preg_replace_callback('/\{(\w+)\??\}/', function (array $m) use ($route): string {
            if ($m[1] === 'action') {
                return 'start';
            }
            // A constrained parameter gets a value its pattern accepts, so routing reaches the middleware.
            $pattern = $route->wheres[$m[1]] ?? null;
            foreach ([...explode('|', (string) $pattern), '1', 'servers', (string) Str::uuid()] as $value) {
                if ($pattern === null ? $value === '1' : preg_match('/^(?:'.$pattern.')$/', $value) === 1) {
                    return $pattern === null ? (string) Str::uuid() : $value;
                }
            }

            return (string) Str::uuid();
        }, $route->uri());

        return '/'.ltrim((string) $uri, '/');
    }
}
