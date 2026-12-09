<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\NodeStatus;
use App\Models\Cluster;
use App\Models\ContainerArchive;
use App\Models\Storage;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ContainerArchiveDiscovery
{
    public function sync(Cluster $cluster, ProxmoxClient $client): void
    {
        $storages = Storage::query()
            ->whereIn('node_id', $cluster->nodes()->withTrashed()->select('id'))
            ->with(['node' => fn ($node) => $node->withTrashed()])
            ->get();

        foreach ($storages as $storage) {
            $archives = ContainerArchive::query()->where('storage_id', $storage->id);
            $node = $storage->node;
            if ($node->trashed() || $node->status !== NodeStatus::Online || ! $node->lxc_provisioning_enabled
                || ! $storage->is_available || ! in_array('vztmpl', $storage->content, true)) {
                (clone $archives)->where('status', ContainerArchive::AVAILABLE)->update(['status' => ContainerArchive::UNVERIFIED]);

                continue;
            }

            try {
                $volumes = $client->nodes()->containerArchives($node->name, $storage->name);
            } catch (ProxmoxException $e) {
                // Only what was found before is unverified now; missing archives stay missing.
                (clone $archives)->where('status', ContainerArchive::AVAILABLE)->update(['status' => ContainerArchive::UNVERIFIED]);
                Log::warning('Could not discover LXC archives.', ['node' => $node->name, 'storage' => $storage->name, 'error' => $e->getMessage()]);

                continue;
            }

            DB::transaction(function () use ($storage, $archives, $volumes) {
                $archives->whereNotIn('volume', $volumes)->update(['status' => ContainerArchive::MISSING]);
                if ($volumes !== []) {
                    ContainerArchive::query()->upsert(array_map(fn (string $volume) => [
                        'storage_id' => $storage->id,
                        'volume' => $volume,
                        'status' => ContainerArchive::AVAILABLE,
                    ], array_unique($volumes)), ['storage_id', 'volume'], ['status']);
                }
            });
        }
    }
}
