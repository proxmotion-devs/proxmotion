<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\StorageHealth;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\Node;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;

/** Database-only views across extensions. Never serialize a device or its connection. */
final class DeviceInventory
{
    private const array COLUMNS = ['id', 'uuid', 'extension_id', 'name', 'is_enabled', 'health', 'status', 'read_at'];

    public const array STATUSES = [
        ExtensionDevice::WAITING, ExtensionDevice::OK, ExtensionDevice::BLOCKED,
        ExtensionFailure::UNREACHABLE, ExtensionFailure::DENIED, ExtensionFailure::FAILED, ExtensionFailure::CRASHED, 'paused',
    ];

    /** @return Builder<ExtensionDevice> */
    public static function ordered(): Builder
    {
        return ExtensionDevice::query()->inScope()->select(self::COLUMNS)
            ->with('extension:id,key,name,disabled_at,uninstalled_at,current_version_id')
            ->orderByRaw("case when health = 'critical' then 0 when status not in ('ok', 'waiting') then 1 when health = 'warning' then 2 when health = 'unknown' then 3 else 4 end")
            ->orderBy('name')->orderBy('id');
    }

    /** @return Builder<ExtensionDevice> */
    public static function placed(): Builder
    {
        return self::ordered()->addSelect(['node_id', 'location_id', 'responsible_id'])
            ->with(['node:id,name,cluster_id', 'location:id,name', 'responsible:id,name']);
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return array<string, mixed>
     */
    public static function page(array $filters): array
    {
        $query = self::placed();
        if (isset($filters['search'])) {
            $query->whereRaw("name like ? escape '!'", [Like::contains($filters['search'])]);
        }
        if (isset($filters['extension'])) {
            $query->whereHas('extension', fn (Builder $extension) => $extension->where('key', $filters['extension']));
        }
        if (isset($filters['node'])) {
            $query->whereHas('node', fn (Builder $node) => $node->where('uuid', $filters['node']));
        }
        if (isset($filters['health'])) {
            $query->where('health', $filters['health']);
        }
        if (isset($filters['status'])) {
            if ($filters['status'] === 'paused') {
                $query->whereNot(fn (Builder $device) => $device->monitored());
            } else {
                $query->monitored()->where('status', $filters['status']);
            }
        }

        return [
            'filters' => $filters + array_fill_keys(['search', 'extension', 'node', 'health', 'status'], null),
            'extensions' => Extension::query()->whereIn('id', ExtensionDevice::query()->inScope()->select('extension_id'))
                ->orderBy('name')->get(['key', 'name'])->map(fn (Extension $extension): array => ['value' => $extension->key, 'label' => $extension->name]),
            'nodes' => DevicePages::nodes(),
            'devices' => $query->paginate(25)->appends($filters)->through(fn (ExtensionDevice $device): array => [
                ...self::summary($device), 'extension' => $device->extension->name,
                'node' => $device->node?->name, 'location' => $device->location?->name, 'responsible' => $device->responsible?->name,
            ]),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function hardware(Node $node, bool $links): array
    {
        $devices = self::ordered()->where('node_id', $node->id)->addSelect(['components', 'metrics', 'translations', 'limit_problems'])->get();
        $hardware = [];
        foreach ($devices as $device) {
            $text = DevicePages::summaryText($device);
            $parts = [];
            foreach ($device->components ?? [] as $part) {
                if ($part['health'] !== StorageHealth::Ok->value) {
                    $parts[] = [
                        'label' => $text($part['label']), 'health' => $part['health'],
                        'problem' => $part['problem'] === null ? null : $text($part['problem']),
                    ];
                }
            }
            foreach ($device->limit_problems ?? [] as $problem) {
                $parts[] = ['label' => $text($problem['label']), 'health' => $problem['health'], 'problem' => __('Beyond the limit set for it.')];
            }
            $hardware[] = [
                ...self::summary($device, $links),
                'parts' => $parts,
                'metrics' => array_map(fn (array $metric): array => [
                    'label' => $text($metric['label']), 'value' => $metric['value'], 'unit' => $metric['unit'],
                ], array_slice($device->metrics ?? [], 0, 6)),
            ];
        }

        return $hardware;
    }

    /** @return array<string, mixed>|null */
    public static function dashboard(?Node $node, bool $storages = false): ?array
    {
        $devices = ExtensionDevice::query()->inScope();
        $attention = self::ordered()->needsAttention();
        if ($node !== null) {
            $devices->where('node_id', $node->id);
            $attention->where('node_id', $node->id);
        }
        $counts = $devices->groupBy('health')->selectRaw('health, count(*) as total')->toBase()->pluck('total', 'health')->all();
        if ($counts === []) {
            return null;
        }

        $devices = $attention->limit(5)->get();
        $lost = $storages && $devices->isNotEmpty() ? DeviceStorages::lostOn() : [];

        return [
            'counts' => array_map(intval(...), $counts) + array_fill_keys(array_column(StorageHealth::cases(), 'value'), 0),
            'attention' => $devices->map(fn (ExtensionDevice $device): array => [...self::summary($device), 'lost_storages' => $lost[$device->uuid] ?? []])->all(),
        ];
    }

    public static function enabled(ExtensionDevice $device): bool
    {
        return $device->is_enabled && $device->extension->disabled_at === null && $device->extension->uninstalled_at === null
            && $device->extension->current_version_id !== null;
    }

    /** @return array<string, mixed> */
    public static function summary(ExtensionDevice $device, bool $links = true): array
    {
        return [
            'uuid' => $device->uuid, 'name' => $device->name, 'extension_key' => $links ? $device->extension->key : null,
            'is_enabled' => self::enabled($device), 'status' => $device->status, 'health' => $device->health->value,
            'read_at' => $device->read_at?->toIso8601String(),
        ];
    }
}
