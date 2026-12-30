<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

use App\Enums\CapacityResource;
use App\Models\CapacitySample;
use App\Models\IpPool;
use App\Models\Node;
use App\Models\Storage;
use App\Support\Time\PanelTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Forecasts from the last 90 days of the capacity history (docs/adr/0094 §3),
 * kept in the cache for an hour because the alerts of every page read them.
 */
final class CapacityForecasts
{
    private const string CACHE_KEY = 'capacity.forecasts';

    private const int DAYS = 90;

    /** Older last values are of something that is gone or could not be read lately. */
    private const int STALE_DAYS = 7;

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * What the current administrator may see, with names.
     *
     * @return list<array{forecast: Forecast, name: string, place: string, location_id: int, url: string}>
     */
    public function visible(): array
    {
        $forecasts = $this->all();
        $ids = fn (CapacityResource ...$resources): array => array_values(array_unique(array_map(
            fn (Forecast $forecast) => $forecast->subjectId,
            array_filter($forecasts, fn (Forecast $forecast) => in_array($forecast->resource, $resources, true)),
        )));
        $nodes = Node::query()->inScope()->whereIn('id', $ids(CapacityResource::Memory, CapacityResource::Cpu))->with('cluster:id,name,location_id')->get()->keyBy('id');
        $storages = self::storages($ids(CapacityResource::DiskBooked, CapacityResource::DiskUsed));
        $pools = IpPool::query()->inScope()->whereIn('id', $ids(CapacityResource::Addresses))->with('location:id,name')->get()->keyBy('id');
        $rows = [];

        foreach ($forecasts as $forecast) {
            $row = match ($forecast->resource) {
                CapacityResource::Memory, CapacityResource::Cpu => self::nodeRow($forecast, $nodes->get($forecast->subjectId)),
                CapacityResource::DiskBooked, CapacityResource::DiskUsed => self::storageRow($forecast, $storages->get($forecast->subjectId)),
                CapacityResource::Addresses => self::poolRow($forecast, $pools->get($forecast->subjectId)),
            };

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        usort($rows, fn (array $a, array $b) => [self::urgency($a['forecast']), $a['place'], $a['name']] <=> [self::urgency($b['forecast']), $b['place'], $b['name']]);

        return $rows;
    }

    /**
     * By the id their samples carry. A shared one is kept under the row of one node: whoever
     * sees another node that uses it sees it through that node's row.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Storage>
     */
    private static function storages(array $ids): Collection
    {
        $visible = Storage::query()->inScope()->whereIn('id', $ids)->with('node.cluster:id,name,location_id')->get()->keyBy('id');
        $hidden = Storage::query()->whereIn('id', array_values(array_diff($ids, $visible->keys()->all())))->where('is_shared', true)->with('node:id,cluster_id')->get();

        if ($hidden->isEmpty()) {
            return $visible;
        }

        $others = Storage::query()->inScope()->where('is_shared', true)->whereIn('name', $hidden->pluck('name')->unique()->values()->all())
            ->whereHas('node')->with('node.cluster:id,name,location_id')->orderBy('id')->get();

        foreach ($hidden as $storage) {
            $other = $others->first(fn (Storage $one): bool => $one->name === $storage->name && $one->node->cluster_id === $storage->node->cluster_id);

            if ($other !== null) {
                $visible->put($storage->id, $other);
            }
        }

        return $visible;
    }

    /** @return list<Forecast> */
    private function all(): array
    {
        /** @var list<array{0: string, 1: int, 2: list<array{day: int, used: float, capacity: float}>}> $series */
        $series = Cache::remember(self::CACHE_KEY, 3600, function (): array {
            $today = PanelTime::local(now())->startOfDay();
            $grouped = [];
            $shared = CapacityHistory::sharedStorages();
            $disks = [CapacityResource::DiskBooked->value, CapacityResource::DiskUsed->value];

            foreach (CapacitySample::query()->where('day', '>=', $today->subDays(self::DAYS)->toDateString())
                ->orderBy('day')->orderByDesc('subject_id')->toBase()->select(['day', 'resource', 'subject_id', 'used', 'capacity'])->cursor() as $sample) {
                $subject = (int) $sample->subject_id;
                $subject = in_array($sample->resource, $disks, true) ? $shared[$subject] ?? $subject : $subject;
                $key = "{$sample->resource}:{$subject}";
                $grouped[$key] ??= [(string) $sample->resource, $subject, []];
                $day = intdiv(Carbon::parse(substr((string) $sample->day, 0, 10), 'UTC')->getTimestamp(), 86400);
                // A shared storage counts once a day: the standing row, the lowest id, comes last.
                $grouped[$key][2][$day] = [
                    'day' => $day,
                    'used' => (float) $sample->used,
                    'capacity' => (float) $sample->capacity,
                ];
            }

            $oldest = intdiv(Carbon::parse($today->toDateString(), 'UTC')->getTimestamp(), 86400) - self::STALE_DAYS;

            $grouped = array_map(fn (array $one): array => [$one[0], $one[1], array_values($one[2])], $grouped);

            return array_values(array_filter($grouped, fn (array $one) => $one[2][count($one[2]) - 1]['day'] >= $oldest));
        });

        return array_map(fn (array $one) => Forecast::of(CapacityResource::from($one[0]), $one[1], $one[2]), $series);
    }

    /** Full first, then the ones that fill up soonest. */
    private static function urgency(Forecast $forecast): int
    {
        return match ($forecast->state) {
            'full' => -1,
            'growing' => $forecast->daysLeft ?? Forecast::HORIZON + 1,
            'steady' => Forecast::HORIZON + 2,
            'insufficient' => Forecast::HORIZON + 3,
        };
    }

    /** @return array{forecast: Forecast, name: string, place: string, location_id: int, url: string}|null */
    private static function nodeRow(Forecast $forecast, ?Node $node): ?array
    {
        return $node === null ? null : ['forecast' => $forecast, 'name' => $node->name, 'place' => $node->cluster->name, 'location_id' => $node->cluster->location_id, 'url' => route('admin.nodes.show', $node)];
    }

    /** @return array{forecast: Forecast, name: string, place: string, location_id: int, url: string}|null */
    private static function storageRow(Forecast $forecast, ?Storage $storage): ?array
    {
        return $storage === null ? null : [
            'forecast' => $forecast,
            'name' => $storage->name,
            'place' => $storage->is_shared ? $storage->node->cluster->name : "{$storage->node->cluster->name} · {$storage->node->name}",
            'location_id' => $storage->node->cluster->location_id,
            'url' => route('admin.nodes.show', $storage->node),
        ];
    }

    /** @return array{forecast: Forecast, name: string, place: string, location_id: int, url: string}|null */
    private static function poolRow(Forecast $forecast, ?IpPool $pool): ?array
    {
        return $pool === null ? null : ['forecast' => $forecast, 'name' => $pool->name, 'place' => $pool->location->name, 'location_id' => $pool->location_id, 'url' => route('admin.ip-pools.show', $pool)];
    }
}
