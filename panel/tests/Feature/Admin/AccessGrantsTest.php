<?php

namespace Tests\Feature\Admin;

use App\Actions\CreateAdministrator;
use App\Domain\Access\AccessGrants;
use App\Domain\Access\AccessRefused;
use App\Domain\Access\BuiltInRoles;
use App\Enums\Permission;
use App\Models\Cluster;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Roles, overrides, escalation rules and the last Owner (docs/adr/0067 §1).
 */
class AccessGrantsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_creates_the_built_in_roles(): void
    {
        $names = Role::query()->orderBy('id')->pluck('name')->all();

        $this->assertSame(array_keys(BuiltInRoles::all()), $names);
        $this->assertTrue(Role::owner()->is_system);
        $this->assertSame(Permission::cases(), Role::owner()->grants());
    }

    public function test_effective_permissions_are_role_plus_allow_minus_deny(): void
    {
        $user = User::factory()->withPermissions([Permission::ServersView, Permission::ServersPowerStart])->create();
        $user->forceFill([
            'permissions_allow' => [Permission::ServersPowerReboot->value, 'no.such.permission'],
            'permissions_deny' => [Permission::ServersPowerStart->value],
        ])->save();

        $this->assertSame([Permission::ServersView, Permission::ServersPowerReboot], $user->fresh()?->permissions());
    }

    public function test_global_permissions_need_an_unrestricted_scope(): void
    {
        $user = User::factory()->withPermissions([Permission::SettingsManage, Permission::ServersView])->create();
        $this->assertTrue($user->hasPermission(Permission::SettingsManage));

        $user->forceFill(['scope_all' => false])->save();
        $user = $user->fresh();

        $this->assertFalse($user?->hasPermission(Permission::SettingsManage));
        $this->assertTrue($user?->hasPermission(Permission::ServersView));
    }

    public function test_an_owner_holds_everything_and_denies_do_not_apply(): void
    {
        $owner = User::factory()->create(['scope_all' => false]);
        $owner->forceFill(['permissions_deny' => [Permission::UsersManage->value]])->save();

        $this->assertTrue($owner->fresh()?->hasPermission(Permission::UsersManage));
        $this->assertSame(Permission::cases(), $owner->fresh()?->permissions());
    }

    public function test_a_user_without_a_role_holds_nothing(): void
    {
        $this->assertSame([], User::factory()->withoutRole()->create()->permissions());
    }

    public function test_permission_values_are_gate_abilities(): void
    {
        $user = User::factory()->withPermissions([Permission::ServersView])->create();

        $this->assertTrue(Gate::forUser($user)->allows('servers.view'));
        $this->assertFalse(Gate::forUser($user)->allows('servers.terminate'));
        // Other abilities keep their own rules.
        $this->assertFalse(Gate::forUser($user)->allows('manage-themes'));
    }

    public function test_theme_packages_need_the_permission_and_the_theme_admins_list(): void
    {
        config(['proxmotion.theme_admins' => '*']);
        $owner = User::factory()->create();
        $other = User::factory()->withPermissions([Permission::ServersView])->create();

        $this->assertTrue(Gate::forUser($owner)->allows('manage-themes'));
        $this->assertFalse(Gate::forUser($other)->allows('manage-themes'));

        config(['proxmotion.theme_admins' => 'someone-else']);
        $this->assertFalse(Gate::forUser($owner)->allows('manage-themes'));
    }

    public function test_the_installer_creates_an_owner_and_the_panel_a_user_without_access(): void
    {
        $creator = new CreateAdministrator;

        $first = $creator->create(['name' => 'First', 'email' => 'first@example.com', 'password' => 'secret-password-1'], null, owner: true);
        $second = $creator->create(['name' => 'Second', 'email' => 'second@example.com', 'password' => 'secret-password-2'], $first);

        $this->assertTrue($first->fresh()?->isOwner());
        $this->assertTrue($first->fresh()?->scope_all);
        $this->assertNull($second->fresh()?->role_id);
        $this->assertFalse($second->fresh()?->scope_all);
        $this->assertSame([], $second->fresh()?->permissions());
    }

    public function test_nobody_edits_themself_and_only_owners_edit_owners(): void
    {
        $grants = new AccessGrants;
        $owner = User::factory()->create();
        $manager = User::factory()->withPermissions([Permission::UsersManage, Permission::ServersView])->create();
        $staff = User::factory()->withPermissions([Permission::ServersView])->create();

        $this->assertFalse($grants->mayEdit($owner, $owner));
        $this->assertFalse($grants->mayEdit($manager, $manager));
        $this->assertFalse($grants->mayEdit($manager, $owner));
        $this->assertTrue($grants->mayEdit($manager, $staff));
        $this->assertTrue($grants->mayEdit($owner, $manager));
        $this->assertFalse($grants->mayEdit($staff, $manager));
    }

    public function test_only_permissions_one_holds_can_be_granted(): void
    {
        $grants = new AccessGrants;
        $manager = User::factory()->withPermissions([Permission::UsersManage, Permission::ServersView])->create();
        $small = Role::factory()->with([Permission::ServersView])->create();
        $large = Role::factory()->with([Permission::ServersView, Permission::ServersTerminate])->create();

        $this->assertTrue($grants->mayAssign($manager, $small));
        $this->assertFalse($grants->mayAssign($manager, $large));
        $this->assertFalse($grants->mayAssign($manager, Role::owner()));
        $this->assertTrue($grants->mayAssign(User::factory()->create(), Role::owner()));
        $this->assertTrue($grants->mayAllow($manager, [Permission::ServersView]));
        $this->assertFalse($grants->mayAllow($manager, [Permission::SettingsManage]));
    }

    public function test_roles_are_edited_within_ones_own_permissions(): void
    {
        $grants = new AccessGrants;
        $admin = User::factory()->withPermissions([Permission::RolesManage, Permission::UsersManage, Permission::ServersView])->create();
        $role = Role::factory()->with([Permission::ServersView])->create();

        $this->assertTrue($grants->mayEditRole($admin, $role, [Permission::ServersView]));
        $this->assertFalse($grants->mayEditRole($admin, $role, [Permission::ServersTerminate]));
        $this->assertFalse($grants->mayEditRole($admin, Role::owner(), []));
        // The role the admin holds is not theirs to widen.
        $this->assertFalse($grants->mayEditRole($admin, $admin->role, []));
        $this->assertTrue($grants->mayEditRole(User::factory()->create(), $admin->role, [Permission::ServersTerminate]));
    }

    public function test_the_last_owner_keeps_the_owner_role(): void
    {
        $grants = new AccessGrants;
        $owner = User::factory()->create();
        $other = Role::named('Read only');

        $this->expectException(AccessRefused::class);

        try {
            $grants->keepingAnOwner($owner, fn () => $owner->forceFill(['role_id' => $other->id])->save());
        } finally {
            $this->assertTrue($owner->fresh()?->isOwner());
        }
    }

    public function test_an_owner_can_step_down_while_another_is_left(): void
    {
        $grants = new AccessGrants;
        $owner = User::factory()->create();
        User::factory()->create();

        $grants->keepingAnOwner($owner, fn () => $owner->forceFill(['role_id' => Role::named('Read only')->id])->save());

        $this->assertFalse($owner->fresh()?->isOwner());
    }

    public function test_the_live_statistics_channel_needs_servers_view(): void
    {
        $server = Server::factory()->create();
        $allowed = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();
        $refused = User::factory()->withoutRole()->withTwoFactor()->create();
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => 'a']);
        // Channels are registered on the broadcaster in use when the app boots (null in tests).
        Broadcast::purge();
        require base_path('routes/channels.php');

        $this->actingAs($refused)
            ->post('/broadcasting/auth', ['channel_name' => 'private-admin.servers.'.$server->uuid, 'socket_id' => '1.1'])
            ->assertForbidden();
        $this->actingAs($allowed)
            ->post('/broadcasting/auth', ['channel_name' => 'private-admin.servers.'.$server->uuid, 'socket_id' => '1.1'])
            ->assertOk();
    }

    public function test_search_lists_only_what_the_administrator_may_view(): void
    {
        Server::factory()->create(['hostname' => 'harbour.example']);
        Cluster::factory()->create(['name' => 'harbour-cluster']);
        $user = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();

        $types = collect($this->actingAs($user)->getJson('/admin/search?search=harbour')->assertOk()->json('groups'))->pluck('type');
        $this->assertSame(['server'], $types->all());

        $pages = collect($this->actingAs($user)->getJson('/admin/search?search=settings')->json('groups'))->pluck('type');
        $this->assertNotContains('page', $pages->all());
    }
}
