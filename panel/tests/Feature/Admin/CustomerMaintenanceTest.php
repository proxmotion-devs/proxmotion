<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Settings\CustomerMaintenance;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

final class CustomerMaintenanceTest extends AdminTestCase
{
    public function test_panel_time_is_converted_once_and_the_banner_and_audit_follow_the_switch(): void
    {
        PanelSettings::save(['timezone' => 'Europe/Istanbul']);
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(10, 0));
        $url = route('admin.maintenance.update');
        $input = ['active' => true, 'message' => '<b>Network</b>', 'until' => '2026-12-22T13:30'];
        $this->put($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->put($url, $input)->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'maintenance.started', 'user_id' => $this->admin->id]);
        $this->assertDatabaseCount('audit_logs', 1);

        foreach ([route('admin.settings.edit', 'general'), route('admin.help')] as $page) {
            $this->get($page)->assertOk()->assertInertia(fn (Assert $view) => $view
                ->where('customerMaintenance.active', true)
                ->where('customerMaintenance.message', '<b>Network</b>')
                ->where('customerMaintenance.until', '2026-12-22T10:30:00+00:00')
                ->missing('settings.customer_maintenance'));
        }

        // Another administrator's page still offers the start: their input is refused, not dropped silently.
        $this->put($url, ['active' => true, 'message' => 'Other'])->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame('<b>Network</b>', CustomerMaintenance::status()['message']);

        $this->put($url, ['active' => false])->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'maintenance.ended', 'user_id' => $this->admin->id]);
        $this->get(route('admin.help'))->assertInertia(fn (Assert $view) => $view
            ->where('customerMaintenance.active', false)
            ->where('customerMaintenance.message', null)
            ->where('customerMaintenance.until', null));
    }

    public function test_the_permission_is_global_and_distinct_from_settings_access(): void
    {
        $this->assertTrue(Permission::MaintenanceManage->isGlobal());
        foreach (Role::query()->where('is_system', true)->get() as $role) {
            $this->assertSame(in_array(Permission::SettingsManage, $role->grants(), true),
                in_array(Permission::MaintenanceManage, $role->grants(), true), $role->name);
        }
        $url = route('admin.maintenance.update');
        $staff = User::factory()->withTwoFactor()->withPermissions([Permission::SettingsManage])->create();
        $this->actingAs($staff)->put($url, ['active' => true])->assertForbidden();
        $manager = User::factory()->withTwoFactor()->withPermissions([Permission::MaintenanceManage])->create();
        $this->actingAs($manager)->put($url, ['active' => true])->assertRedirect();
        $this->actingAs($staff)->put($url, ['active' => false])->assertForbidden();
        $this->get(route('admin.help'))->assertInertia(fn (Assert $page) => $page->where('customerMaintenance.active', true));
    }

    public function test_only_future_local_times_and_at_most_500_characters_are_accepted(): void
    {
        PanelSettings::save(['timezone' => 'America/New_York']);
        $this->travelTo(now()->setDate(2026, 1, 1)->setTime(12, 0));
        $url = route('admin.maintenance.update');
        foreach (['2026-01-01T07:00', '2026-01-01T06:59', '2026-03-08T02:30', 'tomorrow'] as $until) {
            $this->put($url, ['active' => true, 'until' => $until])->assertSessionHasErrors('until');
        }
        $this->put($url, ['message' => str_repeat('x', 501)])->assertSessionHasErrors(['message', 'active']);
        $this->assertFalse(CustomerMaintenance::status()['active']);
        $this->put($url, ['active' => true, 'message' => str_repeat('x', 500)])->assertSessionHasNoErrors();
        $this->assertTrue(CustomerMaintenance::status()['active']);
    }

    public function test_a_warm_settings_cache_needs_no_state_query(): void
    {
        PanelSettings::get('timezone');
        DB::enableQueryLog();
        CustomerMaintenance::status();
        $this->assertSame([], DB::getQueryLog());
    }
}
