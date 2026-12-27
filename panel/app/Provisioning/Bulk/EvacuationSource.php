<?php

declare(strict_types=1);

namespace App\Provisioning\Bulk;

use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use Illuminate\Database\Eloquent\Builder;

/** The node, or the storage of a node, an evacuation empties (docs/adr/0093 §5). */
final readonly class EvacuationSource
{
    public function __construct(public Node $node, public ?string $storage = null) {}

    /**
     * The panel's servers still on it. A shared storage counts for every
     * node of the cluster, as it is one storage.
     *
     * @return Builder<Server>
     */
    public function servers(): Builder
    {
        $query = Server::query()->inScope()->occupying();

        if ($this->storage === null) {
            return $query->where('node_id', $this->node->id);
        }

        $shared = Storage::query()->where('node_id', $this->node->id)->where('name', $this->storage)->where('is_shared', true)->exists();

        return $query
            ->whereHas('storage', fn (Builder $storage) => $storage->where('name', $this->storage))
            ->when($shared, fn (Builder $query) => $query->where('cluster_id', $this->node->cluster_id), fn (Builder $query) => $query->where('node_id', $this->node->id));
    }
}
