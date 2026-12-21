<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Domain\Infrastructure\DriftDetector;
use App\Domain\Infrastructure\PermissionChecker;
use App\Domain\Migration\AdoptServer;
use App\Domain\Servers\ConsoleSessions;
use App\Domain\Servers\ConsoleUnavailable;
use App\Domain\Servers\ServerPower;
use App\Enums\DriftType;
use App\Enums\PowerAction;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\User;
use App\Provisioning\ServerCreator;
use App\Proxmox\Data\ClusterTask;
use App\Proxmox\Data\VmResource;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Outside the cluster's resource pool the panel sees and acts on nothing,
 * templates aside (docs/adr/0071).
 */
class PoolVisibilityTest extends TestCase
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

        // The rest of the datacenter: no pool, another pool, a template outside the pool.
        $this->proxmox->addVm(300, 'pbs', pool: null);
        $this->proxmox->addVm(301, 'someone-elses', pool: 'other');
        $this->proxmox->addTemplate(9100, pool: null);
        $this->proxmox->vms[9100]['config']['name'] = 'debian-13';
    }

    /** @return list<int> */
    private function listed(): array
    {
        $vmids = array_map(fn (VmResource $guest) => $guest->vmid, app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->guests());
        sort($vmids);

        return $vmids;
    }

    /** What the sync does with the guests it lists (ClusterSynchronizer). */
    private function detectDrift(): void
    {
        app(DriftDetector::class)->detect($this->cluster, app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->guests());
    }

    public function test_only_the_pools_guests_and_templates_are_listed()
    {
        $this->assertSame([$this->server->vmid, 9000, 9100], $this->listed());

        // Without a resource pool, the whole cluster is the pool.
        $this->cluster->forceFill(['resource_pool' => null])->save();
        $this->assertSame([$this->server->vmid, 300, 301, 9000, 9100], $this->listed());
    }

    public function test_tasks_of_guests_outside_the_pool_are_left_out()
    {
        $task = fn (string $type, ?int $vmid, int $start) => [
            'upid' => "UPID:pve1:00001234:0000ABCD:{$start}:{$type}:".($vmid ?? '').':root@pam:',
            'node' => 'pve1', 'type' => $type, 'id' => $vmid === null ? '' : (string) $vmid,
            'user' => 'root@pam', 'starttime' => $start, 'endtime' => $start + 5, 'status' => 'OK',
        ];
        $this->proxmox->clusterTasks = [
            $task('qmstart', $this->server->vmid, 100),
            $task('vzdump', 300, 101),
            $task('qmstop', 301, 102),
            $task('qmclone', 9100, 103),
            $task('aptupdate', null, 104),
        ];

        $tasks = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->tasks();

        $this->assertSame(['qmstart', 'qmclone', 'aptupdate'], array_map(fn (ClusterTask $task) => $task->type, $tasks));
    }

    public function test_vms_outside_the_pool_are_not_drift_or_candidates()
    {
        $this->detectDrift();

        $this->assertFalse(ServerDrift::query()->whereIn('vmid', [300, 301])->exists());
        $this->assertSame([], app(AdoptServer::class)->candidates($this->cluster));
    }

    public function test_a_server_whose_vm_left_the_pool_is_never_acted_on()
    {
        $this->proxmox->vms[$this->server->vmid]['pool'] = null;
        $writes = count($this->proxmox->writes);

        $task = app(ServerPower::class)->request($this->server, PowerAction::Stop, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('is not in the resource pool proxmotion', (string) $task->error);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
        $this->assertCount($writes, $this->proxmox->writes, 'Nothing may be written to a VM outside the pool.');

        try {
            app(ConsoleSessions::class)->open($this->server->refresh(), $this->admin);
            $this->fail('The console of a VM outside the pool must not open.');
        } catch (ConsoleUnavailable) {
            $this->addToAssertionCount(1);
        }

        // The sync reports it missing, never as someone else's VM to adopt.
        $this->detectDrift();
        $this->assertTrue(ServerDrift::query()->where('server_id', $this->server->id)->where('type', DriftType::MissingVm)->whereNull('resolved_at')->exists());

        // Put back into the pool on Proxmox, it is the panel's again.
        $this->proxmox->vms[$this->server->vmid]['pool'] = 'proxmotion';
        $task = app(ServerPower::class)->request($this->server->refresh(), PowerAction::Stop, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame('stopped', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_the_permission_check_flags_vm_rights_outside_the_pool()
    {
        $vmPrivileges = ['VM.Audit', 'VM.Allocate', 'VM.Clone', 'VM.PowerMgmt', 'VM.Console', 'VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.Disk',
            'VM.Config.Network', 'VM.Config.Cloudinit', 'VM.Config.Options', 'VM.Migrate', 'VM.Snapshot', 'VM.Snapshot.Rollback', 'VM.Backup',
            'VM.GuestAgent.Unrestricted'];
        $this->proxmox->permissions = [
            // What the old guide gave: PVEAuditor on / reaches every guest.
            '/' => ['Sys.Audit', 'Datastore.Audit', 'VM.Audit', 'SDN.Audit', 'Pool.Audit'],
            '/vms' => ['VM.Audit'],
            '/pool/proxmotion' => [...$vmPrivileges, 'Pool.Allocate', 'Pool.Audit'],
            '/storage' => ['Datastore.AllocateSpace', 'Datastore.Audit', 'Datastore.Allocate'],
            '/sdn/zones/localnetwork' => ['SDN.Use'],
            '/vms/9000' => ['VM.Audit', 'VM.Clone'],
        ];

        $results = collect(app(PermissionChecker::class)->check($this->cluster))->keyBy('path');

        $this->assertSame([], $results['/']['missing']);
        $this->assertSame(['VM.Audit'], $results['/vms']['excess']);
        $this->assertSame(['Datastore.Allocate'], $results['/storage']['excess']);
        $this->assertSame([], $results['/pool/proxmotion']['missing']);
        $this->assertSame([], $results['/vms/9000']['missing']);

        // The ACLs of docs/adr/0071 §3: nothing on /vms, the template readable and clonable.
        $this->proxmox->permissions['/'] = ['Sys.Audit', 'Datastore.Audit', 'SDN.Audit'];
        $this->proxmox->permissions['/vms'] = [];
        $this->proxmox->permissions['/storage'] = ['Datastore.AllocateSpace', 'Datastore.Audit'];
        $this->proxmox->permissions['/vms/9000'] = ['VM.Clone'];

        $results = collect(app(PermissionChecker::class)->check($this->cluster))->keyBy('path');

        foreach ($results as $path => $result) {
            $this->assertSame([], $result['excess'], $path);
        }
        // A template must be readable too (its disks, the sync).
        $this->assertSame(['VM.Audit'], $results['/vms/9000']['missing']);
    }
}
