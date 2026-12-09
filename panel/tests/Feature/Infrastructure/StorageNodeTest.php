<?php

namespace Tests\Feature\Infrastructure;

use App\Models\Cluster;
use App\Models\Node;
use App\Models\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A storage keeps its node after an administrator removed the node
 * (docs/adr/0057), so code reading a storage never meets a null node.
 */
class StorageNodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_storage_of_a_removed_node_still_has_its_node()
    {
        $node = Node::factory()->for(Cluster::factory())->create(['name' => 'pve1']);
        $storage = $node->storages()->forceCreate(['name' => 'local', 'type' => 'dir', 'content' => ['images'], 'is_shared' => false, 'is_available' => false]);
        $node->delete();

        $loaded = Storage::query()->with('node')->findOrFail($storage->id);

        $this->assertTrue($loaded->node->is($node));
        $this->assertTrue($loaded->node->trashed());
        $this->assertTrue(Storage::query()->findOrFail($storage->id)->node->is($node));
        $this->assertFalse(Storage::query()->whereHas('node', fn ($query) => $query->withoutTrashed())->exists());
    }
}
