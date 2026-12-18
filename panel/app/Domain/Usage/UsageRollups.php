<?php

declare(strict_types=1);

namespace App\Domain\Usage;

use App\Models\UsageRollup;
use App\Models\UsageSample;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Rolls samples up into hours and hours into days (docs/adr/0050). Each
 * collection recomputes the current and the previous hour of the servers it
 * sampled, and the days they fall in; rows are upserted, so a repeated run
 * changes nothing.
 */
final class UsageRollups
{
    /** The figures averaged over samples (or weighted by samples, for days). */
    public const array AVERAGED = ['cpu_percent', 'memory_percent', 'net_in_rate', 'net_out_rate', 'disk_read_rate', 'disk_write_rate'];

    private const array UNIQUE = ['server_id', 'resolution', 'starts_at'];

    /**
     * @param  array<int, int>  $serverIds
     */
    public function roll(array $serverIds, ?CarbonInterface $at = null, ?CarbonInterface $since = null): void
    {
        $at = self::local($at ?? now());
        $from = $since ? self::local($since)->startOfHour() : $at->startOfHour()->subHour();
        $until = $at->startOfHour()->addHour();
        $updated = [...self::AVERAGED, 'samples', 'metric_counts', 'in_bytes', 'out_bytes'];

        foreach (array_chunk($serverIds, 100) as $chunk) {
            $hours = UsageSample::query()
                ->whereIn('server_id', $chunk)
                ->where('sampled_at', '>=', $from->utc())
                ->where('sampled_at', '<', $until->utc())
                ->get()
                ->groupBy(fn (UsageSample $sample) => $sample->server_id.'|'.self::local($sample->sampled_at)->startOfHour()->utc()->toDateTimeString())
                ->map(fn ($samples, string $key) => $this->row($key, UsageRollup::HOUR, $samples->map(fn (UsageSample $sample) => [
                    ...$sample->only(self::AVERAGED),
                    'weight' => 1,
                    'counts' => null,
                    'in_bytes' => $sample->net_in_bytes ?? 0,
                    'out_bytes' => $sample->net_out_bytes ?? 0,
                ])->all()))
                ->values()
                ->all();

            if ($hours === []) {
                continue;
            }

            UsageRollup::query()->upsert($hours, self::UNIQUE, $updated);

            for ($day = $from->startOfDay(); $day < $until; $day = $day->addDay()) {
                $this->day($chunk, $day);
            }
        }
    }

    /**
     * Older raw samples may have been pruned. Insert only absent hours from
     * the half-hour archive, preserving existing byte totals and observations.
     *
     * @param  array<int, array<string, float|null>>  $halves  keyed by interval start
     * @return list<int> starts of half-hours actually used
     */
    public function recoverHours(int $serverId, array $halves): array
    {
        if ($halves === []) {
            return [];
        }
        $hours = [];
        foreach ($halves as $time => $figures) {
            $hours[$time - $time % 3600][$time] = $figures;
        }
        $existing = UsageRollup::query()->where('server_id', $serverId)->where('resolution', UsageRollup::HOUR)
            ->whereBetween('starts_at', [CarbonImmutable::createFromTimestampUTC(min(array_keys($hours))), CarbonImmutable::createFromTimestampUTC(max(array_keys($hours)))])
            ->get(['starts_at'])->mapWithKeys(fn (UsageRollup $row) => [$row->starts_at->getTimestamp() => true])->all();
        $rows = [];
        $days = [];
        $used = [];
        foreach (array_diff_key($hours, $existing) as $hour => $items) {
            $start = CarbonImmutable::createFromTimestampUTC($hour);
            $rows[] = $this->row($serverId.'|'.$start->toDateTimeString(), UsageRollup::HOUR, array_values(array_map(
                fn (array $values) => [...$values, 'weight' => 6, 'counts' => null, 'in_bytes' => 0, 'out_bytes' => 0], $items
            )));
            // Days start at local midnight, as roll() writes them.
            $localDay = self::local($start)->startOfDay();
            $days[$localDay->toDateString()] = $localDay;
            array_push($used, ...array_keys($items));
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            UsageRollup::query()->insert($chunk);
        }
        foreach ($days as $day) {
            $this->day([$serverId], $day);
        }

        return $used;
    }

    /** @param array<int, int> $chunk */
    private function day(array $chunk, CarbonImmutable $start): void
    {
        $updated = [...self::AVERAGED, 'samples', 'metric_counts', 'in_bytes', 'out_bytes'];
        $dayKey = $start->utc()->toDateTimeString();

        $days = UsageRollup::query()
            ->whereIn('server_id', $chunk)
            ->where('resolution', UsageRollup::HOUR)
            ->where('starts_at', '>=', $start->utc())
            ->where('starts_at', '<', $start->addDay()->utc())
            ->get()
            ->groupBy(fn (UsageRollup $hour) => $hour->server_id.'|'.$dayKey)
            ->map(fn ($rows, string $key) => $this->row($key, UsageRollup::DAY, $rows->map(fn (UsageRollup $hour) => [
                ...$hour->only(self::AVERAGED),
                'weight' => $hour->samples,
                'counts' => $hour->metric_counts,
                'in_bytes' => $hour->in_bytes,
                'out_bytes' => $hour->out_bytes,
            ])->all()))
            ->values()
            ->all();

        if ($days !== []) {
            UsageRollup::query()->upsert($days, self::UNIQUE, $updated);
        }
    }

    /**
     * The time in the panel's time zone, where hours and days start.
     */
    public static function local(CarbonInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->setTimezone((string) config('app.timezone'));
    }

    /**
     * One rollup row from weighted items: averages over the items that have a value,
     * weighted by each metric's valid observation count, bytes summed.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function row(string $key, string $resolution, array $items): array
    {
        [$serverId, $start] = explode('|', $key, 2);
        $row = [
            'server_id' => (int) $serverId,
            'resolution' => $resolution,
            'starts_at' => $start,
            'samples' => (int) array_sum(array_column($items, 'weight')),
            'in_bytes' => (int) array_sum(array_column($items, 'in_bytes')),
            'out_bytes' => (int) array_sum(array_column($items, 'out_bytes')),
        ];

        $metricCounts = [];

        foreach (self::AVERAGED as $figure) {
            $sum = 0.0;
            $weight = 0;

            foreach ($items as $item) {
                $value = $item[$figure] ?? null;

                if ($value === null) {
                    continue;
                }

                // Historical rollups written before metric_counts fall back to total samples.
                $counts = $item['counts'] ?? null;
                $itemWeight = is_array($counts) && array_key_exists($figure, $counts)
                    ? (int) $counts[$figure]
                    : (int) $item['weight'];

                if ($itemWeight > 0) {
                    $sum += (float) $value * $itemWeight;
                    $weight += $itemWeight;
                }
            }

            $metricCounts[$figure] = $weight;
            $row[$figure] = $weight === 0 ? null : round($sum / $weight, 1);
        }

        $row['metric_counts'] = json_encode($metricCounts, JSON_THROW_ON_ERROR);

        return $row;
    }
}
