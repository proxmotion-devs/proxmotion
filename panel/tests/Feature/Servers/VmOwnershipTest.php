<?php

namespace Tests\Feature\Servers;

use App\Domain\Migration\AdoptServer;
use App\Domain\Servers\ConsoleSessions;
use App\Domain\Servers\ConsoleUnavailable;
use App\Domain\Servers\GuestSshKeys;
use App\Domain\Servers\GuestSshKeysUnavailable;
use App\Domain\Servers\ServerPower;
use App\Domain\Usage\DiskSpace;
use App\Enums\NetworkModel;
use App\Enums\PowerAction;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Pipelines\CreateServerPipeline;
use App\Provisioning\ServerCreator;
use App\Provisioning\StaleVolumes;
use App\Provisioning\TaskRunner;
use App\Provisioning\VmOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Every operation checks that the VM under the server's VMID is the
 * server's (App\Provisioning\VmOwnership) before it changes it, runs
 * anything inside it or opens its console.
 */
class VmOwnershipTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function config(): array
    {
        return $this->proxmox->vms[$this->server->vmid]['config'];
    }

    /** Another server's VM under this server's VMID. */
    private function giveTheVmToAnotherServer(): void
    {
        $this->proxmox->vms[$this->server->vmid]['config']['description'] = 'Managed by Proxmotion. Server '.Str::uuid();
    }

    /** A VM the panel never made: no notes, another MAC address and name. */
    private function replaceTheVmByHand(): void
    {
        $this->proxmox->vms[$this->server->vmid]['config']['description'] = 'customer database';
        $this->proxmox->vms[$this->server->vmid]['config']['name'] = 'db1';
        $this->proxmox->vms[$this->server->vmid]['config']['net0'] = 'virtio=BC:24:11:99:99:99,bridge=vmbr0';
    }

    public function test_a_vm_without_notes_or_a_network_interface_is_foreign(): void
    {
        $config = $this->config();
        unset($config['net0'], $config['description']);
        $this->expectException(ForeignVm::class);
        app(VmOwnership::class)->assertConfig($config, $this->server);
    }

    public function test_tasks_never_touch_a_vm_of_another_server()
    {
        $this->giveTheVmToAnotherServer();

        foreach ([PowerAction::Stop, PowerAction::Reboot] as $action) {
            $task = app(ServerPower::class)->request($this->server->refresh(), $action, $this->admin, null)->refresh();

            $this->assertSame(TaskStatus::Failed, $task->status);
            $this->assertStringContainsString('was not created by Proxmotion for this server', (string) $task->error);
        }

        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_tasks_never_touch_a_vm_the_panel_never_made()
    {
        $this->replaceTheVmByHand();

        $task = app(ServerPower::class)->request($this->server, PowerAction::Stop, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);

        $terminate = app(TaskRunner::class)->start($this->server->refresh(), TaskType::Terminate, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Failed, $terminate->status);
        $this->assertArrayHasKey($this->server->vmid, $this->proxmox->vms);
        $this->assertNotSame(ServerStatus::Terminated, $this->server->refresh()->status);
    }

    public function test_the_servers_own_vm_without_notes_is_still_its_own()
    {
        // Servers created before the notes were written: the MAC address says it is theirs.
        $this->proxmox->vms[$this->server->vmid]['config']['description'] = '';

        $task = app(ServerPower::class)->request($this->server, PowerAction::Stop, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('stopped', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_the_console_logs_and_guest_reads_refuse_a_foreign_vm()
    {
        $this->giveTheVmToAnotherServer();

        try {
            app(ConsoleSessions::class)->open($this->server, $this->admin);
            $this->fail('The console of another server\'s VM was opened.');
        } catch (ConsoleUnavailable) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(GuestSshKeysUnavailable::class);
        $this->assertFalse(app(DiskSpace::class)->refresh($this->server)['available']);
        app(GuestSshKeys::class)->read($this->server);
    }

    public function test_reading_ssh_keys_from_an_unreachable_cluster_is_unavailable_not_an_error()
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->expectException(GuestSshKeysUnavailable::class);

        app(GuestSshKeys::class)->read($this->server);
    }

    public function test_old_disk_copies_are_never_deleted_from_a_vm_the_panel_never_made()
    {
        $this->server->forceFill(['stale_volumes' => [[
            'volume' => "local-lvm:vm-{$this->server->vmid}-disk-9",
            'cluster_id' => $this->server->cluster_id, 'node' => $this->node->name, 'vmid' => $this->server->vmid,
        ]]])->save();
        $this->replaceTheVmByHand();
        $writes = count($this->proxmox->writes);

        app(StaleVolumes::class)->clean($this->server->refresh());

        $this->assertSame($writes, count($this->proxmox->writes), 'Nothing is deleted from a foreign VM.');
        $this->assertNotNull($this->server->refresh()->stale_volumes);
    }

    public function test_a_vm_with_the_servers_name_but_another_servers_notes_is_not_its_own()
    {
        $config = ['name' => $this->server->vmName(), 'description' => 'Managed by Proxmotion. Server '.Str::uuid()];

        $this->assertFalse(CreateServerPipeline::isOwnedConfig($config, $this->server));
        $this->assertFalse(CreateServerPipeline::isOwnedConfig(['name' => $this->server->vmName(), 'template' => 1], $this->server));
        // Its name alone never makes a VM the server's: another VM may carry the same hostname.
        $this->assertFalse(CreateServerPipeline::isOwnedConfig(['name' => $this->server->vmName()], $this->server));
        $this->assertTrue(CreateServerPipeline::isOwnedConfig(['name' => 'anything', 'description' => "Managed by Proxmotion. Server {$this->server->uuid}"], $this->server));
    }

    public function test_a_vm_made_by_hand_with_the_servers_name_is_never_touched()
    {
        $this->replaceTheVmByHand();
        $this->proxmox->vms[$this->server->vmid]['config']['name'] = $this->server->vmName();

        $task = app(ServerPower::class)->request($this->server, PowerAction::Stop, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);

        $terminate = app(TaskRunner::class)->start($this->server->refresh(), TaskType::Terminate, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Failed, $terminate->status);
        $this->assertArrayHasKey($this->server->vmid, $this->proxmox->vms, 'Not deleted for carrying the server\'s name.');
    }

    public function test_the_clone_names_its_server_in_its_notes_from_the_start()
    {
        $clone = collect($this->proxmox->writes)->first(fn (array $write) => str_ends_with($write['path'], '/clone'));

        $this->assertNotNull($clone);
        $this->assertStringContainsString("Server {$this->server->uuid}", (string) $clone['data']['description']);
    }

    public function test_an_administrators_note_mentioning_a_uuid_does_not_lock_the_server_out()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['description'] = 'Server '.Str::uuid().' was its predecessor';

        app(VmOwnership::class)->assertConfig($this->config(), $this->server);

        $this->addToAssertionCount(1);
    }

    public function test_a_new_server_is_not_cloned_while_another_node_holds_its_vmid()
    {
        Queue::fake([RunServerTask::class]);
        $server = app(ServerCreator::class)->create($this->order(['hostname' => 'web2.example.com']))->refresh();
        // Taken on Proxmox after the panel reserved it, by a VM on another node.
        $this->proxmox->addVm($server->vmid, 'someone-else', node: 'pve2');
        $this->proxmox->strictNode[] = $server->vmid;

        $job = new RunServerTask($server->tasks()->sole());
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $this->assertSame(TaskStatus::Failed, $server->tasks()->sole()->status);
        $this->assertSame('someone-else', $this->proxmox->vms[$server->vmid]['config']['name']);
        $this->assertSame('pve2', $this->proxmox->vms[$server->vmid]['node']);
    }

    public function test_adoption_refuses_a_vm_another_server_of_the_panel_owns()
    {
        $this->proxmox->addVm(160, 'copy-of-web1');
        $this->proxmox->vms[160]['config']['description'] = "Managed by Proxmotion. Server {$this->server->uuid}";
        $free = $this->ipv4Pool->addresses()->whereNull('server_id')->where('is_reserved', false)->orderBy('id')->take(1)->get();

        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('was made by Proxmotion for another server');

        app(AdoptServer::class)->adopt($this->cluster, 160, $this->package, NetworkModel::Bridged, $free->pluck('id')->all());
    }

    public function test_a_vm_without_a_network_interface_cannot_be_adopted()
    {
        $this->proxmox->addVm(160, 'no-nic');
        unset($this->proxmox->vms[160]['config']['net0']);

        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('has no network interface');

        app(AdoptServer::class)->adopt($this->cluster, 160, null, NetworkModel::Bridged, []);
    }

    public function test_a_server_without_a_recorded_mac_never_owns_a_vm_its_notes_do_not_name()
    {
        // Adopted before the check above, without net0: nothing tied the VM to the server.
        $this->server->forceFill(['mac_address' => null, 'origin' => ServerOrigin::Adopted])->save();
        $config = $this->config();
        $config['description'] = 'reused VMID';

        $this->expectException(ForeignVm::class);
        app(VmOwnership::class)->assertConfig($config, $this->server->refresh());
    }

    public function test_a_vm_adopted_with_notes_of_a_terminated_server_can_be_used()
    {
        // Adoption allows notes of a server that is gone; tasks must then accept them too.
        $this->proxmox->addVm(160, 'copy-of-web1');
        $this->proxmox->vms[160]['config']['description'] = "Managed by Proxmotion. Server {$this->server->uuid}";
        $this->server->forceFill(['status' => ServerStatus::Terminated])->save();
        $free = $this->ipv4Pool->addresses()->whereNull('server_id')->where('is_reserved', false)->orderBy('id')->take(1)->get();

        $adopted = app(AdoptServer::class)->adopt($this->cluster, 160, $this->package, NetworkModel::Bridged, $free->pluck('id')->all());
        $task = app(ServerPower::class)->request($adopted, PowerAction::Stop, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('stopped', $this->proxmox->vms[160]['status']);

        // Another MAC address under its VMID is still not its VM.
        $this->proxmox->vms[160]['config']['net0'] = 'virtio=BC:24:11:99:99:99,bridge=vmbr0';
        $this->expectException(ForeignVm::class);
        app(VmOwnership::class)->assertConfig($this->proxmox->vms[160]['config'], $adopted->refresh());
    }

    public function test_an_adopted_server_still_refuses_a_vm_a_living_server_owns()
    {
        $this->proxmox->addVm(160, 'copy-of-web1');
        $free = $this->ipv4Pool->addresses()->whereNull('server_id')->where('is_reserved', false)->orderBy('id')->take(1)->get();
        $adopted = app(AdoptServer::class)->adopt($this->cluster, 160, $this->package, NetworkModel::Bridged, $free->pluck('id')->all());

        $config = $this->proxmox->vms[160]['config'];
        $config['description'] = "Managed by Proxmotion. Server {$this->server->uuid}";

        $this->expectException(ForeignVm::class);
        app(VmOwnership::class)->assertConfig($config, $adopted);
    }

    public function test_foreign_vm_errors_say_what_happened()
    {
        $this->assertStringContainsString('left it alone', ForeignVm::refused(5)->getMessage());
    }
}
