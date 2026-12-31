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

    /** Whether the device answered, 100 or 0: no extension may send a figure of this name. */
    public const string ANSWERED = 'panel.answered';

    private const array AVAILABILITY = ['day' => 1, 'week' => 7, 'month' => 30];

    /**
     * Call it in the transaction that holds the device's row.
     *
     * @param  list<Metric>  $metrics
     */
    public function record(ExtensionDevice $device, array $metrics, CarbonInterface $at, ?int $interval = null): void
    {
        $at = CarbonImmutable::instance($at)->utc()->startOfSecond();
        if ($this->write($device, [...array_column($metrics, 'value', 'key'), self::ANSWERED => 100.0], $at)) {
            (new EnergyRecorder)->record($device, $metrics, $at, $interval);
        }
    }

    /** The device did not answer; its other figures get a gap. Call it like record(). */
    public function missed(ExtensionDevice $device, CarbonInterface $at): void
    {
        $this->write($device, [self::ANSWERED => 0.0], CarbonImmutable::instance($at)->utc()->startOfSecond());
    }

    /** @param array<array-key, float> $values */
    private function write(ExtensionDevice $device, array $values, CarbonImmutable $at): bool
    {
        $raw = $this->row($device, ExtensionReading::RAW, $at);
        if ($raw->exists) {
            return false; // Counted already.
        }
        // An object even when its keys are numbers: series() asks for members.
        $raw->forceFill(['figures' => (object) $values])->save();

        foreach ([ExtensionReading::HOUR => $at->startOfHour(), ExtensionReading::DAY => PanelTime::local($at)->startOfDay()->utc()] as $resolution => $start) {
            $row = $this->row($device, $resolution, $start);
            $figures = $row->exists ? $row->figures : [];
            foreach ($values as $key => $value) {
                [$count, $average, $lowest, $highest] = $figures[$key] ?? [0, 0.0, $value, $value];
                $figures[$key] = [$count + 1, $average + ($value - $average) / ($count + 1), min($lowest, $value), max($highest, $value)];
            }
            $row->forceFill(['figures' => (object) $figures])->save();
        }

        return true;
    }

    /**
     * How many of its readings a device answered, in per cent; null without a reading.
     *
     * @return array{day: float|null, week: float|null, month: float|null}
     */
    public function availability(ExtensionDevice $device): array
    {
        $sums = array_fill_keys(array_keys(self::AVAILABILITY), [0, 0.0]);
        $now = CarbonImmutable::instance(now())->utc()->startOfSecond();
        $starts = array_map(fn (int $days) => $now->subDays($days), self::AVAILABILITY);
        $readings = ExtensionReading::query()->toBase()->where('extension_device_id', $device->id)
            ->selectRaw("json_extract(figures, '$.\"panel.answered\"') as figure");
        $rows = (clone $readings)->where('resolution', ExtensionReading::HOUR)
            ->where('starts_at', '>=', $starts['month'])->addSelect('starts_at')->selectRaw('null as boundary');

        // The first hour can straddle the cutoff. Use individual readings only
        // for that slice. Longer ranges already include the whole hour.
        foreach ($starts as $range => $from) {
            if (! $from->isStartOfHour()) {
                $rows->unionAll((clone $readings)->where('resolution', ExtensionReading::RAW)
                    ->where('starts_at', '>=', $from)->where('starts_at', '<', $from->startOfHour()->addHour())
                    ->addSelect('starts_at')->selectRaw('? as boundary', [$range]));
            }
        }
        foreach ($rows->get() as $row) {
            $figure = json_decode((string) $row->figure, true);
            if ($figure === null) {
                continue; // Read before this was counted.
            }
            $start = CarbonImmutable::parse((string) $row->starts_at, 'UTC');
            foreach ($starts as $range => $from) {
                if ($row->boundary === $range && is_numeric($figure)) {
                    $sums[$range] = [$sums[$range][0] + 1, $sums[$range][1] + (float) $figure];
                } elseif (is_array($figure) && $start->greaterThanOrEqualTo($from)) {
                    $sums[$range] = [$sums[$range][0] + $figure[0], $sums[$range][1] + $figure[0] * $figure[1]];
                }
            }
        }

        // Rounded down: a device that missed a reading never shows 100.
        return array_map(fn (array $sum): ?float => $sum[0] === 0 ? null : floor(round($sum[1] / $sum[0] * 100, 6)) / 100, $sums);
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
