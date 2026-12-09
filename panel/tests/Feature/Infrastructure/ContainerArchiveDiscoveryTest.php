<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ContainerArchiveDiscovery;
use App\Enums\NodeStatus;
use App\Models\Cluster;
use App\Models\ContainerArchive;
use App\Models\Node;
use App\Models\Storage;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The LXC archives found on a node's storages; a storage Proxmox cannot list
 * leaves what was known as it was, only no longer verified.
 */
class ContainerArchiveDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private Cluster $cluster;

    private Storage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Cluster::factory()->create();
        $node = Node::factory()->for($this->cluster)->create(['name' => 'pve1', 'lxc_provisioning_enabled' => true]);
        $node->forceFill(['status' => NodeStatus::Online])->save();
        $this->storage = $node->storages()->forceCreate([
            'name' => 'local', 'type' => 'dir', 'content' => ['vztmpl'], 'is_shared' => false, 'is_available' => true,
        ]);
    }

    private function archive(string $volume, string $status): ContainerArchive
    {
        return ContainerArchive::query()->create(['storage_id' => $this->storage->id, 'volume' => $volume, 'status' => $status]);
    }

    private function sync(): void
    {
        app(ContainerArchiveDiscovery::class)->sync($this->cluster, app(ProxmoxClientFactory::class)->forCluster($this->cluster));
    }

    public function test_a_storage_proxmox_cannot_list_keeps_missing_archives_missing()
    {
        $found = $this->archive('local:vztmpl/debian-13.tar.zst', ContainerArchive::AVAILABLE);
        $gone = $this->archive('local:vztmpl/debian-11.tar.zst', ContainerArchive::MISSING);
        Http::preventStrayRequests()->fake(['*/nodes/pve1/storage/local/content*' => Http::response(['errors' => ['storage' => 'unavailable']], 500)]);

        $this->sync();

        $this->assertSame(ContainerArchive::UNVERIFIED, $found->refresh()->status);
        $this->assertSame(ContainerArchive::MISSING, $gone->refresh()->status);
    }

    public function test_listed_archives_are_available_and_others_missing()
    {
        $kept = $this->archive('local:vztmpl/debian-13.tar.zst', ContainerArchive::UNVERIFIED);
        $gone = $this->archive('local:vztmpl/debian-12.tar.zst', ContainerArchive::AVAILABLE);
        Http::preventStrayRequests()->fake(['*/nodes/pve1/storage/local/content*' => Http::response(['data' => [['volid' => 'local:vztmpl/debian-13.tar.zst']]])]);

        $this->sync();

        $this->assertSame(ContainerArchive::AVAILABLE, $kept->refresh()->status);
        $this->assertSame(ContainerArchive::MISSING, $gone->refresh()->status);
    }
}
