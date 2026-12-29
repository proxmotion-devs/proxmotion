<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Backup;
use App\Models\ExtensionDevice;
use App\Models\NetworkStorage;
use App\Models\Server;
use App\Models\Storage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which NFS and SMB storages of Proxmox lie on a device (docs/adr/0109 §16):
 * those at the device's own address, and those administrators chose because
 * the device answers there under another address.
 */
final class DeviceStorages
{
    /** @return list<array<string, mixed>> */
    public static function of(ExtensionDevice $device): array
    {
        $chosen = $device->networkStorages()->pluck('network_storages.id')->all();
        $shares = NetworkStorage::query()->inScope()->whereHas('cluster')->with('cluster:id,uuid,name')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (NetworkStorage $share): bool => in_array($share->id, $chosen, true) || self::sameAddress($share->server, $device->host));
        $storages = $shares->isEmpty() ? new Collection : Storage::query()->inScope()->whereIn('name', $shares->pluck('name')->unique())
            ->whereHas('node', fn ($node) => $node->whereIn('cluster_id', $shares->pluck('cluster_id')->unique()))
            ->with('node:id,name,cluster_id')->get(['id', 'node_id', 'name', 'type', 'is_available', 'unavailable_since', 'total_bytes', 'used_bytes', 'updated_at']);
        $servers = Server::query()->inScope()->occupying()->whereIn('storage_id', $storages->modelKeys())
            ->selectRaw('storage_id, count(*) as amount')->groupBy('storage_id')->toBase()->pluck('amount', 'storage_id');
        $backups = [];
        foreach (Backup::query()->inScope()->whereIn('cluster_id', $shares->pluck('cluster_id'))->whereIn('storage', $shares->pluck('name'))
            ->selectRaw('cluster_id, storage, count(*) as amount')->groupBy('cluster_id', 'storage')->toBase()->get() as $row) {
            $backups["{$row->cluster_id}:{$row->storage}"] = (int) $row->amount;
        }

        $list = [];
        foreach ($shares as $share) {
            $rows = $storages->filter(fn (Storage $storage): bool => $storage->name === $share->name && $storage->node->cluster_id === $share->cluster_id
                && in_array($storage->type, [$share->type, 'unknown'], true) && $share->allows($storage->node));
            $lost = $rows->filter(fn (Storage $storage): bool => $storage->unavailable_since !== null);
            $space = $rows->filter(fn (Storage $storage): bool => $storage->is_available && $storage->total_bytes !== null && $storage->used_bytes !== null)->sortByDesc('updated_at')->first();
            $list[] = [
                'id' => $share->id, 'name' => $share->name, 'type' => $share->type, 'target' => $share->target, 'cluster' => $share->cluster->name,
                'chosen' => ! self::sameAddress($share->server, $device->host), 'server' => $share->server,
                'state' => match (true) {
                    ! $share->is_present => 'missing',
                    $share->disabled => 'disabled',
                    $lost->isNotEmpty() => 'unreachable',
                    $rows->contains(fn (Storage $storage): bool => $storage->is_available) => 'reachable',
                    default => 'unknown',
                },
                'unreachable' => $share->is_present && ! $share->disabled ? $lost->map(fn (Storage $storage): string => $storage->node->name)->sort()->values()->all() : [],
                'total_bytes' => $space?->total_bytes, 'used_bytes' => $space?->used_bytes,
                'servers' => (int) $rows->sum(fn (Storage $storage): int => (int) ($servers[$storage->id] ?? 0)),
                'backups' => $backups["{$share->cluster_id}:{$share->name}"] ?? 0,
            ];
        }

        return $list;
    }

    /**
     * The storages at another address, for the form.
     *
     * @return list<array{id: int, label: string, chosen: bool}>
     */
    public static function choices(ExtensionDevice $device): array
    {
        $chosen = $device->networkStorages()->pluck('network_storages.id')->all();
        $list = [];
        foreach (NetworkStorage::query()->inScope()->whereHas('cluster')->with('cluster:id,name')->orderBy('name')->orderBy('id')->get() as $share) {
            if (! self::sameAddress($share->server, $device->host)) {
                $list[] = ['id' => $share->id, 'label' => "{$share->cluster->name} / {$share->name} ({$share->server})", 'chosen' => in_array($share->id, $chosen, true)];
            }
        }

        return $list;
    }

    /**
     * Replaces what was chosen. Extensions are managed with an unrestricted scope only (docs/adr/0067 §1.4).
     *
     * @param  array<int, int>  $ids
     */
    public static function choose(ExtensionDevice $device, array $ids): void
    {
        DB::transaction(function () use ($device, $ids): void {
            ExtensionDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            $device->networkStorages()->sync(NetworkStorage::query()->inScope()->whereKey($ids)->pluck('id')->all());
        });
    }

    /**
     * The devices each of these storages lies on.
     *
     * @param  iterable<NetworkStorage>  $shares
     * @return array<int, list<array<string, mixed>>> by the id of the storage
     */
    public static function devices(iterable $shares): array
    {
        $devices = DeviceInventory::ordered()->addSelect('host')->whereHas('extension', fn ($extension) => $extension->installed())
            ->with('networkStorages:id')->get();
        $found = [];
        foreach ($shares as $share) {
            foreach ($devices as $device) {
                if (self::sameAddress($share->server, $device->host) || $device->networkStorages->contains('id', $share->id)) {
                    $found[$share->id][] = DeviceInventory::summary($device);
                }
            }
        }

        return $found;
    }

    /** Names are compared as written: the panel does not resolve them for this. */
    public static function sameAddress(?string $one, ?string $other): bool
    {
        [$one, $other] = array_map(function (?string $address): string {
            $address = strtolower(rtrim(trim((string) $address, " []\t"), '.'));

            return filter_var($address, FILTER_VALIDATE_IP) === false ? $address : bin2hex((string) inet_pton($address));
        }, [$one, $other]);

        return $one !== '' && $one === $other;
    }
}
