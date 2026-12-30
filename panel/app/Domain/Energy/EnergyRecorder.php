<?php

declare(strict_types=1);

namespace App\Domain\Energy;

use App\Domain\Extensions\DevicePages;
use App\Domain\Extensions\Observation;
use App\Models\ExtensionDevice;
use App\Support\Time\PanelTime;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Called once for each accepted raw reading while DeviceReader holds the device.
 * Input precision is one billionth of a watt or kWh. A scaled kWh contains
 * 2 × 3,600,000 × 10^9 units so a trapezoid always has integral area.
 *
 * @phpstan-import-type Metric from Observation
 */
final class EnergyRecorder
{
    public const int PER_KWH = 7_200_000_000_000_000;

    private const array AUTO = ['energy.consumed_kwh' => 'kwh', 'power.input_watts' => 'watt'];

    public const array BOUNDARY = [
        'energy_at' => null, 'energy_key' => null, 'energy_unit' => null, 'energy_version' => null, 'energy_value' => null,
    ];

    /** @return list<Metric> */
    public static function candidates(ExtensionDevice $device): array
    {
        return array_values(array_filter($device->metrics ?? [], fn (array $m): bool => in_array($m['unit'], ['watt', 'kwh'], true)));
    }

    /**
     * Prefix explicit choices so even figures called "auto" or "none" work.
     *
     * @param  list<Metric>  $metrics
     * @return Metric|null
     */
    public static function selected(string $choice, array $metrics): ?array
    {
        $byKey = array_column($metrics, null, 'key');
        if ($choice === 'auto') {
            foreach (self::AUTO as $key => $unit) {
                if (($byKey[$key]['unit'] ?? null) === $unit) {
                    return $byKey[$key];
                }
            }

            return null;
        }

        $metric = str_starts_with($choice, '@') ? ($byKey[substr($choice, 1)] ?? null) : null;

        return $metric !== null && in_array($metric['unit'], ['kwh', 'watt'], true) ? $metric : null;
    }

    /** @param list<Metric> $metrics */
    public function record(ExtensionDevice $device, array $metrics, CarbonImmutable $at, ?int $interval): void
    {
        $metric = self::selected($device->energy_source ?? 'auto', $metrics);
        $previous = $device->energy_at?->getTimestamp();
        $end = $at->getTimestamp();
        if ($metric === null || $metric['value'] < 0 || ($previous !== null && $end <= $previous)) {
            return;
        }

        $version = $device->extension->current_version_id;
        $value = BigInteger::of(BigDecimal::of(json_encode($metric['value'], JSON_THROW_ON_ERROR))
            ->multipliedBy(1_000_000_000)->toScale(0, RoundingMode::HalfUp));

        if ($previous !== null && $device->energy_key === $metric['key'] && $device->energy_unit === $metric['unit']
            && $device->energy_version === $version && $device->energy_value !== null) {
            $before = BigInteger::of($device->energy_value);
            $counter = $metric['unit'] === 'kwh';
            $interval ??= DevicePages::manifest($device->extension)->intervalSeconds ?? 300;
            $gap = $end - $previous > 3 * $interval;
            $reset = $counter && $value->isLessThan($before);
            $units = $counter
                ? $value->minus($before)->multipliedBy(7_200_000)
                : $value->plus($before)->multipliedBy($end - $previous);

            $this->split($device, $previous, $end, $units, $counter, $gap, $reset);
        }

        $device->forceFill([
            'energy_at' => $at, 'energy_value' => (string) $value, 'energy_version' => $version,
            'energy_unit' => $metric['unit'], 'energy_key' => $metric['key'],
        ])->save();
    }

    private function split(ExtensionDevice $device, int $from, int $end, BigInteger $units, bool $counter, bool $gap, bool $reset): void
    {
        $id = $device->id;
        $location = $device->node?->cluster->location_id ?? $device->location_id;
        $method = $counter ? 'measured' : 'estimated';
        $covered = ! $reset && ($counter || ! $gap);
        $start = max($from, now()->subMonthsNoOverflow(24)->startOfHour()->getTimestamp());
        $zone = PanelTime::zone();
        $rows = [];
        $allocated = $units->multipliedBy($start - $from)->quotient($end - $from);
        for ($time = $start; $time < $end; $time = $next) {
            $instant = CarbonImmutable::createFromTimestampUTC($time);
            $hour = $instant->startOfHour();
            // A local midnight can fall inside a UTC hour (e.g. Asia/Kolkata).
            $day = $instant->setTimezone($zone)->startOfDay();
            $bucket = $hour->max($day->utc())->toDateTimeString();
            $next = min($end, $hour->getTimestamp() + 3600, $day->addDay()->startOfDay()->getTimestamp());

            // Only the opening bucket can contain an earlier interval. Split
            // cumulative amounts so the final piece absorbs every remainder.
            $key = ['extension_device_id' => $id, 'starts_at' => $bucket, 'method' => $method];
            $old = $time === $start ? DB::table('energy_hours')->where($key)->first() : null;
            $through = $units->multipliedBy($next - $from)->quotient($end - $from);
            $rows[] = [
                ...$key,
                'kwh_units' => (string) BigInteger::of($old->kwh_units ?? 0)->plus($covered ? $through->minus($allocated) : 0),
                'seconds' => ($old->seconds ?? 0) + ($covered ? $next - $time : 0),
                'gap' => $gap || ($old->gap ?? false), 'reset' => $reset || ($old->reset ?? false),
                'uncertain' => ($covered && $gap) || ($old->uncertain ?? false),
                // The hour a device is moved in stays with the place it began in.
                'node_id' => $old === null ? $device->node_id : $old->node_id, 'location_id' => $old === null ? $location : $old->location_id,
            ];
            $allocated = $through;
            if (count($rows) === 100 || $next === $end) {
                DB::table('energy_hours')->upsert($rows, ['extension_device_id', 'starts_at', 'method']);
                $rows = [];
            }
        }
    }
}
