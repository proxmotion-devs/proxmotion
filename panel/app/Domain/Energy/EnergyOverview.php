<?php

declare(strict_types=1);

namespace App\Domain\Energy;

use App\Domain\Extensions\DeviceInventory;
use App\Domain\Extensions\DevicePages;
use App\Models\EnergyHour;
use App\Models\ExtensionDevice;
use App\Models\Location;
use App\Models\Node;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;

/** The same scoped hours, calendar and prices on the page, node and export. */
final class EnergyOverview
{
    /** @return array<string, mixed> */
    public function page(EnergyPeriod $period, bool $manage): array
    {
        $result = $this->read($period, manage: $manage);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $devices = new LengthAwarePaginator(
            array_slice($result['devices'], ($page - 1) * 25, 25), count($result['devices']), 25, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );

        return [
            'filters' => [
                'period' => $period->period, 'from' => $period->start->toDateString(),
                'to' => $period->end->subSecond()->max($period->start)->toDateString(),
            ],
            'today' => $period->now->toDateString(), 'timezone' => $period->now->timezoneName,
            'summary' => $result['summary'], 'daily' => $result['daily'], 'devices' => $devices->withQueryString(),
            'editor' => $manage ? Tariffs::editor() : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function node(Node $node): ?array
    {
        $result = $this->read(EnergyPeriod::make(), $node);

        return $result['devices'] === [] ? null : $result['summary'];
    }

    /** @return list<array<string, string|int|float|bool|null>> */
    public function report(EnergyPeriod $period): array
    {
        return $this->read($period, report: true)['rows'];
    }

    /**
     * @return array{devices: list<array<string, mixed>>, summary: array<string, mixed>, daily: list<array<string, mixed>>, rows: list<array<string, string|int|float|bool|null>>}
     */
    private function read(EnergyPeriod $period, ?Node $node = null, bool $manage = false, bool $report = false): array
    {
        $devices = DeviceInventory::placed()->addSelect(['metrics', 'energy_source', 'energy_at', 'translations'])
            ->with(['node.cluster:id,location_id', 'node.cluster.location:id,name'])
            // A device that stood there for a part of the time counts with that part.
            ->when($node !== null, fn ($q) => $q->where(fn ($q) => $q->where('node_id', $node?->id)
                ->orWhereIn('id', EnergyHour::query()->where('node_id', $node?->id)->where('starts_at', '>=', $period->start->utc())->select('extension_device_id'))))
            ->get()->keyBy('id');
        $rates = new Tariffs;
        $starts = $totals = $days = $byDevice = [];
        $end = $period->end->getTimestamp();
        $all = new EnergyTotal;
        foreach ($devices as $device) {
            $location = $device->node?->cluster->location_id ?? $device->location_id;
            $current = $rates->at($device->node_id, $location, $period->now->getTimestamp());
            $starts[$device->id] = $period->startFor($current?->billing_day);
        }

        $places = [];
        $hours = EnergyHour::query()->inScope()->when($node !== null, fn ($q) => $q->where('node_id', $node?->id))->whereIntegerInRaw('extension_device_id', $devices->modelKeys())
            ->where('starts_at', '>=', $period->start->utc())->where('starts_at', '<', $period->end->utc())
            ->orderBy('starts_at')->orderBy('extension_device_id')->toBase()->cursor();
        $zone = $period->now->timezone;
        foreach ($hours as $hour) {
            $id = (int) $hour->extension_device_id;
            $at = CarbonImmutable::parse($hour->starts_at, 'UTC');
            if ($at->lt($starts[$id])) {
                continue;
            }
            $date = $at->setTimezone($zone)->toDateString();
            $rate = $rates->at($hour->node_id, $hour->location_id, $at->getTimestamp());
            if ($report) {
                $places[$id][$date] = [$hour->node_id, $hour->location_id];
                ($byDevice[$id][$date] ??= new EnergyTotal)->add($hour, $rate);
            } else {
                ($totals[$id] ??= new EnergyTotal)->add($hour, $rate);
                ($days[$date] ??= new EnergyTotal)->add($hour, $rate);
                $all->add($hour, $rate);
            }
        }

        $seen = array_merge(...array_map(array_values(...), array_values($places)));
        // Where it stood before may be outside what the administrator sees.
        $nodeNames = Node::withTrashed()->inScope()->whereKey(array_unique(array_filter(array_column($seen, 0))))->pluck('name', 'id');
        $locationNames = Location::query()->inScope()->whereKey(array_unique(array_filter(array_column($seen, 1))))->pluck('name', 'id');
        $rows = $list = $daily = [];
        $elapsed = 0;
        $last = null;
        $first = $period->end;
        foreach ($devices as $device) {
            $id = $device->id;
            $identity = [
                'device' => $device->name, 'node' => $device->node?->name,
                'location' => $device->node?->cluster->location->name ?? $device->location?->name,
            ];
            if ($report) {
                foreach ($byDevice[$id] ?? [] as $date => $total) {
                    $day = CarbonImmutable::parse($date, $zone);
                    $length = min($end, $day->addDay()->startOfDay()->getTimestamp()) - $day->getTimestamp();
                    $summary = $total->summary($length);
                    [$at, $location] = $places[$id][$date];
                    $place = ['node' => $nodeNames[$at] ?? null, 'location' => $locationNames[$location] ?? null];
                    foreach ($summary['amounts'] ?: [['kwh' => null]] as $amount) {
                        $rows[] = [...$identity, ...$place] + ['day' => $date, 'coverage' => $summary['coverage'],
                            'measured' => in_array('measured', $summary['methods'], true),
                            'estimated' => in_array('estimated', $summary['methods'], true),
                            'gap' => $total->gap, 'reset' => $total->reset, 'uncertain' => $total->uncertain,
                        ] + $amount;
                    }
                }

                continue;
            }
            $candidates = EnergyRecorder::candidates($device);
            if ($candidates === [] && $device->energy_source === 'auto' && $device->energy_at === null && ! isset($totals[$id])) {
                continue;
            }
            $selected = EnergyRecorder::selected($device->energy_source, $candidates);
            $start = $starts[$id];
            $seconds = $end - $start->getTimestamp();
            if ($selected !== null || isset($totals[$id]) || $device->energy_at !== null || str_starts_with($device->energy_source, '@')) {
                $elapsed += $seconds;
                $first = $first->min($start);
            }
            if ($device->energy_at !== null && ($last === null || $device->energy_at->gt($last))) {
                $last = $device->energy_at;
            }
            $list[] = $identity + [
                'uuid' => $device->uuid, 'from' => $start->toDateString(),
                'source' => $device->energy_source, 'figure' => $selected['key'] ?? null,
                'choices' => $manage ? self::choices($device) : [],
                'last' => $device->energy_at?->toIso8601String(),
            ] + ($totals[$id] ?? new EnergyTotal)->summary($seconds, $period->monthSeconds());
        }
        if (! $report && $node === null) {
            for ($day = $first; $day->lt($period->end); $day = $day->addDay()->startOfDay()) {
                $date = $day->toDateString();
                $daily[] = ['date' => $date, 'kwh' => isset($days[$date]) ? $days[$date]->kwh() : null];
            }
        }

        $month = $period->monthSeconds();

        return [
            'devices' => $list, 'daily' => $daily, 'rows' => $rows,
            'summary' => ['projection' => $month !== null && $all->covers($elapsed) ? EnergyTotal::projection($totals, $month) : null] + $all->summary($elapsed) + ['last' => $last?->toIso8601String()],
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function choices(ExtensionDevice $device): array
    {
        $text = DevicePages::summaryText($device);

        return array_map(fn (array $m): array => [
            'value' => '@'.$m['key'], 'label' => $text($m['label']).' · '.$m['key'].' ('.($m['unit'] === 'watt' ? 'W' : 'kWh').')',
        ], EnergyRecorder::candidates($device));
    }
}
