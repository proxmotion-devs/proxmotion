<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Apps\GuestOutputs;
use App\Domain\Apps\RecipeOutput;
use App\Domain\Migration\AdoptServer;
use App\Enums\NetworkModel;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\VmidAllocator;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class SecurityAuditRegressionsTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
    }

    public function test_guest_outputs_rejects_non_http_url_schemes(): void
    {
        $this->proxmox->addVm(150, 'app.example.com');
        $this->proxmox->guestFiles[150]['/var/lib/proxmotion/app/outputs.json'] = (string) json_encode([
            'panel' => 'https://panel.example.com:8443',
            'evil' => 'javascript:alert(1)',
        ]);

        $agent = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->guestAgent('pve1');
        $outputs = GuestOutputs::read($agent, 150, '/var/lib/proxmotion/app', [
            new RecipeOutput(key: 'panel', type: 'url', label: ['en' => 'Panel'], filename: null, secret: false),
            new RecipeOutput(key: 'evil', type: 'url', label: ['en' => 'Evil'], filename: null, secret: false),
        ]);

        $this->assertArrayHasKey('panel', $outputs);
        $this->assertSame('https://panel.example.com:8443', $outputs['panel']['value']);
        $this->assertArrayNotHasKey('evil', $outputs);
    }

    public function test_adopt_server_rejects_reserved_ips_and_sets_storage_limits_and_primary(): void
    {
        $this->proxmox->addVm(160, 'adopted.example.com');
        $this->proxmox->vms[160]['config']['scsi0'] = 'local-lvm:vm-160-disk-0,size=40G';
        $this->package->forceFill(['cpu_units' => 250, 'snapshot_slots' => 3, 'backup_slots' => 2])->save();

        $reserved = $this->ipv4Pool->addresses()->orderBy('id')->firstOrFail();
        $reserved->forceFill(['is_reserved' => true])->save();

        try {
            app(AdoptServer::class)->adopt($this->cluster, 160, $this->package, NetworkModel::Bridged, [$reserved->id]);
            $this->fail('Reserved IP should have been refused.');
        } catch (ProvisioningException $e) {
            $this->assertStringContainsString('not free', $e->getMessage());
        }

        $free = $this->ipv4Pool->addresses()->where('is_reserved', false)->whereNull('server_id')->orderBy('id')->take(2)->get();

        $server = app(AdoptServer::class)->adopt($this->cluster, 160, $this->package, NetworkModel::Bridged, $free->pluck('id')->all());

        $this->assertSame($this->node->storages()->sole()->id, $server->storage_id);
        $this->assertSame(250, $server->cpu_units);
        $this->assertSame(3, $server->snapshot_slots);
        $this->assertSame(2, $server->backup_slots);
        $this->assertTrue($free[0]->refresh()->is_primary);
        $this->assertFalse($free[1]->refresh()->is_primary);
    }

    public function test_adoption_reuses_a_terminated_vmid_with_a_new_identity(): void
    {
        $old = Server::factory()->for($this->node)->status(ServerStatus::Terminated)
            ->create(['vmid' => 101, 'external_id' => 'previous-service']);
        $this->proxmox->addVm(101, 'replacement.example.com');
        $this->proxmox->vms[101]['config']['scsi0'] = 'local-lvm:vm-101-disk-0,size=40G';

        $new = app(AdoptServer::class)->adopt($this->cluster, 101, null, NetworkModel::Bridged, []);

        $this->assertNotSame($old->uuid, $new->uuid);
        $this->assertNull($new->external_id);
        $this->assertSame(101, $new->vmid);
        $this->assertSame(ServerStatus::Terminated, $old->refresh()->status);
        $this->assertSame(101, $old->vmid);
        $this->assertSame('previous-service', $old->external_id);
        $this->assertEmpty($this->proxmox->writePaths());
    }

    public function test_only_termination_releases_the_cluster_vmid(): void
    {
        $server = Server::factory()->for($this->node)->create(['vmid' => 101]);
        $server->forceFill(['status' => ServerStatus::Terminated])->save();
        Server::factory()->for($this->node)->status(ServerStatus::Terminated)->create(['vmid' => 101]);
        Server::factory()->for($this->node)->status(ServerStatus::Terminating)->create(['vmid' => 101]);

        $this->expectException(UniqueConstraintViolationException::class);
        Server::factory()->for($this->node)->create(['vmid' => 101]);
    }

    public function test_vmid_allocator_skips_more_than_50_occupied_db_vmids(): void
    {
        for ($vmid = 100; $vmid < 160; $vmid++) {
            Server::factory()->for($this->node)->status(ServerStatus::Pending)->create(['vmid' => $vmid]);
        }

        $allocated = app(VmidAllocator::class)->firstFree($this->cluster);

        $this->assertSame(160, $allocated);
    }
}
