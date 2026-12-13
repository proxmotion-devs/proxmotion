<?php

namespace Tests\Feature\Servers;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Moves\DiskMover;
use App\Provisioning\ServerCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Moving a server's disk to another storage of its node (DiskMover,
 * MoveDiskPipeline).
 */
class DiskMoveTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    private Storage $ssd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->ssd = $this->node->storages()->forceCreate([
            'name' => 'fast-ssd',
            'type' => 'dir',
            'content' => ['images'],
            'is_shared' => false,
            'is_available' => true,
            'use_for_servers' => false,
            'total_bytes' => 400 * 1024 ** 3,
            'used_bytes' => 0,
        ]);
    }

    public function test_the_disk_moves_to_another_storage_of_the_node()
    {
        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('diskMove.storage', 'local-lvm')
                ->where('diskMove.unavailable', null)
                ->has('diskMove.targets', 1)
                ->where('diskMove.targets.0.name', 'fast-ssd')
                ->where('diskMove.targets.0.fits', true));

        $this->actingAs($this->admin)
            ->post(route('admin.servers.disk-move', $this->server), ['storage' => $this->ssd->id])
            ->assertSessionHasNoErrors();

        $task = $this->server->tasks()->where('type', TaskType::MoveDisk)->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([['vmid' => $this->server->vmid, 'disk' => 'scsi0', 'storage' => 'fast-ssd', 'format' => 'qcow2', 'delete' => '1']], $this->proxmox->diskMoves);
        $this->assertStringStartsWith('fast-ssd:', (string) $this->proxmox->vms[$this->server->vmid]['config']['scsi0']);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        $this->assertTrue(AuditLog::query()->where('action', 'server.disk_move_requested')->exists());
    }

    public function test_a_disk_already_on_the_target_is_not_moved_again()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['scsi0'] = (string) preg_replace('/^[^:]+:/', 'fast-ssd:', (string) $this->proxmox->vms[$this->server->vmid]['config']['scsi0']);

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_moves_are_refused_where_they_cannot_work()
    {
        $mover = app(DiskMover::class);

        // Not to the storage it is on, nor to one of another node or without room.
        $this->assertRefused(fn () => $mover->move($this->server, $this->storage, $this->admin));
        $other = $this->addNode('pve2')->storages()->sole();
        $this->assertRefused(fn () => $mover->move($this->server, $other, $this->admin));
        $this->ssd->forceFill(['used_bytes' => 399 * 1024 ** 3])->save();
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));
        $this->ssd->forceFill(['used_bytes' => 0])->save();

        // Proxmox would keep the old disk for the snapshots.
        $snapshot = Snapshot::query()->forceCreate(['server_id' => $this->server->id, 'name' => 'pmxone']);
        $this->assertNotNull(DiskMover::unavailable($this->server));
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));
        $snapshot->delete();

        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));

        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::MoveDisk)->count());
    }

    public function test_the_form_refuses_a_storage_of_another_node()
    {
        $other = $this->addNode('pve2')->storages()->sole();

        $this->actingAs($this->admin)
            ->post(route('admin.servers.disk-move', $this->server), ['storage' => $other->id])
            ->assertSessionHasErrors('storage');
    }

    private function assertRefused(callable $move): void
    {
        try {
            $move();
        } catch (ProvisioningException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The move was not refused.');
    }
}
