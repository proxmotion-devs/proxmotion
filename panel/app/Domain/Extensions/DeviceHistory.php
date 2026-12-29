<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Energy\EnergyRecorder;
use App\Models\ExtensionDevice;
use App\Models\ExtensionReading;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The figures of a device over time (docs/adr/0109 §9): each reading, and the
 * hour and the day it belongs to, rolled up as it is written.
 *
 * @phpstan-import-type Metric from Observation
 */
final class DeviceHistory
{
    /** What each range shows: the resolution and its days. */
    public const array RANGES = [
        'day' => [ExtensionReading::RAW, 1], 'week' => [ExtensionReading::HOUR, 7],
        'month' => [ExtensionReading::HOUR, 30], 'year' => [ExtensionReading::DAY, 365],
    ];

    /**
     * Call it in the transaction that holds the device's row.
     *
     * @param  list<Metric>  $metrics
     */
    public function record(ExtensionDevice $device, array $metrics, CarbonInterface $at, ?int $interval = null): void
    {
        if ($metrics === []) {
            return;
        }
        $values = array_column($metrics, 'value', 'key');
        $at = CarbonImmutable::instance($at)->utc()->startOfSecond();
        $raw = $this->row($device, ExtensionReading::RAW, $at);
        if ($raw->exists) {
            return; // Counted already.
        }
        // An object even when its keys are numbers: series() asks for members.
        $raw->forceFill(['figures' => (object) $values])->save();

        (new EnergyRecorder)->record($device, $metrics, $at, $interval);

        foreach ([ExtensionReading::HOUR => $at->startOfHour(), ExtensionReading::DAY => PanelTime::local($at)->startOfDay()->utc()] as $resolution => $start) {
            $row = $this->row($device, $resolution, $start);
            $figures = $row->exists ? $row->figures : [];
            foreach ($values as $key => $value) {
                [$count, $average, $lowest, $highest] = $figures[$key] ?? [0, 0.0, $value, $value];
                $figures[$key] = [$count + 1, $average + ($value - $average) / ($count + 1), min($lowest, $value), max($highest, $value)];
            }
            $row->forceFill(['figures' => (object) $figures])->save();
        }
    }

    /**
     * One metric over a range, oldest first; what was not read is left out.
     *
     * @param  key-of<self::RANGES>  $range
     * @return list<array{time: string, value: float, low: float, high: float}>
     */
    public function series(ExtensionDevice $device, string $metric, string $range): array
    {
        [$resolution, $days] = self::RANGES[$range];
        // Only this metric leaves the database: a row may hold hundreds.
        $rows = ExtensionReading::query()->toBase()->where('extension_device_id', $device->id)->where('resolution', $resolution)
            ->where('starts_at', '>=', now()->subDays($days))->orderBy('starts_at')
            ->select('starts_at')->selectRaw('json_extract(figures, ?) as figure', ['$."'.addcslashes($metric, '"\\').'"'])->get();
        $points = [];
        foreach ($rows as $row) {
            $figure = is_string($row->figure) ? json_decode($row->figure, true) : $row->figure;
            if (! is_numeric($figure) && ! is_array($figure)) {
                continue;
            }
            [$value, $low, $high] = is_array($figure) ? [$figure[1], $figure[2], $figure[3]] : [$figure, $figure, $figure];
            $points[] = ['time' => CarbonImmutable::parse((string) $row->starts_at, 'UTC')->toIso8601String(), 'value' => (float) $value, 'low' => (float) $low, 'high' => (float) $high];
        }

        return $points;
    }

    private function row(ExtensionDevice $device, string $resolution, CarbonImmutable $start): ExtensionReading
    {
        $key = ['extension_device_id' => $device->id, 'resolution' => $resolution, 'starts_at' => $start];

        return ExtensionReading::query()->where($key)->first() ?? (new ExtensionReading)->forceFill($key);
    }
}
