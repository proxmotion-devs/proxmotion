<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\StorageHealth;
use App\Models\ExtensionDevice;
use Illuminate\Support\Facades\DB;

/**
 * Limits administrators set for single figures of a device (docs/adr/0109 §15).
 * A figure at or beyond one worsens the health of the device, so the usual alert is raised.
 *
 * @phpstan-import-type Metric from Observation
 *
 * @phpstan-type Limit array{label: string, unit: string, low_critical: float|null, low_warning: float|null, high_warning: float|null, high_critical: float|null}
 * @phpstan-type Problem array{label: string, health: string, side?: string}
 */
final class DeviceLimits
{
    /** From the lowest to the highest a figure may have. */
    public const array BOUNDS = ['low_critical', 'low_warning', 'high_warning', 'high_critical'];

    /** How far, as a share of the limit, a figure has to come back before its problem ends: one that swings around the limit must not alert each time. */
    private const float RETURN = 0.03;

    /**
     * @param  list<Metric>  $metrics
     * @param  array<string, Limit>  $limits
     * @param  array<string, Problem>  $previous
     * @return array<string, Problem> by the key of the figure
     */
    public static function judge(array $metrics, array $limits, array $previous): array
    {
        $figures = array_column($metrics, null, 'key');
        $problems = [];
        foreach ($limits as $key => $limit) {
            $metric = $figures[$key] ?? null;
            if ($metric === null || $metric['unit'] !== $limit['unit']) {
                // A figure that is gone has not recovered.
                if (isset($previous[$key])) {
                    $problems[$key] = $previous[$key];
                }

                continue;
            }
            $before = $previous[$key]['health'] ?? null;
            // Only the end it went beyond has to be left behind by the margin.
            $side = $before === null ? null : $previous[$key]['side'] ?? 'both';
            foreach (['critical' => StorageHealth::Critical, 'warning' => StorageHealth::Warning] as $bound => $health) {
                $already = $health === StorageHealth::Critical && $before !== $health->value ? null : $side;
                $beyond = self::beyond($metric['value'], $limit["low_{$bound}"], $limit["high_{$bound}"], $already);
                if ($beyond !== null) {
                    $problems[$key] = ['label' => $metric['label'], 'health' => $health->value, 'side' => $beyond];
                    break;
                }
            }
        }

        return $problems;
    }

    /** @param array<string, float|null> $bounds all null removes the limits of the figure */
    public function set(ExtensionDevice $device, string $key, array $bounds): bool
    {
        return DB::transaction(function () use ($device, $key, $bounds): bool {
            // The reader judges under the same lock.
            $current = ExtensionDevice::query()->lockForUpdate()->findOrFail($device->id);
            $limits = $current->limits ?? [];
            $figure = array_column($current->metrics ?? [], null, 'key')[$key] ?? $limits[$key] ?? null;
            if ($figure === null) {
                return false;
            }
            unset($limits[$key]);
            if (array_filter($bounds, fn (?float $bound): bool => $bound !== null) !== []) {
                $limits[$key] = ['label' => $figure['label'], 'unit' => $figure['unit'], ...$bounds];
            }
            $current->forceFill(['limits' => $limits === [] ? null : $limits])->save();

            return true;
        });
    }

    private static function beyond(float $value, ?float $low, ?float $high, ?string $already): ?string
    {
        $margin = fn (float $limit, string $side): float => in_array($already, [$side, 'both'], true) ? abs($limit) * self::RETURN : 0.0;

        return match (true) {
            $low !== null && $value <= $low + $margin($low, 'low') => 'low',
            $high !== null && $value >= $high - $margin($high, 'high') => 'high',
            default => null,
        };
    }
}
