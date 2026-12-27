<?php

namespace Tests\Feature\Admin;

use App\Enums\BackupSchedule;
use App\Enums\Permission;
use App\Enums\TaskType;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditLog;
use App\Models\InternalNote;
use App\Models\IpAddress;
use App\Models\Location;
use App\Models\Role;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\ServerCreator;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;

/**
 * What the server page adds for administrators: internal notes, the addresses
 * seen inside, rights and limits, and the details of the task history
 * (docs/adr/0089 to 0092).
 */
class ServerInsightTest extends AdminTestCase
{
    use BuildsInfrastructure;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
    }

    /**
     * @param  list<Permission>  $permissions
     */
    private function staff(array $permissions): User
    {
        $user = User::factory()->withTwoFactor()->create();
        $role = Role::query()->forceCreate(['name' => 'Limited '.Role::query()->count(), 'permissions' => array_map(fn (Permission $permission) => $permission->value, $permissions)]);
        $user->forceFill(['role_id' => $role->id])->save();

        return $user->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function prop(string $name): mixed
    {
        return $this->get(route('admin.servers.show', $this->server), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'admin/servers/Show',
            'X-Inertia-Partial-Data' => $name,
        ])->assertOk()->json("props.{$name}");
    }

    public function test_a_server_without_an_address_shows_the_free_pool_address_seen_inside_to_take_over()
    {
        $address = $this->server->ipAddresses()->firstOrFail();
        // The agent's answer of the fake follows the firewall, which keeps the address.
        $address->forceFill(['server_id' => null, 'is_primary' => false])->save();

        $seen = collect($this->prop('observed')['interfaces'])->flatMap(fn (array $interface): array => $interface['addresses'])->firstWhere('address', $address->address);

        $this->assertSame('unmanaged', $seen['state']);
        $this->assertSame($address->pool->name, $seen['pool']);
    }

    public function test_notes_are_kept_on_servers_nodes_and_clusters_and_their_text_stays_out_of_the_log()
    {
        foreach ([[$this->server, 'servers'], [$this->node, 'nodes'], [$this->cluster, 'clusters']] as [$subject, $kind]) {
            $this->post(route("admin.{$kind}.notes.store", $subject), ['body' => "First line\n<b>bold</b>", 'is_pinned' => false])->assertSessionHasNoErrors();
            $this->post(route("admin.{$kind}.notes.store", $subject), ['body' => 'Pinned one', 'is_pinned' => true])->assertSessionHasNoErrors();
            $this->post(route("admin.{$kind}.notes.store", $subject), ['body' => 'Newest', 'is_pinned' => false])->assertSessionHasNoErrors();

            $this->get(route("admin.{$kind}.show", $subject))->assertInertia(fn (Assert $page) => $page
                ->has('notes', 3)
                ->where('notes.0.body', 'Pinned one')
                ->where('notes.1.body', 'Newest')
                ->where('notes.2.body', "First line\n<b>bold</b>")
                ->where('notes.0.author', $this->admin->name)
                ->etc());
        }

        $note = InternalNote::query()->where('body', 'Newest')->firstOrFail();
        $this->put(route('admin.notes.update', $note), ['body' => 'Changed', 'is_pinned' => false])->assertSessionHasNoErrors();
        $this->assertSame('Changed', $note->refresh()->body);
        $this->assertSame($this->admin->name, $note->edited_by);
        $this->delete(route('admin.notes.destroy', $note))->assertSessionHasNoErrors();
        $this->assertModelMissing($note);

        $log = AuditLog::query()->where('action', 'like', 'note.%')->get();
        $this->assertSame(['note.created' => 9, 'note.updated' => 1, 'note.deleted' => 1], $log->countBy('action')->all());
        $this->assertStringNotContainsString('Newest', $log->toJson());
        $this->assertStringNotContainsString('Changed', $log->toJson());
    }

    public function test_a_note_needs_text_and_its_own_permissions()
    {
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => ''])->assertSessionHasErrors('body');
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => ['x']])->assertSessionHasErrors('body');
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => str_repeat('a', 5001)])->assertSessionHasErrors('body');
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => 'Mine'])->assertSessionHasNoErrors();
        $note = InternalNote::query()->sole();

        $reader = $this->staff([Permission::ServersView]);
        $this->actingAs($reader)->post(route('admin.servers.notes.store', $this->server), ['body' => 'x'])->assertForbidden();
        $this->put(route('admin.notes.update', $note), ['body' => 'x'])->assertForbidden();
        $this->delete(route('admin.notes.destroy', $note))->assertForbidden();

        // Writing on servers does not open notes of clusters the user may not see.
        $writer = $this->staff([Permission::ServersView, Permission::NotesManage]);
        $this->actingAs($writer)->post(route('admin.clusters.notes.store', $this->cluster), ['body' => 'x'])->assertForbidden();
        $this->put(route('admin.notes.update', $note), ['body' => 'Theirs'])->assertRedirect();
        $this->delete(route('admin.notes.destroy', $note))->assertForbidden();
        $this->assertSame('Theirs', $note->refresh()->body);
    }

    public function test_notes_outside_the_resource_scope_do_not_exist()
    {
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => 'Mine']);
        $note = InternalNote::query()->sole();
        $user = $this->staff([Permission::ServersView, Permission::NodesView, Permission::NotesManage, Permission::NotesDelete]);
        $this->actingAs($user)->put(route('admin.notes.update', $note), ['body' => 'Mine', 'is_pinned' => true])->assertRedirect();
        $this->limitToAnotherLocation($user);

        $this->put(route('admin.notes.update', $note), ['body' => 'x'])->assertNotFound();
        $this->delete(route('admin.notes.destroy', $note))->assertNotFound();
        $this->post(route('admin.servers.notes.store', $this->server), ['body' => 'x'])->assertNotFound();
        $this->post(route('admin.nodes.notes.store', $this->node), ['body' => 'x'])->assertNotFound();
        $this->assertSame('Mine', $note->refresh()->body);
    }

    public function test_the_addresses_seen_inside_are_compared_with_the_panels()
    {
        $own = $this->server->ipAddresses()->sole();
        [$free, $foreign] = IpAddress::query()->where('ip_pool_id', $own->ip_pool_id)->whereNull('server_id')->orderBy('id')->limit(2)->get()->all();
        $other = app(ServerCreator::class)->create($this->order(['hostname' => 'other.example.com']))->refresh();
        $taken = $other->ipAddresses()->sole()->address;
        $free = $free->refresh()->server_id === null ? $free : $foreign;
        $mac = strtolower((string) $this->server->mac_address);
        $list = fn (string ...$addresses): array => array_map(fn (string $address) => ['ip-address' => $address, 'ip-address-type' => str_contains($address, ':') ? 'ipv6' : 'ipv4', 'prefix' => 24], $addresses);
        $this->proxmox->guestInterfaces[$this->server->vmid] = [
            ['name' => 'lo', 'hardware-address' => '00:00:00:00:00:00', 'ip-addresses' => $list('127.0.0.1', '::1')],
            ['name' => 'eth0', 'hardware-address' => $mac, 'ip-addresses' => $list($own->address, $free->address, $taken, '198.18.0.9', 'fe80::1')],
            ['name' => 'docker0', 'hardware-address' => '02:42:00:00:00:01', 'ip-addresses' => $list('172.17.0.1', $taken)],
        ];

        $observed = $this->prop('observed');

        $this->assertTrue($observed['available']);
        $this->assertSame('Debian GNU/Linux 13 (trixie)', $observed['system']);
        $this->assertSame([], $observed['missing']);
        $this->assertSame(['eth0', 'docker0'], array_column($observed['interfaces'], 'name'));
        $this->assertSame([0, null], array_column($observed['interfaces'], 'card'));
        $this->assertSame([$own->address => 'managed', $free->address => 'unmanaged', $taken => 'conflict', '198.18.0.9' => 'unmanaged'], array_column($observed['interfaces'][0]['addresses'], 'state', 'address'));
        $this->assertSame($other->uuid, $observed['interfaces'][0]['addresses'][2]['server']['uuid']);
        $this->assertSame(['172.17.0.1' => 'internal', $taken => 'internal'], array_column($observed['interfaces'][1]['addresses'], 'state', 'address'));
        // Nothing was taken over.
        $this->assertNull($free->refresh()->server_id);
        $this->assertSame(1, $this->server->ipAddresses()->count());
    }

    public function test_an_assigned_address_the_guest_lacks_is_missing_and_a_silent_agent_is_said()
    {
        $own = $this->server->ipAddresses()->sole()->address;
        $this->proxmox->guestInterfaces[$this->server->vmid] = [];
        $this->assertSame([$own], $this->prop('observed')['missing']);

        $this->proxmox->agentDown[$this->server->vmid] = true;
        $this->assertFalse($this->prop('observed')['available']);
    }

    public function test_the_limits_show_what_differs_from_the_package_and_can_be_taken_back()
    {
        $rows = array_column($this->prop('limits')['rows'], null, 'key');
        $this->assertFalse($this->prop('limits')['can_reset']);
        $this->assertSame('package', $rows['cpu_cores']['source']);

        $this->server->forceFill(['cpu_cores' => 1, 'port_speed_mbps' => 10, 'disk_mib' => $this->server->disk_mib + 1024, 'backup_schedule' => BackupSchedule::Weekly])->save();
        $limits = $this->prop('limits');
        $rows = array_column($limits['rows'], null, 'key');
        $this->assertTrue($limits['can_reset']);
        $this->assertSame(['key' => 'cpu_cores', 'value' => 1, 'package' => $this->package->cpu_cores, 'source' => 'custom'], $rows['cpu_cores']);
        $this->assertSame('custom', $rows['backup_schedule']['source']);
        $this->assertSame('weekly', $rows['backup_schedule']['value']);

        $disk = $this->server->disk_mib;
        $this->post(route('admin.servers.limits.reset', $this->server))->assertSessionHasNoErrors();
        $this->server->refresh();
        $this->assertSame($this->package->cpu_cores, $this->server->cpu_cores);
        $this->assertSame($this->package->port_speed_mbps, $this->server->port_speed_mbps);
        $this->assertSame($disk, $this->server->disk_mib, 'The disk never shrinks.');
        $this->assertSame(1, $this->server->ipAddresses()->count());
        $this->assertFalse($this->prop('limits')['can_reset'], 'A larger disk alone is nothing to take back.');
    }

    public function test_taking_the_limits_back_needs_every_resource_permission_and_a_package()
    {
        $this->actingAs($this->staff([Permission::ServersView, Permission::ServersResourcesCpu]))
            ->post(route('admin.servers.limits.reset', $this->server))->assertForbidden();

        $this->server->forceFill(['package_id' => null])->save();
        $this->actingAs($this->admin)->post(route('admin.servers.limits.reset', $this->server))->assertRedirect();
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::ChangeResources)->count());
    }

    public function test_the_task_history_keeps_who_where_and_what_changed_without_secrets()
    {
        $this->server->forceFill(['cpu_cores' => 1])->save();
        $this->post(route('admin.servers.limits.reset', $this->server))->assertSessionHasNoErrors();

        $task = Task::query()->where('type', TaskType::ChangeResources)->sole();
        $this->assertSame($this->admin->name, $task->details['actor']);
        $this->assertSame('user', $task->details['actor_type']);
        $this->assertSame($this->node->name, $task->details['place']['node']);
        $this->assertSame([['field' => 'cpu_cores', 'from' => 1, 'to' => $this->package->cpu_cores]], $task->details['changes']);
        $this->assertArrayNotHasKey('before', $task->details);

        $create = Task::query()->where('type', TaskType::Create)->sole();
        $this->assertSame($this->osTemplate->name, $create->details['facts']['os_template']);
        $this->assertStringNotContainsString((string) $this->server->root_password, (string) json_encode($create->details));

        // Names of its time, whatever they are called today.
        $name = $this->node->name;
        $this->node->forceFill(['name' => 'renamed'])->save();
        $this->assertSame($name, $this->prop('tasks')[0]['details']['place']['node']);
    }

    private function limitToAnotherLocation(User $user): void
    {
        DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => 'location', 'scope_id' => Location::factory()->create()->id, 'effect' => 'include']);
        $user->forceFill(['scope_all' => false])->save();
        $this->actingAs($user->refresh());
    }
}
