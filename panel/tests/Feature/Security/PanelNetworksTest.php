<?php

namespace Tests\Feature\Security;

use App\Domain\Access\PanelNetworks;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Middleware\RestrictPanelNetworks;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The staff panel only from allowed networks (docs/adr/0080). */
class PanelNetworksTest extends TestCase
{
    use RefreshDatabase;

    private const string INSIDE = '203.0.113.7';

    private const string OUTSIDE = '198.51.100.9';

    private function fromAddress(string $address): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address]);
    }

    private function admin(): User
    {
        return User::factory()->withTwoFactor()->create();
    }

    public function test_an_empty_list_opens_the_panel_from_everywhere(): void
    {
        $this->assertSame([], PanelNetworks::list());
        $this->fromAddress(self::OUTSIDE)->get('/login')->assertOk();
    }

    public function test_other_addresses_reach_no_page_of_the_panel(): void
    {
        PanelSettings::save(['panel_networks' => ['203.0.113.0/24', '2001:db8::/32']]);

        $this->fromAddress(self::OUTSIDE)->get('/login')->assertForbidden()
            ->assertSee(self::OUTSIDE)->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->fromAddress(self::OUTSIDE)->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertForbidden();
        $this->fromAddress(self::OUTSIDE)->post('/forgot-password', ['email' => 'a@example.com'])->assertForbidden();
        $this->fromAddress(self::OUTSIDE)->getJson('/login')->assertForbidden()->assertJsonStructure(['message']);

        // A session opened before ends its access at once.
        $this->actingAs($this->admin());
        $this->fromAddress(self::OUTSIDE)->get('/admin/settings/security')->assertForbidden();
        $this->fromAddress(self::OUTSIDE)->post('/broadcasting/auth', ['channel_name' => 'private-admin.servers.x'])->assertForbidden();
        $this->fromAddress(self::INSIDE)->get('/admin/settings/security')->assertOk();
        $this->fromAddress('2001:db8::5')->get('/admin/settings/security')->assertOk();
        // A server listening on IPv6 names IPv4 clients like this.
        $this->fromAddress('::ffff:'.self::INSIDE)->get('/admin/settings/security')->assertOk();
        $this->fromAddress('::ffff:'.self::OUTSIDE)->get('/admin/settings/security')->assertForbidden();
    }

    public function test_every_page_outside_the_customer_console_is_covered(): void
    {
        $open = [];

        foreach (app('router')->getRoutes() as $route) {
            if ($route->getName() === 'module-files') {
                $this->assertContains(RestrictPanelNetworks::class, $route->gatherMiddleware());

                continue;
            }
            if (! in_array('web', $route->gatherMiddleware(), true)) {
                $open[] = $route->uri();
            }
        }

        foreach ($open as $uri) {
            $this->assertMatchesRegularExpression('#^(up|api/v1/.+|internal/.+|branding/\{file\}|os-icons/\{file\}|theme-assets/.+|\{server\}/\{backup\}|storage/\{path\})$#', $uri);
        }
    }

    public function test_customers_and_billing_systems_are_not_affected(): void
    {
        PanelSettings::save(['panel_networks' => ['203.0.113.0/24']]);
        $server = '00000000-0000-4000-8000-000000000000';

        $this->fromAddress(self::OUTSIDE)->get('/console/'.$server)->assertNotFound();
        $this->fromAddress(self::OUTSIDE)->get(URL::temporarySignedRoute('console.link', 60, ['server' => $server, 'nonce' => 'abc']))->assertNotFound();
        $this->fromAddress(self::OUTSIDE)->getJson('/api/v1/status')->assertUnauthorized();
        $this->fromAddress(self::OUTSIDE)->get('/up')->assertOk();
    }

    public function test_forwarded_addresses_count_only_from_a_trusted_proxy(): void
    {
        PanelSettings::save(['panel_networks' => ['203.0.113.0/24']]);

        $this->fromAddress(self::OUTSIDE)->get('/login', ['X-Forwarded-For' => self::INSIDE])->assertForbidden();

        config(['proxmotion.trusted_proxies' => self::OUTSIDE]);
        $this->fromAddress(self::OUTSIDE)->get('/login', ['X-Forwarded-For' => self::INSIDE])->assertOk();
        $this->fromAddress(self::OUTSIDE)->get('/login', ['X-Forwarded-For' => '192.0.2.1'])->assertForbidden();
    }

    public function test_an_owner_saves_the_list_after_confirming_the_password(): void
    {
        $this->actingAs($this->admin())->fromAddress(self::INSIDE);
        $url = route('admin.settings.update', 'security');
        $values = ['panel_networks' => "203.0.113.0/24\n203.0.113.0/24", 'protected_networks' => '', 'session_lifetime_minutes' => 120];

        $this->put($url, $values)->assertRedirect(route('password.confirm'));
        $this->assertSame([], PanelNetworks::list());

        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->put($url, ['panel_networks' => '192.0.2.0/24', 'protected_networks' => '', 'session_lifetime_minutes' => 120])->assertSessionHasErrors('panel_networks');
        $this->put($url, ['panel_networks' => 'nonsense', 'protected_networks' => '', 'session_lifetime_minutes' => 120])->assertSessionHasErrors('panel_networks');
        $this->assertSame([], PanelNetworks::list());

        $this->put($url, $values)->assertSessionHasNoErrors();
        $this->assertSame(['203.0.113.0/24'], PanelNetworks::list());
        $this->assertSame(['from' => [], 'to' => ['203.0.113.0/24']], AuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail()->properties['changes']['panel_networks']);
        $this->get(route('admin.settings.edit', 'security'))->assertInertia(fn (Assert $page) => $page->where('environment.your_address', self::INSIDE));
    }

    public function test_only_owners_change_the_list(): void
    {
        $user = User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create();
        $this->actingAs($user)->fromAddress(self::INSIDE)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $url = route('admin.settings.update', 'security');

        $this->put($url, ['panel_networks' => '203.0.113.0/24', 'protected_networks' => '', 'session_lifetime_minutes' => 120])->assertSessionHasErrors('panel_networks');
        $this->put($url, ['panel_networks' => '', 'protected_networks' => '192.0.2.0/24', 'session_lifetime_minutes' => 120])->assertSessionHasNoErrors();
        $this->assertSame([], PanelNetworks::list());
        $this->assertSame(['192.0.2.0/24'], PanelSettings::get('protected_networks'));
    }

    public function test_a_request_without_the_list_keeps_it(): void
    {
        PanelSettings::save(['panel_networks' => ['203.0.113.0/24']]);
        $manager = User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create();
        $url = route('admin.settings.update', 'security');

        foreach ([$manager, $this->admin()] as $user) {
            $this->actingAs($user)->fromAddress(self::INSIDE)->withSession(['auth.password_confirmed_at' => now()->unix()]);
            $this->put($url, ['protected_networks' => '192.0.2.0/24', 'session_lifetime_minutes' => 120])->assertSessionHasNoErrors();
            $this->assertSame(['203.0.113.0/24'], PanelNetworks::list());
        }

        $this->actingAs($manager)->put($url, ['panel_networks' => '', 'protected_networks' => '', 'session_lifetime_minutes' => 120])->assertSessionHasErrors('panel_networks');
        $this->assertSame(['203.0.113.0/24'], PanelNetworks::list());
    }

    public function test_the_command_is_the_way_back_in(): void
    {
        PanelSettings::save(['panel_networks' => ['192.0.2.0/24']]);
        $this->fromAddress(self::OUTSIDE)->get('/login')->assertForbidden();

        $this->artisan('panel:networks', ['--allow' => ['nonsense']])->assertFailed();
        $this->artisan('panel:networks', ['--allow' => [self::OUTSIDE]])->expectsOutputToContain(self::OUTSIDE)->assertSuccessful();
        $this->assertSame(['192.0.2.0/24', self::OUTSIDE], PanelNetworks::list());
        $this->fromAddress(self::OUTSIDE)->get('/login')->assertOk();

        $this->artisan('panel:networks', ['--clear' => true])->assertSuccessful();
        $this->assertSame([], PanelNetworks::list());
        $this->assertSame(2, AuditLog::query()->where('action', 'settings.updated')->count());

        // Allowing one address never closes a panel that is open to everyone.
        $this->artisan('panel:networks', ['--allow' => [self::OUTSIDE]])->assertSuccessful();
        $this->assertSame([], PanelNetworks::list());
    }
}
