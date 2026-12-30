<?php

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessRefused;
use App\Domain\Access\UserAccess;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Administrators and roles pages (docs/adr/0067 §1, §3).
 */
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Olivia Owner']);
    }

    public function test_the_page_lists_users_roles_and_permissions(): void
    {
        $staff = User::factory()->withoutRole()->create(['created_by_id' => $this->owner->id, 'last_login_ip' => '192.0.2.10']);

        $this->actingAs($this->owner)->get('/admin/users')->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/Index')
            ->where('canManage', true)
            ->where('users', fn ($users) => collect($users)->firstWhere('uuid', $staff->uuid)['created_by'] === 'Olivia Owner'
                && collect($users)->firstWhere('uuid', $staff->uuid)['last_login_ip'] === '192.0.2.10'
                && collect($users)->firstWhere('uuid', $this->owner->uuid)['is_self'] === true
                && collect($users)->firstWhere('uuid', $this->owner->uuid)['editable'] === false)
            ->has('roles', 6)
            ->has('permissions', count(Permission::cases())));
    }

    public function test_an_owner_gives_a_role_overrides_and_scope(): void
    {
        $staff = User::factory()->withoutRole()->create();
        $support = Role::named('Technical support');

        $this->actingAs($this->owner)->put("/admin/users/{$staff->uuid}", [
            'role' => $support->uuid,
            'allow' => [Permission::ServersConsole->value],
            'deny' => [Permission::ServersPowerReboot->value],
            'scope_all' => true,
        ])->assertRedirect();

        $staff->refresh();
        $this->assertSame($support->id, $staff->role_id);
        $this->assertTrue($staff->hasPermission(Permission::ServersConsole));
        $this->assertFalse($staff->hasPermission(Permission::ServersPowerReboot));
        $this->assertSame(1, $staff->access_version);
        $entry = AuditLog::query()->where('action', 'user.access_changed')->sole();
        $this->assertSame('Technical support', $entry->properties['after']['role']);
        $this->assertNull($entry->properties['before']['role']);
    }

    public function test_a_manager_cannot_grant_more_than_they_hold(): void
    {
        $manager = User::factory()->withPermissions([Permission::UsersView, Permission::UsersManage, Permission::ServersView])->withTwoFactor()->create();
        $staff = User::factory()->withoutRole()->create();

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", [
            'role' => Role::named('System administrator')->uuid, 'scope_all' => false,
        ])->assertRedirect();
        $this->assertNull($staff->fresh()?->role_id);

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", [
            'allow' => [Permission::ServersTerminate->value], 'scope_all' => false,
        ]);
        $this->assertNull($staff->fresh()?->permissions_allow);

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", [
            'role' => Role::named('Owner')->uuid, 'scope_all' => true,
        ]);
        $this->assertNull($staff->fresh()?->role_id);

        $this->actingAs($manager)->put("/admin/users/{$this->owner->uuid}", ['deny' => [Permission::ServersView->value], 'scope_all' => true]);
        $this->assertNull($this->owner->fresh()?->permissions_deny);

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", [
            'allow' => [Permission::ServersView->value], 'scope_all' => false,
        ]);
        $this->assertSame([Permission::ServersView->value], $staff->fresh()?->permissions_allow);
        $this->assertSame(0, AuditLog::query()->where('action', 'user.access_changed')->where('subject_id', $this->owner->id)->count());
    }

    public function test_a_manager_cannot_lift_a_deny_of_a_permission_they_lack(): void
    {
        $manager = User::factory()->withPermissions([Permission::UsersView, Permission::UsersManage, Permission::ServersView])->withTwoFactor()->create();
        $support = Role::named('Technical support');
        $staff = User::factory()->withoutRole()->create();
        $staff->forceFill(['role_id' => $support->id, 'permissions_deny' => [Permission::ServersConsole->value, Permission::ServersView->value]])->save();

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", ['role' => $support->uuid, 'deny' => [], 'scope_all' => true]);
        $this->assertFalse($staff->refresh()->hasPermission(Permission::ServersConsole));

        $this->actingAs($manager)->put("/admin/users/{$staff->uuid}", [
            'role' => $support->uuid, 'deny' => [Permission::ServersConsole->value], 'scope_all' => true,
        ]);
        $this->assertSame([Permission::ServersConsole->value], $staff->refresh()->permissions_deny);
    }

    public function test_nobody_changes_their_own_access(): void
    {
        $this->actingAs($this->owner)->put("/admin/users/{$this->owner->uuid}", [
            'role' => Role::named('Read only')->uuid, 'scope_all' => true,
        ])->assertRedirect();

        $this->assertTrue($this->owner->fresh()?->isOwner());
        $this->actingAs($this->owner)->post("/admin/users/{$this->owner->uuid}/disable");
        $this->assertFalse($this->owner->fresh()?->isDisabled());
    }

    public function test_an_owner_disables_another_owner_who_is_then_signed_out(): void
    {
        $second = User::factory()->withTwoFactor()->create();

        $this->actingAs($second)->post("/admin/users/{$this->owner->uuid}/disable")->assertRedirect();
        $this->assertTrue($this->owner->fresh()?->isDisabled());

        // The disabled Owner holds nothing and is signed out.
        $this->actingAs($this->owner->fresh())->get('/admin/users')->assertRedirect(route('login'));
        $this->assertFalse($second->fresh()?->isDisabled());
    }

    public function test_an_owner_cannot_take_the_role_from_the_last_active_owner(): void
    {
        $second = User::factory()->withTwoFactor()->create();
        $second->forceFill(['disabled_at' => now()])->save();
        $third = User::factory()->withTwoFactor()->create();
        $third->forceFill(['role_id' => Role::named('System administrator')->id])->save();

        // Only $this->owner is an active Owner; another Owner who is disabled does not count.
        $grants = app(UserAccess::class);
        $this->expectException(AccessRefused::class);
        $grants->update($second->forceFill(['disabled_at' => null]), $this->owner, Role::named('Read only'), [], [], true);
    }

    public function test_disabling_signs_the_user_out_and_refuses_sign_in(): void
    {
        $staff = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create(['email' => 'staff@example.com']);

        $this->actingAs($staff)->get('/admin/servers')->assertOk();
        $this->actingAs($this->owner)->post("/admin/users/{$staff->uuid}/disable")->assertRedirect();

        $staff->refresh();
        $this->assertTrue($staff->isDisabled());
        $this->assertSame(1, $staff->session_epoch);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.disabled')->count());

        $this->actingAs($staff)->get('/admin/servers')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post('/login', ['email' => 'staff@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->owner)->post("/admin/users/{$staff->uuid}/enable")->assertRedirect();
        $this->assertFalse($staff->fresh()?->isDisabled());
    }

    public function test_ending_sessions_signs_out_open_sessions(): void
    {
        $staff = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();

        $this->actingAs($staff)->withSession(['session_epoch' => 0])->get('/admin/servers')->assertOk();
        $this->actingAs($this->owner)->delete("/admin/users/{$staff->uuid}/sessions")->assertRedirect();

        $this->actingAs($staff->fresh())->withSession(['session_epoch' => 0])->get('/admin/servers')->assertRedirect(route('login'));
        $this->assertSame(1, AuditLog::query()->where('action', 'user.sessions_ended')->count());
    }

    public function test_resetting_two_factor_clears_it_and_ends_sessions(): void
    {
        $staff = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();

        $this->actingAs($this->owner)->delete("/admin/users/{$staff->uuid}/two-factor")->assertRedirect();

        $staff->refresh();
        $this->assertNull($staff->two_factor_secret);
        $this->assertNull($staff->two_factor_confirmed_at);
        $this->assertSame(1, $staff->session_epoch);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.two_factor_reset')->count());
    }

    public function test_sign_in_records_time_address_and_epoch(): void
    {
        $staff = User::factory()->create(['email' => 'staff@example.com']);
        $staff->forceFill(['session_epoch' => 3])->save();

        $this->post('/login', ['email' => 'staff@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($staff);
        $this->assertSame(3, session('session_epoch'));
        $this->assertNotNull($staff->fresh()?->last_login_at);
        $this->assertSame('127.0.0.1', $staff->fresh()?->last_login_ip);
    }

    public function test_a_new_administrator_records_who_created_them(): void
    {
        $this->actingAs($this->owner)->post('/admin/users', [
            'name' => 'New Person', 'email' => 'new@example.com', 'password' => 'a-strong-password-42',
        ])->assertRedirect();

        $user = User::query()->where('email', 'new@example.com')->sole();
        $this->assertSame($this->owner->id, $user->created_by_id);
        $this->assertNull($user->role_id);
    }

    public function test_roles_are_created_changed_and_deleted_within_the_rules(): void
    {
        $this->actingAs($this->owner)->post('/admin/roles', [
            'name' => 'Night shift', 'description' => 'Restarts only.',
            'permissions' => [Permission::ServersView->value, Permission::ServersPowerReboot->value],
        ])->assertRedirect();

        $role = Role::named('Night shift');
        $this->assertEqualsCanonicalizing([Permission::ServersView, Permission::ServersPowerReboot], $role->grants());

        $holder = User::factory()->withoutRole()->create();
        $holder->forceFill(['role_id' => $role->id])->save();

        $this->actingAs($this->owner)->put("/admin/roles/{$role->uuid}", [
            'name' => 'Night shift', 'permissions' => [Permission::ServersView->value],
        ])->assertRedirect();
        $this->assertSame([Permission::ServersView], $role->fresh()?->grants());
        $this->assertSame(1, $holder->fresh()?->access_version);

        $this->actingAs($this->owner)->delete("/admin/roles/{$role->uuid}");
        $this->assertNotNull($role->fresh(), 'A role with administrators is kept.');

        $holder->forceFill(['role_id' => null])->save();
        $this->actingAs($this->owner)->delete("/admin/roles/{$role->uuid}")->assertRedirect();
        $this->assertNull($role->fresh());

        $this->assertSame(['role.created', 'role.deleted', 'role.updated'], AuditLog::query()->where('action', 'like', 'role.%')->orderBy('action')->pluck('action')->all());
    }

    public function test_the_owner_role_is_never_changed_or_deleted(): void
    {
        $owner = Role::owner();

        $this->actingAs($this->owner)->put("/admin/roles/{$owner->uuid}", ['name' => 'Boss', 'permissions' => []]);
        $this->actingAs($this->owner)->delete("/admin/roles/{$owner->uuid}");

        $this->assertSame('Owner', $owner->fresh()?->name);
    }

    public function test_a_role_manager_cannot_create_a_role_with_more_than_they_hold(): void
    {
        $manager = User::factory()->withPermissions([Permission::RolesManage, Permission::ServersView])->withTwoFactor()->create();

        $this->actingAs($manager)->post('/admin/roles', [
            'name' => 'Too much', 'permissions' => [Permission::ServersTerminate->value],
        ]);

        $this->assertNull(Role::query()->where('name', 'Too much')->first());
    }

    public function test_user_management_needs_its_permission(): void
    {
        $viewer = User::factory()->withPermissions([Permission::UsersView])->withTwoFactor()->create();
        $staff = User::factory()->withoutRole()->create();

        $this->actingAs($viewer)->get('/admin/users')->assertOk();
        $this->actingAs($viewer)->put("/admin/users/{$staff->uuid}", ['scope_all' => false])->assertForbidden();
        $this->actingAs($viewer)->post("/admin/users/{$staff->uuid}/disable")->assertForbidden();
        $this->actingAs($viewer)->post('/admin/roles', ['name' => 'X'])->assertForbidden();
    }

    public function test_without_the_dashboard_the_home_page_leads_to_what_they_may_open(): void
    {
        $nobody = User::factory()->withoutRole()->withTwoFactor()->create();
        $this->actingAs($nobody)->get('/admin')->assertRedirect(route('admin.help'));
        $this->actingAs($nobody)->get('/admin/help')->assertOk();

        $support = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();
        $this->actingAs($support)->get('/admin')->assertRedirect(route('admin.servers.index'));

        $this->actingAs($this->owner)->get('/admin')->assertInertia(fn (Assert $page) => $page->component('admin/Dashboard'));
    }

    public function test_every_permission_label_and_group_is_translated(): void
    {
        $turkish = json_decode((string) file_get_contents(lang_path('tr.json')), true);

        foreach (Permission::cases() as $permission) {
            $this->assertArrayHasKey($permission->label(), $turkish, $permission->value);
            $this->assertArrayHasKey($permission->group(), $turkish, $permission->value);
        }
    }
}
