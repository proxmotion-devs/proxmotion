<?php

namespace Tests\Feature\Servers;

use App\Domain\Infrastructure\PermissionChecker;
use App\Domain\Networking\GenerateIpAddresses;
use App\Domain\Servers\MoveOptions;
use App\Enums\AppInstallationStatus;
use App\Enums\ClusterType;
use App\Enums\GuestType;
use App\Enums\NetworkModel;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Enums\WebhookEvent;
use App\Jobs\RunServerTask;
use App\Jobs\StopMoveMigration;
use App\Models\AppInstallation;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Moves\MoveTarget;
use App\Provisioning\Moves\ServerMover;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\ServerCreator;
use App\Provisioning\TaskFailer;
use App\Provisioning\TaskPlan;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Moving servers (docs/adr/0037): to another node of the cluster with
 * Proxmox's migrate, to another cluster of the location with remote_migrate
 * and the target's incoming move token, and to another location with new
 * addresses; refusals, failures and finishing a move whose VM already moved.
 */
class ServerMoveTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private FakeProxmoxCluster $other;

    private User $admin;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000);
        $this->proxmox->nodes = ['pve1', 'pve2'];
        $this->other = new FakeProxmoxCluster;
        $this->other->nodes = ['pveb1'];
        $this->other->hostNodes = ['pve-b.example.com' => 'pveb1'];
        FakeProxmoxCluster::installAll(['pve1.example.com' => $this->proxmox, 'pve-b.example.com' => $this->other]);

        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->addNode('pve2');
    }

    private function move(MoveTarget $target): ServerMove
    {
        return app(ServerMover::class)->request($this->server, $target, $this->admin, '127.0.0.1')->refresh();
    }

    private function assertRefused(MoveTarget $target, string $reason): void
    {
        try {
            $this->move($target);
            $this->fail('The move was not refused.');
        } catch (ProvisioningException $e) {
            $this->assertSame($reason, $e->getMessage());
        }

        $this->assertSame(0, ServerMove::query()->count());
    }

    /**
     * A second cluster in the given location, receiving moves through its
     * incoming token, with node pveb1 answering at pve-b.example.com.
     */
    private function otherCluster(?Location $location = null, bool $incoming = true): Node
    {
        $cluster = Cluster::factory()->for($location ?? $this->location)->create([
            'hosts' => ['pve-b.example.com'],
            'resource_pool' => 'proxmotion',
        ]);
        $cluster->forceFill([
            'type' => ClusterType::Cluster,
            'incoming_token_id' => $incoming ? 'incoming@pve!moves' : null,
            'incoming_token_secret' => $incoming ? 'incoming-secret-value' : null,
            'firewall_enabled' => true,
            'firewall_ebtables' => true,
        ])->save();

        $node = Node::factory()->for($cluster)->create(['name' => 'pveb1', 'cpu_cores' => 16, 'memory_bytes' => 64 * 1024 ** 3]);
        $node->forceFill(['address' => '192.0.2.21', 'api_host' => 'pve-b.example.com'])->save();
        $node->storages()->forceCreate([
            'name' => 'thin', 'type' => 'lvmthin', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 500 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        $node->bridges()->forceCreate(['name' => 'vmbr0', 'is_active' => true]);

        return $node;
    }

    public function test_a_server_moves_live_to_another_node_of_its_cluster()
    {
        $vmid = $this->server->vmid;
        $address = $this->server->ipAddresses()->sole()->address;
        $pve2 = Node::query()->where('name', 'pve2')->sole();

        $move = $this->move(new MoveTarget(node: $pve2));

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(ServerMoveKind::Node, $move->kind);
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
        $this->assertTrue($move->was_running);

        $migration = collect($this->proxmox->writes)->firstWhere('path', "/nodes/pve1/qemu/{$vmid}/migrate");
        $this->assertSame(['target' => 'pve2', 'online' => '1', 'with-local-disks' => '1', 'targetstorage' => 'local-lvm'], $migration['data']);
        $this->assertSame('pve2', $this->proxmox->vms[$vmid]['node']);

        $server = $this->server->refresh();
        $this->assertSame($pve2->id, $server->node_id);
        $this->assertSame($pve2->storages()->sole()->id, $server->storage_id);
        $this->assertSame($vmid, $server->vmid);
        $this->assertSame($address, $server->ipAddresses()->sole()->address);
        $this->assertSame(['check', 'migrate', 'record', 'verify'], array_column($task->steps, 'key'));
        $this->assertSame(['check', 'migrate', 'record', 'verify'], app(TaskPlan::class)->steps($task));
        // The firewall file is cluster-wide: nothing to rewrite.
        $this->assertSame([], $this->proxmox->remoteMigrations);

        $this->assertSame(1, AuditLog::query()->where('action', 'server.move_started')->where('user_id', $this->admin->id)->count());
        $this->assertSame(['hostname', 'kind', 'from', 'to', 'new_addresses'], array_keys(AuditLog::query()->where('action', 'server.moved')->sole()->properties));
        $this->assertSame(WebhookEvent::ServerMoved, WebhookEvent::forTask(TaskType::Move, true));
    }

    public function test_a_move_task_is_due_for_redispatch_once_it_is_committed()
    {
        Queue::fake([RunServerTask::class]);
        $pve2 = Node::query()->where('name', 'pve2')->sole();

        $task = $this->move(new MoveTarget(node: $pve2))->tasks()->sole();

        // A dispatch lost after the commit is published again by tasks:redispatch.
        $this->assertSame(TaskStatus::Queued, $task->status);
        $this->assertNotNull($task->dispatch_due_at);
        Queue::assertPushed(RunServerTask::class, 1);
        $task->forceFill(['dispatch_due_at' => now()->subMinutes(2)])->save();
        $this->artisan('tasks:redispatch')->assertSuccessful();
        Queue::assertPushed(RunServerTask::class, 2);
    }

    public function test_a_failed_migration_leaves_the_server_where_it_was()
    {
        $this->proxmox->failMigration = 'migration aborted';
        $pve1 = $this->server->node_id;

        $move = $this->move(new MoveTarget(node: Node::query()->where('name', 'pve2')->sole()));

        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertStringContainsString('migration aborted', (string) $move->error);
        $this->assertFalse($move->canFinish());
        $this->assertSame(TaskStatus::Failed, $move->tasks()->sole()->status);
        $this->assertSame($pve1, $this->server->refresh()->node_id);
        $this->assertSame('pve1', $this->proxmox->vms[$this->server->vmid]['node']);
        $this->assertSame(1, AuditLog::query()->where('action', 'server.move_failed')->count());
    }

    public function test_moves_are_refused_when_they_cannot_work()
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();

        $this->assertRefused(new MoveTarget(node: $this->server->node), 'The server is already on this node.');

        $pve2->bridges()->update(['is_active' => false]);
        $this->assertRefused(new MoveTarget(node: $pve2), 'The chosen node does not have the bridge :bridge.');
        $pve2->bridges()->update(['is_active' => true]);

        $this->server->node->bridges()->update(['is_vlan_aware' => true]);
        $this->assertRefused(new MoveTarget(node: $pve2), 'The bridge :bridge is VLAN aware on the current node but not on the chosen one. Make both the same in Proxmox first.');
        $this->server->node->bridges()->update(['is_vlan_aware' => false]);

        $pve2->forceFill(['max_servers' => 0])->save();
        $this->assertRefused(new MoveTarget(node: $pve2), 'The chosen node does not have enough free CPU, memory or server slots for this server.');
        $pve2->forceFill(['max_servers' => null])->save();

        $this->proxmox->vms[$this->server->vmid]['config']['parent'] = 'before-upgrade';
        $this->assertRefused(new MoveTarget(node: $pve2), 'The VM has snapshots: delete them before moving the server.');
        unset($this->proxmox->vms[$this->server->vmid]['config']['parent']);

        // A linked clone's disk names the template's base image, which only its node has.
        $this->proxmox->vms[$this->server->vmid]['config']['scsi0'] = "local-lvm:base-9000-disk-0/vm-{$this->server->vmid}-disk-0,size=40960M";
        $this->assertRefused(new MoveTarget(node: $pve2), 'The server is a linked clone on local storage and cannot be moved to another node yet.');
    }

    public function test_a_secondary_linked_disk_on_directory_storage_refuses_migration(): void
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $this->proxmox->vms[$this->server->vmid]['config']['scsi1'] = "local:9000/base-9000-disk-1.qcow2/{$this->server->vmid}/vm-{$this->server->vmid}-disk-1.qcow2,size=1024M";

        $this->assertRefused(new MoveTarget(node: $pve2), 'The server is a linked clone on local storage and cannot be moved to another node yet.');
    }

    public function test_a_removed_target_node_is_rejected_by_move_validation(): void
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $pve2->delete();

        $this->actingAs($this->admin)->post(route('admin.servers.move', $this->server), [
            'target' => 'node', 'node' => $pve2->uuid,
        ])->assertSessionHasErrors('node');
    }

    public function test_a_container_is_refused_before_proxmox_is_asked()
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $this->server->forceFill(['guest_type' => GuestType::Lxc])->save();

        $this->assertSame('Only KVM servers can be moved.', ServerMover::serverRefusal($this->server));
        $this->assertRefused(new MoveTarget(node: $pve2), 'Only KVM servers can be moved.');
        $this->assertSame(0, ServerMove::query()->count());
    }

    public function test_disks_go_only_to_a_storage_proxmox_can_copy_them_to()
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $pve2->storages()->forceCreate([
            'name' => 'tank', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        // Chosen by hand: refused (a migration copies the cloud-init drive offline, lvmthin to zfspool fails).
        $this->assertRefused(new MoveTarget(node: $pve2, storage: 'tank'), 'Proxmox cannot copy the disks from :source (:source_type) to :storage (:type): choose a storage of the same type (LVM-thin and file storages also copy into each other).');

        // Automatic: the LVM-thin storage, though the ZFS one has more room; the dialog lists only that one.
        $this->assertSame(['local-lvm'], collect(app(MoveOptions::class)->for($this->server)['nodes'])->firstWhere('label', 'pve2 ('.$pve2->cluster->name.')')['storages']->pluck('name')->all());

        $pve2->storages()->where('name', 'local-lvm')->delete();
        $this->assertRefused(new MoveTarget(node: $pve2), 'The node has no storage Proxmox can copy the disk on :storage (:type) to: it copies disks only to a storage of the same type, or between LVM-thin and file storages.');
        $this->assertNotNull(collect(app(MoveOptions::class)->for($this->server)['nodes'])->firstWhere('label', 'pve2 ('.$pve2->cluster->name.')')['refusal']);
    }

    public function test_a_disk_on_shared_storage_the_node_has_too_stays_where_it_is()
    {
        $pve1 = $this->server->node;
        $pve2 = Node::query()->where('name', 'pve2')->sole();

        foreach ([$pve1, $pve2] as $node) {
            $node->storages()->forceCreate([
                'name' => 'nfs', 'type' => 'nfs', 'content' => ['images'], 'is_shared' => true,
                'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
            ]);
            $node->storages()->forceCreate([
                'name' => 'files', 'type' => 'dir', 'content' => ['images'], 'is_shared' => false,
                'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
            ]);
        }

        $this->server->forceFill(['storage_id' => $pve1->storages()->where('name', 'nfs')->value('id')])->save();
        $this->server->refresh();

        // Proxmox's migrate copies local disks only: the dialog offers just the shared storage, and another is refused.
        $this->assertSame(['nfs'], collect(app(MoveOptions::class)->for($this->server)['nodes'])->firstWhere('label', 'pve2 ('.$pve2->cluster->name.')')['storages']->pluck('name')->all());
        $this->assertRefused(new MoveTarget(node: $pve2, storage: 'files'), 'The disk stays on the shared storage :storage, which the chosen node has too: within a cluster Proxmox moves only disks on local storage.');

        $move = $this->move(new MoveTarget(node: $pve2));
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
        $this->assertSame('nfs', $this->server->refresh()->storage?->name);
    }

    public function test_a_vm_managed_by_proxmox_ha_is_not_moved()
    {
        // Proxmox hands such a migration to the HA manager and ends the task at once (PVE 9.3.1).
        $this->proxmox->stats[(int) $this->server->vmid]['ha'] = ['managed' => 1, 'state' => 'started'];

        $this->assertRefused(new MoveTarget(node: Node::query()->where('name', 'pve2')->sole()), 'Proxmox HA manages this VM and would move it on its own, ignoring the chosen storage: remove it from HA before moving the server.');
    }

    public function test_a_qcow2_disk_goes_to_lvm_thin_only_live()
    {
        $pve1 = $this->server->node;
        $files = $pve1->storages()->forceCreate([
            'name' => 'files', 'type' => 'dir', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        $this->server->forceFill(['storage_id' => $files->id])->save();
        $this->server->refresh();
        $vmid = (int) $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "files:{$vmid}/vm-{$vmid}-disk-0.qcow2,discard=on,size=30G";
        $this->proxmox->vms[$vmid]['status'] = 'stopped';
        $pve2 = Node::query()->where('name', 'pve2')->sole();

        // PVE 9.3.1: "unsupported format 'qcow2' for storage type lvmthin" offline; a live migration converts it.
        $this->assertRefused(new MoveTarget(node: $pve2, storage: 'local-lvm'), 'The server has a :format disk image, which Proxmox copies offline only to file storages: choose a file storage, or move the running server within its location so its disks are copied live.');

        $this->proxmox->vms[$vmid]['status'] = 'running';
        $move = $this->move(new MoveTarget(node: $pve2, storage: 'local-lvm'));
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
    }

    public function test_a_running_app_script_or_routed_addresses_hold_a_move_back()
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $installation = AppInstallation::factory()->for($this->server)->create(['status' => AppInstallationStatus::Installing]);

        $this->assertRefused(new MoveTarget(node: $pve2), 'An app script is running on this server: wait until it has finished.');
        $installation->forceFill(['status' => AppInstallationStatus::Installed])->save();

        $this->ipv4Pool->forceFill(['network_model' => NetworkModel::Routed])->save();
        $this->assertRefused(new MoveTarget(node: $pve2), 'Confirm that the provider routes the addresses of this server to the new node.');

        $move = $this->move(new MoveTarget(node: $pve2, routedConfirmed: true));
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
    }

    public function test_cross_cluster_move_reuses_a_terminated_target_vmid(): void
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $target = $this->otherCluster();
        $vmid = $this->server->vmid;
        $old = Server::factory()->for($target)->status(ServerStatus::Terminated)->create(['vmid' => $vmid]);

        $move = $this->move(new MoveTarget(node: $target));

        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
        $this->assertSame($vmid, $move->target_vmid);
        $this->assertSame($target->cluster_id, $this->server->refresh()->cluster_id);
        $this->assertSame($vmid, $this->server->vmid);
        $this->assertSame(ServerStatus::Terminated, $old->refresh()->status);
        $this->assertSame($vmid, $old->vmid);
    }

    public function test_a_server_moves_to_another_cluster_of_its_location()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $vmid = $this->server->vmid;
        $address = $this->server->ipAddresses()->sole()->address;
        $mac = $this->server->mac_address;

        $move = $this->move(new MoveTarget(node: $pveb1));

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(ServerMoveKind::Cluster, $move->kind);
        $this->assertSame($vmid, $move->target_vmid, 'The VMID stays when it is free on the target.');

        $request = $this->proxmox->remoteMigrations[0];
        $this->assertSame('apitoken=PVEAPIToken=incoming@pve!moves=incoming-secret-value,host=pve-b.example.com,port=8006', $request['target-endpoint']);
        $this->assertSame(['vmid', 'target-endpoint', 'target-vmid', 'target-storage', 'target-bridge', 'online', 'delete'], array_keys($request));
        $this->assertSame(['thin', 'vmbr0', '1', '1'], [$request['target-storage'], $request['target-bridge'], $request['online'], $request['delete']]);

        // The source copy is gone; the moved VM is in the target's pool, running, with its MAC and addresses.
        $this->assertArrayNotHasKey($vmid, $this->proxmox->vms);
        $vm = $this->other->vms[$vmid];
        $this->assertSame(['pveb1', 'proxmotion', 'running'], [$vm['node'], $vm['pool'], $vm['status']]);
        $this->assertStringContainsString(strtoupper((string) $mac), strtoupper((string) $vm['config']['net0']));
        $this->assertSame([$address], self::withoutLinkLocal($vm['ipset']));
        $this->assertContains('PUT /pools/proxmotion', $this->other->writePaths());
        // The copied firewall is written again on the target.
        $this->assertContains("PUT /nodes/pveb1/qemu/{$vmid}/firewall/options", $this->other->writePaths());
        $this->assertSame('1', (string) $vm['firewall']['ipfilter']);

        $server = $this->server->refresh();
        $this->assertSame([$pveb1->cluster_id, $pveb1->id, $vmid, $this->location->id], [$server->cluster_id, $server->node_id, $server->vmid, $server->location_id]);
        $this->assertSame($address, $server->ipAddresses()->sole()->address);
        $this->assertSame(['check', 'migrate', 'record', 'adopt', 'firewall', 'verify'], array_column($task->steps, 'key'));
    }

    public function test_a_saved_root_ca_fingerprint_lets_servers_move_to_any_node_of_the_cluster()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        [$ca, $caKey] = self::certificate('Proxmox Virtual Environment');
        [$node] = self::certificate('pveb1.example.com', $ca, $caKey);
        $this->other->certificates['pveb1'] = [
            ['filename' => 'pve-root-ca.pem', 'pem' => $ca],
            ['filename' => 'pve-ssl.pem', 'pem' => $node],
        ];
        $pveb1->cluster->forceFill(['tls_fingerprint' => self::fingerprint($ca)])->save();

        $task = $this->move(new MoveTarget(node: $pveb1))->tasks()->sole();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        // The source checks the certificate the node presents, not the CA's.
        $this->assertStringEndsWith(',fingerprint='.self::fingerprint($node), $this->proxmox->remoteMigrations[0]['target-endpoint']);
    }

    public function test_a_fingerprint_that_fits_neither_the_node_nor_its_ca_fails_the_move_before_anything_changes()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        [$ca, $caKey] = self::certificate('Proxmox Virtual Environment');
        [$node] = self::certificate('pveb1.example.com', $ca, $caKey);
        [$other] = self::certificate('pveb2.example.com', $ca, $caKey);
        // A CA that did not sign the node's certificate is refused too.
        [$forged] = self::certificate('Proxmox Virtual Environment');
        $this->other->certificates['pveb1'] = [
            ['filename' => 'pve-root-ca.pem', 'pem' => $forged],
            ['filename' => 'pve-ssl.pem', 'pem' => $node],
        ];

        foreach ([self::fingerprint($other), self::fingerprint($forged)] as $saved) {
            $pveb1->cluster->forceFill(['tls_fingerprint' => $saved])->save();
            $move = $this->move(new MoveTarget(node: $pveb1));
            $task = $move->tasks()->sole();

            $this->assertSame(TaskStatus::Failed, $task->status);
            $this->assertStringContainsString('pve-root-ca.pem', (string) $task->error);
            $this->assertSame([], $this->proxmox->remoteMigrations, 'Nothing was copied.');
            $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status'], 'The server keeps running where it was.');
        }
    }

    public function test_the_fingerprint_of_the_node_itself_is_still_accepted()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        [$node] = self::certificate('pveb1.example.com');
        $this->other->certificates['pveb1'] = [['filename' => 'pve-ssl.pem', 'pem' => $node]];
        $pveb1->cluster->forceFill(['tls_fingerprint' => strtolower(self::fingerprint($node))])->save();

        $task = $this->move(new MoveTarget(node: $pveb1))->tasks()->sole();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertStringEndsWith(',fingerprint='.self::fingerprint($node), $this->proxmox->remoteMigrations[0]['target-endpoint']);
    }

    /**
     * A self-signed certificate, or one signed by $issuer.
     *
     * @return array{string, \OpenSSLAsymmetricKey}
     */
    private static function certificate(string $commonName, ?string $issuer = null, ?\OpenSSLAsymmetricKey $issuerKey = null): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key instanceof \OpenSSLAsymmetricKey);
        $request = openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);
        assert($request !== false && ! is_bool($request));
        $certificate = openssl_csr_sign($request, $issuer, $issuerKey ?? $key, 30, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        assert($certificate !== false);
        openssl_x509_export($certificate, $pem);

        return [$pem, $key];
    }

    private static function fingerprint(string $pem): string
    {
        return implode(':', str_split(strtoupper((string) openssl_x509_fingerprint($pem, 'sha256')), 2));
    }

    public function test_a_taken_vmid_on_the_target_gives_the_server_a_new_one()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $this->other->addVm($this->server->vmid, 'somebody-else', 'pveb1');

        $move = $this->move(new MoveTarget(node: $pveb1));

        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);
        $this->assertNotSame($this->server->vmid, $move->target_vmid);
        $this->assertSame($move->target_vmid, $this->server->refresh()->vmid);
        $this->assertSame('somebody-else', $this->other->vms[$move->source_vmid]['config']['name']);
    }

    public function test_a_target_vmid_of_a_live_server_not_yet_on_proxmox_is_skipped()
    {
        // A server being created on the target holds its VMID before Proxmox lists it.
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $vmid = $this->server->vmid;
        $pending = Server::factory()->for($pveb1)->status(ServerStatus::Pending)->create(['vmid' => $vmid]);

        $move = $this->move(new MoveTarget(node: $pveb1));

        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);
        $this->assertNotSame($vmid, $move->target_vmid);
        $this->assertSame($vmid, $pending->refresh()->vmid);
        $this->assertArrayNotHasKey($vmid, $this->other->vms);
    }

    public function test_a_target_vmid_taken_after_the_move_was_reserved_stops_it_before_the_copy()
    {
        // Somebody creates a VM with the held VMID on the target between the request and the copy.
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        Queue::fake([RunServerTask::class]);

        $move = $this->move(new MoveTarget(node: $pveb1));
        $this->other->addVm($move->target_vmid, 'made-by-hand', 'pveb1');
        $this->work(0);

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame("VMID {$move->target_vmid} is no longer free on the target cluster. Start the move again.", $task->error);
        $this->assertSame(ServerMoveStatus::Failed, $move->refresh()->status);
        $this->assertSame([], $this->proxmox->remoteMigrations);
        $this->assertSame('made-by-hand', $this->other->vms[$move->target_vmid]['config']['name']);
        $this->assertNotNull($this->proxmox->vms[$this->server->vmid] ?? null, 'The source VM stays.');
        $this->assertSame($this->cluster->id, $this->server->refresh()->cluster_id);
        $this->assertSame([], ServerMove::heldVmids($pveb1->cluster));
    }

    public function test_the_incoming_token_needs_the_vm_config_privileges_on_vms()
    {
        // A real move with only VM.Allocate on /vms was refused after the copy (PVE 9.3.1, 2026-12-06).
        $cluster = $this->otherCluster()->cluster;
        $this->other->permissions['/vms'] = ['VM.Allocate'];

        $vms = collect(app(PermissionChecker::class)->checkIncoming($cluster))->firstWhere('path', '/vms');

        $this->assertSame(['VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.HWType', 'VM.Config.Options', 'VM.Config.Disk', 'VM.Config.CDROM', 'VM.Config.Network', 'VM.Config.Cloudinit'], $vms['missing']);

        $this->other->permissions['/vms'] = ['VM.Allocate', 'VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.HWType', 'VM.Config.Options', 'VM.Config.Disk', 'VM.Config.CDROM', 'VM.Config.Network', 'VM.Config.Cloudinit', 'VM.PowerMgmt'];

        $vms = collect(app(PermissionChecker::class)->checkIncoming($cluster))->firstWhere('path', '/vms');

        $this->assertSame([], $vms['missing']);
        $this->assertSame(['VM.PowerMgmt'], $vms['excess']);
    }

    public function test_moves_to_other_clusters_need_the_switch_and_an_incoming_token()
    {
        $pveb1 = $this->otherCluster(incoming: false);

        $this->assertRefused(new MoveTarget(node: $pveb1), 'Moving servers to another cluster is turned off (Panel settings).');

        config(['proxmotion.moves.cross_cluster' => true]);
        $this->assertRefused(new MoveTarget(node: $pveb1), 'The target cluster has no incoming move token, so servers cannot be moved into it.');
    }

    public function test_a_later_step_that_fails_after_the_vm_moved_can_be_finished()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $this->other->refusePool = 'Permission check failed (/pool/proxmotion, Pool.Allocate)';

        $move = $this->move(new MoveTarget(node: $pveb1));

        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertTrue($move->canFinish());
        // Recorded where Proxmox put it.
        $this->assertSame($pveb1->id, $this->server->refresh()->node_id);

        // Put into the pool by hand: finished although the incoming token still may not add it.
        $this->other->vms[$move->target_vmid]['pool'] = 'proxmotion';
        app(ServerMover::class)->finish($move, $this->admin, '127.0.0.1');

        $move->refresh();
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);
        $this->assertCount(1, $this->proxmox->remoteMigrations, 'Proxmox moves the VM only once.');
        $this->assertSame('proxmotion', $this->other->vms[$move->target_vmid]['pool']);
        $this->assertSame(1, AuditLog::query()->where('action', 'server.move_resumed')->count());
    }

    public function test_finishing_a_move_checks_the_vm_on_the_target_not_the_reused_source_vmid()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $source = ['cluster_id' => $this->server->cluster_id, 'node_id' => $this->server->node_id, 'vmid' => $this->server->vmid, 'storage_id' => $this->server->storage_id];
        $move = $this->move(new MoveTarget(node: $pveb1));
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);

        // Stopped between the migration and its record: the VM is on the target, the panel
        // still names the source, and another server's VM took the source VMID since.
        $move->forceFill(['status' => ServerMoveStatus::Failed, 'recorded_at' => null, 'finished_at' => now()])->save();
        $this->server->refresh()->forceFill($source)->save();
        $this->proxmox->addVm($move->source_vmid, 'somebody-else');
        $this->proxmox->vms[$move->source_vmid]['config']['description'] = 'Managed by Proxmotion. Server '.Str::uuid();

        app(ServerMover::class)->finish($move, $this->admin, '127.0.0.1');

        $this->assertSame(ServerMoveStatus::Succeeded, $move->refresh()->status, (string) $move->error);
        $this->assertSame($pveb1->id, $this->server->refresh()->node_id);
        $this->assertSame('running', $this->proxmox->vms[$move->source_vmid]['status']);
        $this->assertSame('somebody-else', $this->proxmox->vms[$move->source_vmid]['config']['name']);
    }

    public function test_an_adopted_server_without_managed_addresses_can_move_locations(): void
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $this->server->ipAddresses()->update(['server_id' => null, 'is_primary' => false]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        $target = $this->otherCluster($fra);
        Queue::fake([RunServerTask::class]);

        $move = $this->move(new MoveTarget(node: $target));

        $this->assertSame($target->id, $move->target_node_id);
        $this->assertSame(0, $move->reservedAddresses()->count());
    }

    public function test_a_server_moves_to_another_location_with_new_addresses()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        $pool = IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1', 'nameservers' => ['192.0.2.54']]);
        app(GenerateIpAddresses::class)->handle($pool);
        $pvec1 = $this->otherCluster($fra);
        $old = $this->server->ipAddresses()->sole();
        $old->forceFill(['ptr' => 'web1.example.com'])->save();
        $vmid = $this->server->vmid;
        $ipconfig = $this->proxmox->vms[$vmid]['config']['ipconfig0'];

        $move = $this->move(new MoveTarget(node: $pvec1));

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(ServerMoveKind::Location, $move->kind);
        $this->assertContains("POST /nodes/pve1/qemu/{$vmid}/status/shutdown", $this->proxmox->writePaths());
        $this->assertArrayNotHasKey('online', $this->proxmox->remoteMigrations[0], 'A move to another location copies a stopped VM.');

        $server = $this->server->refresh();
        $new = $server->ipAddresses()->sole();
        $this->assertSame($fra->id, $server->location_id);
        $this->assertStringStartsWith('198.51.100.', $new->address);
        $this->assertTrue($new->is_primary);
        $this->assertSame('web1.example.com', $new->ptr);
        $this->assertNull($old->refresh()->server_id);
        $this->assertNull($old->ptr);
        $this->assertSame(0, IpAddress::query()->whereNotNull('server_move_id')->count());

        $vm = $this->other->vms[$vmid];
        $this->assertSame('running', $vm['status']);
        $this->assertSame([$new->address], self::withoutLinkLocal($vm['ipset']));
        $this->assertSame('192.0.2.54', $vm['config']['nameserver']);
        $this->assertSame($ipconfig, $vm['config']['ipconfig0'], 'ipconfig0 never changes (docs/adr/0011).');
        $this->assertStringContainsString($new->address, (string) $vm['config']['description']);
        $inputs = (string) ($this->other->guestFiles[$vmid]['/etc/proxmotion/addresses.json'] ?? '');
        $this->assertStringContainsString($new->address, $inputs);
        $this->assertSame(['check', 'shutdown', 'migrate', 'record', 'adopt', 'configure_network', 'firewall', 'start', 'wait_agent', 'guest_addresses', 'verify'], array_column($task->steps, 'key'));
    }

    public function test_a_new_address_with_its_own_mac_becomes_the_servers_mac()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        $pool = IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']);
        app(GenerateIpAddresses::class)->handle($pool);
        // Failover addresses with a provider-issued virtual MAC each.
        $pool->addresses()->get()->each(fn (IpAddress $address, int $i) => $address->forceFill(['mac_address' => sprintf('02:00:00:00:00:%02x', $i + 16)])->save());
        $pvec1 = $this->otherCluster($fra);
        $vmid = $this->server->vmid;

        $move = $this->move(new MoveTarget(node: $pvec1));

        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);
        $mac = (string) $this->server->refresh()->ipAddresses()->sole()->mac_address;
        $this->assertSame($mac, $this->server->mac_address);
        $this->assertStringContainsString("virtio={$mac}", strtolower((string) $this->other->vms[$vmid]['config']['net0']));
        $this->assertContains(NetworkConfig::linkLocalAddress($mac), $this->other->vms[$vmid]['ipset']);
    }

    public function test_a_failed_move_to_another_location_starts_the_server_again_and_frees_the_new_addresses()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        app(GenerateIpAddresses::class)->handle(IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']));
        $pvec1 = $this->otherCluster($fra);
        $this->proxmox->failMigration = 'disk import failed';
        $address = $this->server->ipAddresses()->sole()->address;

        $move = $this->move(new MoveTarget(node: $pvec1));

        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
        $this->assertSame(0, IpAddress::query()->whereNotNull('server_move_id')->count());
        $this->assertSame($address, $this->server->refresh()->ipAddresses()->sole()->address);
        $this->assertSame($this->location->id, $this->server->location_id);
    }

    public function test_a_target_vmid_taken_while_the_server_shuts_down_starts_it_again()
    {
        // Seen on PVE 9.3.1 (2026-12-23): the copy was refused and the server stayed off.
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        app(GenerateIpAddresses::class)->handle(IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']));
        $pvec1 = $this->otherCluster($fra);
        $this->proxmox->runningPolls['qmshutdown'] = 1;
        Queue::fake([RunServerTask::class]);

        $move = $this->move(new MoveTarget(node: $pvec1));
        $this->work(0);
        $task = $move->tasks()->sole();
        $this->assertSame('shutdown', $task->stage);

        $this->other->addVm($move->target_vmid, 'made-by-hand', 'pvec1');
        $this->workAll($task, 1);

        $this->assertSame("VMID {$move->target_vmid} is no longer free on the target cluster. Start the move again.", $task->refresh()->error);
        $this->assertSame(ServerMoveStatus::Failed, $move->refresh()->status);
        $this->assertSame([], $this->proxmox->remoteMigrations);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status'], 'The server it shut down is started again.');
        $this->assertSame('made-by-hand', $this->other->vms[$move->target_vmid]['config']['name']);
    }

    public function test_the_server_page_offers_moves_and_asks_for_the_hostname_to_leave_the_cluster()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();

        $this->actingAs($this->admin)->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('moveOptions.refusal', null)
                ->where('moveOptions.cross_cluster', true)
                ->where('moveOptions.location', $this->location->uuid)
                ->where('moveOptions.cluster', $this->cluster->uuid)
                ->where('moveOptions.nodes', fn ($nodes) => collect($nodes)->pluck('label')->sort()->values()->all() === ['pve2 ('.$this->cluster->name.')', 'pveb1 ('.$pveb1->cluster->name.')'])
                ->has('moveOptions.moves', 0));

        $this->actingAs($this->admin)->from(route('admin.servers.show', $this->server))
            ->post(route('admin.servers.move', $this->server), ['target' => 'node', 'node' => $pveb1->uuid, 'confirm_hostname' => 'wrong.example.com'])
            ->assertSessionHasErrors('confirm_hostname');

        $this->actingAs($this->admin)->from(route('admin.servers.show', $this->server))
            ->post(route('admin.servers.move', $this->server), ['target' => 'node', 'node' => $pveb1->uuid, 'confirm_hostname' => 'web1.example.com'])
            ->assertRedirect(route('admin.servers.show', $this->server))
            ->assertSessionHasNoErrors();

        $this->assertSame($pveb1->id, $this->server->refresh()->node_id);
    }

    public function test_moving_within_the_cluster_needs_no_hostname_and_reports_refusals_on_the_form()
    {
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $pve2->forceFill(['max_servers' => 0])->save();

        $this->actingAs($this->admin)->from(route('admin.servers.show', $this->server))
            ->post(route('admin.servers.move', $this->server), ['target' => 'node', 'node' => $pve2->uuid])
            ->assertSessionHasErrors(['move' => 'The chosen node does not have enough free CPU, memory or server slots for this server.']);
    }

    public function test_a_moving_server_holds_its_target_vmid()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $pveb1 = $this->otherCluster();
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $this->server->id, 'kind' => ServerMoveKind::Cluster, 'status' => ServerMoveStatus::Running,
            'source_location_id' => $this->location->id, 'source_cluster_id' => $this->cluster->id, 'source_node_id' => $this->node->id, 'source_vmid' => 100,
            'target_location_id' => $this->location->id, 'target_cluster_id' => $pveb1->cluster_id, 'target_node_id' => $pveb1->id, 'target_vmid' => 123,
        ])->save();

        $this->assertSame([123], ServerMove::heldVmids($pveb1->cluster));
        $this->assertSame([], ServerMove::heldVmids($this->cluster));
    }

    public function test_a_move_that_fails_after_migration_keeps_its_reserved_addresses_and_vmid_for_finish()
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra2']);
        $pool = IpPool::factory()->for($fra)->create(['network' => '198.51.100.8/29', 'gateway' => '198.51.100.9']);
        app(GenerateIpAddresses::class)->handle($pool);
        $pvec1 = $this->otherCluster($fra);

        $reserved = $pool->addresses()->where('is_reserved', false)->firstOrFail();
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $this->server->id,
            'kind' => ServerMoveKind::Location,
            'status' => ServerMoveStatus::Running,
            'source_location_id' => $this->location->id,
            'source_cluster_id' => $this->cluster->id,
            'source_node_id' => $this->node->id,
            'source_storage_id' => $this->server->storage_id,
            'source_vmid' => $this->server->vmid,
            'target_location_id' => $fra->id,
            'target_cluster_id' => $pvec1->cluster_id,
            'target_node_id' => $pvec1->id,
            'target_storage_id' => $pvec1->storages()->sole()->id,
            'target_vmid' => 234,
            'was_running' => true,
            'migrated_at' => now(),
        ])->save();
        $reserved->forceFill(['server_move_id' => $move->id])->save();

        $move->markFailed('transient error before record');

        $this->assertSame($move->id, $reserved->refresh()->server_move_id);
        $this->assertSame([234], ServerMove::heldVmids($pvec1->cluster));
    }

    public function test_no_other_task_starts_while_a_migrated_move_is_not_recorded()
    {
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $this->server->id,
            'kind' => ServerMoveKind::Node,
            'status' => ServerMoveStatus::Failed,
            'source_location_id' => $this->location->id,
            'source_cluster_id' => $this->cluster->id,
            'source_node_id' => $this->node->id,
            'source_storage_id' => $this->server->storage_id,
            'source_vmid' => $this->server->vmid,
            'target_location_id' => $this->location->id,
            'target_cluster_id' => $this->cluster->id,
            'target_node_id' => $this->node->id,
            'target_storage_id' => $this->server->storage_id,
            'target_vmid' => $this->server->vmid,
            'was_running' => true,
            'migrated_at' => now(),
        ])->save();

        try {
            app(TaskRunner::class)->start($this->server->refresh(), TaskType::Reinstall, null);
            $this->fail('A reinstall must wait until the move is finished.');
        } catch (ProvisioningException $e) {
            $this->assertSame('The server was moved but the move is not finished. Finish the move first.', $e->getMessage());
        }

        // Nor a second move, which would start from where the VM no longer is.
        try {
            $this->move(new MoveTarget(node: Node::query()->where('name', 'pve2')->sole()));
            $this->fail('A new move must wait until the move is finished.');
        } catch (ProvisioningException $e) {
            $this->assertSame('The server was moved but the move is not finished. Finish the move first.', $e->getMessage());
        }

        $this->assertSame(1, ServerMove::query()->count());
        $this->assertFalse($this->server->tasks()->where('type', TaskType::Move)->exists());
    }

    /**
     * A location move whose first run left the migration running; the next
     * run comes after the move's deadline.
     */
    private function locationMovePastItsDeadline(int $runningPolls): ServerMove
    {
        config(['proxmotion.moves.cross_cluster' => true, 'proxmotion.moves.deadline_minutes' => 30]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        app(GenerateIpAddresses::class)->handle(IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']));
        $pvec1 = $this->otherCluster($fra);
        $this->proxmox->runningPolls['qmigrate'] = $runningPolls;
        Queue::fake([RunServerTask::class]);

        $move = $this->move(new MoveTarget(node: $pvec1));
        $this->work(0);

        $task = $move->tasks()->sole();
        $this->assertSame('migrate', $task->stage);
        $this->assertNull($move->refresh()->migrated_at);

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->work(1);

        return $move->refresh();
    }

    /**
     * Run the queued run of a task like a worker (the latest task when none is given).
     */
    private function work(int $dispatch, ?Task $task = null): void
    {
        $task ??= Task::query()->latest('id')->firstOrFail();
        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task) && $job->dispatch === $dispatch)->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
    }

    public function test_a_migration_that_finished_by_the_deadline_completes_the_move()
    {
        $move = $this->locationMovePastItsDeadline(runningPolls: 1);

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status);
        $this->assertNotNull($move->migrated_at);
        $this->assertSame('running', $this->other->vms[$move->target_vmid]['status']);
    }

    public function test_a_migration_that_ends_as_the_deadline_passes_is_recorded_and_the_source_left_alone()
    {
        // The stage's own check still sees it running; the check after the deadline sees it done.
        $move = $this->locationMovePastItsDeadline(runningPolls: 2);

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The task did not finish within 30 minutes.', $task->error);
        $this->assertNotNull($move->migrated_at, 'Proxmox copied the VM: Finish the move continues from here.');
        $this->assertTrue($move->canFinish());
        $this->assertSame('done', collect($task->steps)->firstWhere('key', 'migrate')['status']);
        $starts = array_filter($this->proxmox->writePaths(), fn (string $path) => $path === "POST /nodes/pve1/qemu/{$move->source_vmid}/status/start");
        $this->assertCount(1, $starts, 'Only its first start when it was created: the source VM is not started again.');

        app(ServerMover::class)->finish($move, $this->admin, '127.0.0.1');
        $this->work(0);

        $this->assertSame(ServerMoveStatus::Succeeded, $move->refresh()->status, (string) $move->error);
        $this->assertCount(1, $this->proxmox->remoteMigrations, 'Proxmox moves the VM only once.');
    }

    public function test_a_migration_still_running_at_the_deadline_is_stopped_and_the_source_started_again()
    {
        $move = $this->locationMovePastItsDeadline(runningPolls: 10);

        $task = $move->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertNull($move->migrated_at, 'Proxmox never finished the copy.');
        $this->assertFalse($move->canFinish());
        $migration = collect($this->proxmox->polledTasks)->first(fn (string $upid) => str_contains($upid, ':qmigrate:'));
        $this->assertSame([$migration], $this->proxmox->stoppedTasks, 'The migration is stopped, so the VM never moves after the panel gave up on it.');
        $starts = array_filter($this->proxmox->writePaths(), fn (string $path) => $path === "POST /nodes/pve1/qemu/{$move->source_vmid}/status/start");
        $this->assertCount(2, $starts, 'The source VM it shut down is started again.');
    }

    /**
     * A location move whose job was lost while Proxmox copied the VM.
     */
    private function locationMoveWithItsJobLost(int $runningPolls): ServerMove
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        app(GenerateIpAddresses::class)->handle(IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']));
        $pvec1 = $this->otherCluster($fra);
        $this->proxmox->runningPolls['qmigrate'] = $runningPolls;
        Queue::fake([RunServerTask::class]);

        $move = $this->move(new MoveTarget(node: $pvec1));
        $this->work(0);
        $this->assertSame('migrate', $move->tasks()->sole()->stage);

        // No worker runs it again; an administrator marks it failed later.
        Carbon::setTestNow(Carbon::now()->addSeconds(RunServerTask::TIMEOUT + 60));

        return $move;
    }

    public function test_marking_a_move_failed_after_proxmox_copied_the_vm_keeps_what_it_holds()
    {
        $move = $this->locationMoveWithItsJobLost(runningPolls: 1);
        $held = $move->reservedAddresses()->pluck('id')->all();
        $this->assertNotSame([], $held);

        $this->actingAs($this->admin)->post(route('admin.tasks.fail', $move->tasks()->sole()))->assertRedirect();

        $move->refresh();
        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertNotNull($move->migrated_at, 'Proxmox finished the copy: the move can be finished.');
        $this->assertTrue($move->canFinish());
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all(), 'The addresses stay held for the moved VM.');
        $this->assertContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
    }

    public function test_marking_a_move_failed_stops_the_copy_proxmox_is_still_making_in_the_queue()
    {
        $move = $this->locationMoveWithItsJobLost(runningPolls: 10);
        $task = $move->tasks()->sole();
        Queue::fake([RunServerTask::class, StopMoveMigration::class]);
        Sleep::fake();

        // The request asks Proxmox once and waits for nothing (AGENTS.md §3.3).
        $this->actingAs($this->admin)->post(route('admin.tasks.fail', $task))->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        Sleep::assertNeverSlept();
        $this->assertSame([], $this->proxmox->stoppedTasks);
        $this->assertSame(TaskStatus::Running, $task->refresh()->status, 'Not failed while the copy may still move the VM.');
        $this->assertSame(ServerMoveStatus::Running, $move->refresh()->status);
        Queue::assertPushed(StopMoveMigration::class, fn (StopMoveMigration $job) => $job->taskId === $task->id);

        // The queue stops the copy and waits for Proxmox to clean it up.
        app()->call([Queue::pushed(StopMoveMigration::class)->sole(), 'handle']);
        $migration = collect($this->proxmox->polledTasks)->first(fn (string $upid) => str_contains($upid, ':qmigrate:'));
        $this->assertSame([$migration], $this->proxmox->stoppedTasks, 'The VM never moves after the panel gave up on it.');
        $this->assertNull($task->refresh()->stageValue('upid'));

        $this->actingAs($this->admin)->post(route('admin.tasks.fail', $task))->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $move->refresh();
        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertNull($move->migrated_at);
    }

    /**
     * Run the task's queued runs like a worker until it has ended.
     */
    private function workAll(Task $task, int $from = 0): void
    {
        for ($dispatch = $from; ; $dispatch++) {
            $this->work($dispatch, $task);

            if ($task->refresh()->status !== TaskStatus::Running) {
                return;
            }
        }
    }

    /**
     * A queued move to another location (which shuts the server down first).
     */
    private function queuedLocationMove(): ServerMove
    {
        config(['proxmotion.moves.cross_cluster' => true]);
        $fra = Location::factory()->create(['code' => 'fra1']);
        app(GenerateIpAddresses::class)->handle(IpPool::factory()->for($fra)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']));
        $pvec1 = $this->otherCluster($fra);
        Queue::fake([RunServerTask::class, StopMoveMigration::class]);

        return $this->move(new MoveTarget(node: $pvec1));
    }

    public function test_a_lost_connection_while_proxmox_copies_the_vm_does_not_fail_the_move()
    {
        $this->proxmox->runningPolls['qmigrate'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $this->work(0, $task);
        $this->assertSame('migrate', $task->refresh()->stage);

        // Proxmox cannot be reached for a moment while it goes on copying the VM.
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 10;
        $this->work(1, $task);

        $task->refresh();
        $this->assertSame(TaskStatus::Running, $task->status, (string) $task->error);
        $this->assertSame('migrate', $task->stage);
        $this->assertSame(2, $task->dispatch, 'The stage runs again later.');
        $this->assertNotSame([], $move->reservedAddresses()->pluck('id')->all());

        $this->proxmox->timeouts = [];
        $this->workAll($task, 2);

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(ServerMoveStatus::Succeeded, $move->refresh()->status);
        $this->assertCount(1, $this->proxmox->remoteMigrations, 'The migration is started once.');
        $this->assertSame('fra1', $this->server->refresh()->location->code);
    }

    public function test_a_lost_connection_past_the_deadline_stops_the_copy_and_fails_the_move()
    {
        config(['proxmotion.moves.deadline_minutes' => 30]);
        $this->proxmox->runningPolls['qmigrate'] = 10;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $this->work(0, $task);

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 1;
        $this->work(1, $task);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The task did not finish within 30 minutes.', $task->error);
        $this->assertNotSame([], $this->proxmox->stoppedTasks, 'The copy still running is stopped.');
        $this->assertNull($move->refresh()->migrated_at);
        $this->assertNull($move->settling_at, 'Proxmox said the copy is over: nothing is held any more.');
        $this->assertSame(0, IpAddress::query()->whereNotNull('server_move_id')->count());
    }

    public function test_a_copy_stopped_at_the_deadline_that_left_a_vm_at_the_target_keeps_the_target_held(): void
    {
        config(['proxmotion.moves.deadline_minutes' => 30]);
        $this->proxmox->runningPolls['qmigrate'] = 10;
        $this->proxmox->stoppedMigrationLeavesTarget = true;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $held = $move->reservedAddresses()->pluck('id')->all();
        $this->work(0, $task);

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 1;
        $this->work(1, $task);

        $task->refresh();
        $move->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertNotSame([], $this->proxmox->stoppedTasks, 'The copy still running is stopped.');
        $this->assertArrayHasKey($move->target_vmid, $this->other->vms, 'The stopped copy left its VM at the target.');
        $this->assertNotNull($move->settling_at, 'Not settled while the target keeps a VM.');
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all());
        $this->assertContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
        $this->assertStringContainsString('The task did not finish within 30 minutes.', (string) $move->error);
        $this->assertStringContainsString("qm destroy {$move->target_vmid}", (string) $move->error, 'How to remove it is kept.');

        // An administrator removed it as root: the next look releases the target.
        unset($this->other->vms[$move->target_vmid]);
        app()->call([Queue::pushed(StopMoveMigration::class)->last(), 'handle']);

        $move->refresh();
        $this->assertNull($move->settling_at);
        $this->assertSame([], $move->reservedAddresses()->pluck('id')->all());
        $this->assertNotContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
    }

    public function test_a_start_of_the_copy_cut_off_by_pveproxy_holds_the_target_until_proxmox_says_the_vm_moved(): void
    {
        // pveproxy gave up forwarding after 30 s, but the source node started the migration
        // (PVE 9.3.1, 2026-12-16): the move must not be reported as refused.
        $this->proxmox->proxyTimeouts['POST #^/nodes/[^/]+/qemu/\d+/remote_migrate$#'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $held = $move->reservedAddresses()->pluck('id')->all();

        $this->workAll($task);

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('did not answer while it contacted the target', (string) $task->error);
        $this->assertStringContainsString('the request may have been received', (string) $task->error);
        $move->refresh();
        $this->assertNotNull($move->settling_at);
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all());
        $this->assertSame(1, collect($this->proxmox->writePaths())->filter(fn (string $path) => str_ends_with($path, '/remote_migrate'))->count(), 'Never sent twice.');

        app()->call([Queue::pushed(StopMoveMigration::class)->sole(), 'handle']);

        $move->refresh();
        $this->assertNull($move->settling_at);
        $this->assertNotNull($move->migrated_at, 'The VM moved: Finish the move records it.');
    }

    public function test_a_stopped_copy_that_left_a_vm_at_the_target_keeps_the_target_held_until_it_is_gone(): void
    {
        // PVE 9.3.1, 2026-12-17: pveproxy cut off the start, the source started the remote
        // migration once the target answered, the panel stopped it, and the target kept the
        // incoming VM locked, which only root may remove.
        $this->proxmox->proxyTimeouts['POST #^/nodes/[^/]+/qemu/\d+/remote_migrate$#'] = 1;
        $this->proxmox->runningPolls['qmigrate'] = 100;
        $this->proxmox->stoppedMigrationLeavesTarget = true;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $held = $move->reservedAddresses()->pluck('id')->all();
        $this->workAll($task);
        $this->assertNotNull($move->refresh()->settling_at);
        // Proxmox lists the migration it started once the target answered.
        $this->proxmox->activeTasks[$move->source_vmid] = ["UPID:{$move->sourceNode->name}:00001234:00ABCDEF:6512ABCD:qmigrate:{$move->source_vmid}:proxmotion@pve!panel:"];

        $job = Queue::pushed(StopMoveMigration::class)->sole();
        app()->call([$job, 'handle']);

        $move->refresh();
        $this->assertNotSame([], $this->proxmox->stoppedTasks, 'The copy is stopped.');
        $this->assertSame('migrate', $this->other->vms[$move->target_vmid]['config']['lock'] ?? null);
        $this->assertNull($move->migrated_at);
        $this->assertNotNull($move->settling_at, 'Not settled while the target keeps a VM.');
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all());
        $this->assertContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
        $this->assertStringContainsString("The stopped migration left VM {$move->target_vmid} on pveb1", (string) $move->error);

        app()->call([$job, 'handle']);
        $this->assertSame(1, substr_count((string) $move->refresh()->error, 'The stopped migration left'), 'Named once.');

        // An administrator removed it as root.
        unset($this->other->vms[$move->target_vmid]);
        app()->call([$job, 'handle']);

        $move->refresh();
        $this->assertNull($move->settling_at);
        $this->assertSame([], $move->reservedAddresses()->pluck('id')->all());
        $this->assertNotContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
    }

    public function test_a_lost_start_of_the_copy_holds_the_target_until_proxmox_says_the_vm_did_not_move()
    {
        $this->proxmox->timeouts['POST #^/nodes/[^/]+/qemu/\d+/remote_migrate$#'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $held = $move->reservedAddresses()->pluck('id')->all();

        $this->workAll($task);

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('the request may have been received', (string) $task->error);
        $move->refresh();
        $this->assertSame(ServerMoveStatus::Failed, $move->status);
        $this->assertNotNull($move->settling_at);
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all(), 'Never given to another server while the VM may be moving.');
        $this->assertContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
        $this->assertSame('stopped', $this->proxmox->vms[$move->source_vmid]['status'], 'Not started again while it may be copied.');

        try {
            app(TaskRunner::class)->start($this->server->refresh(), TaskType::Start, $this->admin);
            $this->fail('A task started while the move was not settled.');
        } catch (ProvisioningException $e) {
            $this->assertStringContainsString('still finding out whether Proxmox moved this server', $e->getMessage());
        }

        Queue::assertPushed(StopMoveMigration::class, fn (StopMoveMigration $job) => $job->taskId === $task->id);
        app()->call([Queue::pushed(StopMoveMigration::class)->sole(), 'handle']);

        $move->refresh();
        $this->assertNull($move->settling_at);
        $this->assertNull($move->migrated_at);
        $this->assertSame([], $move->reservedAddresses()->pluck('id')->all(), 'The VM did not move: its target is free again.');
        $this->assertNotContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
        $this->assertSame('running', $this->proxmox->vms[$move->source_vmid]['status'], 'The server it shut down is started again.');
        $this->assertSame($this->location->id, $this->server->refresh()->location_id);
    }

    public function test_a_failed_move_write_cannot_leave_a_closed_task_without_reservations(): void
    {
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $task->forceFill(['status' => TaskStatus::Running, 'stage' => 'migrate'])->save();
        $task->rememberForStage(['start_unknown' => true]);
        ServerMove::updating(static function (): void {
            throw new RuntimeException('Interrupted move update');
        });

        try {
            app(TaskFailer::class)->fail($task, 'Interrupted migration');
            $this->fail('Expected the move write to fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('Interrupted move update', $error->getMessage());
        }

        $this->assertSame(TaskStatus::Running, $task->refresh()->status);
        $this->assertTrue($move->reservedAddresses()->exists());
        Queue::assertNotPushed(StopMoveMigration::class);
    }

    public function test_settlement_reloads_a_copy_recorded_by_another_worker(): void
    {
        $this->proxmox->timeouts['POST #/remote_migrate$#'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $this->workAll($task);
        $move->refresh();
        $held = $move->reservedAddresses()->pluck('id')->all();
        $this->assertNotEmpty($held);
        $other = $move->fresh();
        $other->forceFill(['migrated_at' => now()])->save();
        $this->assertFalse($other->canFinish());
        $move->settled();
        $this->assertTrue($move->refresh()->canFinish());
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all());
    }

    public function test_an_ambiguous_move_is_swept_and_only_released_after_confirmation(): void
    {
        $this->proxmox->timeouts['POST #/remote_migrate$#'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $placer = app(NodePlacer::class);
        $free = $placer->freeDiskMib($move->targetStorage, $move->targetNode);
        $this->workAll($task);
        $this->assertSame($free, $placer->freeDiskMib($move->targetStorage, $move->targetNode));
        $job = Queue::pushed(StopMoveMigration::class)->sole();
        $this->assertSame(30, $job->delay);
        $this->other->vms[$move->target_vmid] = [...$this->proxmox->vms[$move->source_vmid], 'node' => 'pveb1'];
        app()->call([$job, 'handle']);
        $this->assertNotNull($move->refresh()->settling_at);
        $this->travel(61)->minutes();
        Queue::fake();
        $this->artisan('moves:recheck')->assertSuccessful();
        Queue::assertPushed(StopMoveMigration::class, fn ($job) => $job->taskId === $task->id);
        $this->travel(11)->minutes();
        config(['queue.default' => 'redis']);
        $job->failed(new RuntimeException);
        Queue::assertPushed(StopMoveMigration::class, fn ($job) => $job->delay === 600);
        unset($this->other->vms[$move->target_vmid]);
        $this->artisan('moves:release', ['uuid' => $move->uuid])
            ->expectsConfirmation("Verified on both clusters that migration stopped and VM {$move->target_vmid} was not copied? Release the target VMID and addresses?", 'yes')
            ->assertSuccessful();
        $this->assertNull($move->refresh()->settling_at);
        $this->assertFalse($move->reservedAddresses()->exists());
        $this->assertGreaterThan($free, $placer->freeDiskMib($move->targetStorage, $move->targetNode));
        app()->call([$job, 'handle']);
        $this->assertSame('stopped', $this->proxmox->vms[$move->source_vmid]['status']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.move_released']);
    }

    public function test_a_lost_start_of_a_copy_proxmox_made_after_all_is_recorded_for_finishing()
    {
        $this->proxmox->timeouts['POST #^/nodes/[^/]+/qemu/\d+/remote_migrate$#'] = 1;
        $move = $this->queuedLocationMove();
        $task = $move->tasks()->sole();
        $held = $move->reservedAddresses()->pluck('id')->all();
        $this->workAll($task);
        $this->assertNotNull($move->refresh()->settling_at);

        // Proxmox received the request and copied the VM; its answer was lost.
        $this->other->vms[$move->target_vmid] = [...$this->proxmox->vms[$move->source_vmid], 'node' => 'pveb1'];
        unset($this->proxmox->vms[$move->source_vmid]);

        app()->call([Queue::pushed(StopMoveMigration::class)->sole(), 'handle']);

        $move->refresh();
        $this->assertNull($move->settling_at);
        $this->assertNotNull($move->migrated_at);
        $this->assertTrue($move->canFinish());
        $this->assertSame($held, $move->reservedAddresses()->pluck('id')->all(), 'The moved VM keeps its new addresses.');
        $this->assertContains($move->target_vmid, ServerMove::heldVmids($move->targetCluster));
    }

    public function test_servers_are_moved_off_a_node_together()
    {
        $pve1 = $this->server->node;
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $pve2->update(['is_maintenance' => true]);
        $second = app(ServerCreator::class)->create($this->order(['hostname' => 'web2.example.com']))->refresh();
        $pve2->update(['is_maintenance' => false]);
        $this->assertSame($pve1->id, $second->node_id);
        $this->proxmox->vms[$this->server->vmid]['status'] = 'running';
        $this->proxmox->vms[$second->vmid]['status'] = 'stopped';

        $this->actingAs($this->admin)->get(route('admin.nodes.show', $pve1))
            ->assertInertia(fn ($page) => $page
                ->where('evacuation.servers.0.hostname', 'web1.example.com')
                ->where('evacuation.servers.0.refusal', null)
                ->where('evacuation.servers.0.power', 'running')
                ->where('evacuation.servers.1.power', 'stopped')
                ->where('evacuation.targets.0.value', $pve2->uuid)
                ->where('evacuation.targets.0.storages.0.name', 'local-lvm'));

        $this->actingAs($this->admin)->from(route('admin.nodes.show', $pve1))
            ->post(route('admin.nodes.evacuate', $pve1), [
                'target_node' => $pve2->uuid,
                'storage' => 'local-lvm',
                'servers' => [$this->server->uuid, $second->uuid],
                'maintenance' => true,
            ])
            ->assertRedirect(route('admin.nodes.show', $pve1));

        $this->assertTrue($pve1->refresh()->is_maintenance);
        foreach ([$this->server, $second] as $server) {
            $this->assertSame($pve2->id, $server->refresh()->node_id);
            $this->assertSame(ServerMoveStatus::Succeeded, $server->moves()->sole()->status);
        }
        $this->assertSame([$this->server->uuid, $second->uuid], AuditLog::query()->where('action', 'node.evacuation_requested')->sole()->properties['servers']);
    }

    public function test_moving_servers_off_a_node_reports_each_refusal()
    {
        $pve1 = $this->server->node;
        $pve2 = Node::query()->where('name', 'pve2')->sole();
        $elsewhere = Server::query()->whereKey($this->server->id)->sole();
        $this->server->tasks()->latest('id')->first()?->forceFill(['status' => TaskStatus::Running])->save();

        $this->actingAs($this->admin)->from(route('admin.nodes.show', $pve2))
            ->post(route('admin.nodes.evacuate', $pve2), ['target_node' => $pve1->uuid, 'servers' => [$elsewhere->uuid]])
            ->assertSessionHas('inertia.flash_data.evacuation', fn (array $results) => $results[0]['move'] === null && $results[0]['reason'] === 'The server is not on this node.');

        $this->actingAs($this->admin)->from(route('admin.nodes.show', $pve1))
            ->post(route('admin.nodes.evacuate', $pve1), ['target_node' => $pve2->uuid, 'servers' => [$this->server->uuid]])
            ->assertSessionHas('inertia.flash_data.evacuation', fn (array $results) => $results[0]['move'] === null && $results[0]['reason'] === 'Another task is still running for this server.');

        // Only another node of the same cluster.
        $this->actingAs($this->admin)->from(route('admin.nodes.show', $pve1))
            ->post(route('admin.nodes.evacuate', $pve1), ['target_node' => $pve1->uuid, 'servers' => [$this->server->uuid]])
            ->assertSessionHasErrors('target_node');
        $this->assertSame(0, $this->server->moves()->count());
        $this->assertFalse($pve1->refresh()->is_maintenance);
    }

    public function test_moves_release_prints_clear_errors_for_unknown_or_ineligible_moves()
    {
        $this->artisan('moves:release', ['uuid' => '00000000-0000-0000-0000-000000000000'])
            ->expectsOutputToContain('was not found')
            ->assertExitCode(1);
    }
}
