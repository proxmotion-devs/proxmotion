<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

use App\Enums\CapacityResource;

/** When one node, storage or IPv4 pool is full if it keeps growing as it did (docs/adr/0094 §3). */
final readonly class Forecast
{
    /** Measured days a forecast needs, and the days between the first and the last of them. */
    public const int MIN_SAMPLES = 7;

    public const int MIN_SPAN = 14;

    /** A longer look ahead says nothing useful. */
    public const int HORIZON = 730;

    /**
     * @param  'insufficient'|'full'|'steady'|'growing'  $state
     * @param  'low'|'medium'|'high'|null  $confidence  null without enough data
     */
    private function __construct(
        public CapacityResource $resource,
        public int $subjectId,
        public float $used,
        public float $capacity,
        public int $samples,
        public string $state,
        public ?string $confidence,
        public ?float $perMonth,
        public ?int $daysLeft,
    ) {}

    /**
     * A straight line through the daily values (least squares). It assumes
     * the past goes on; it promises nothing.
     *
     * @param  list<array{day: int, used: float, capacity: float}>  $points  by day number, oldest first; at least one
     */
    public static function of(CapacityResource $resource, int $subjectId, array $points): self
    {
        $last = $points[count($points) - 1];
        $samples = count($points);
        $span = $last['day'] - $points[0]['day'];
        $full = $last['used'] >= $last['capacity'];

        if ($samples < self::MIN_SAMPLES || $span < self::MIN_SPAN) {
            return new self($resource, $subjectId, $last['used'], $last['capacity'], $samples, $full ? 'full' : 'insufficient', null, null, null);
        }

        $meanX = array_sum(array_column($points, 'day')) / $samples;
        $meanY = array_sum(array_column($points, 'used')) / $samples;
        $xx = $xy = $yy = 0.0;

        foreach ($points as $point) {
            $dx = $point['day'] - $meanX;
            $dy = $point['used'] - $meanY;
            $xx += $dx * $dx;
            $xy += $dx * $dy;
            $yy += $dy * $dy;
        }

        $slope = $xy / $xx;
        // How well the line explains the values; a constant is explained fully.
        $fit = $yy <= 0.0 ? 1.0 : ($xy * $xy) / ($xx * $yy);
        // Less than a thousandth of the capacity a month is no growth.
        $growing = $slope * 30 >= $last['capacity'] / 1000;
        $confidence = match (true) {
            $span >= 60 && $samples >= 45 && ($fit >= 0.8 || ! $growing) => 'high',
            $span >= 30 && $samples >= 20 && ($fit >= 0.5 || ! $growing) => 'medium',
            default => 'low',
        };
        $days = $growing && ! $full ? (int) ceil(($last['capacity'] - $last['used']) / $slope) : null;

        return new self(
            $resource, $subjectId, $last['used'], $last['capacity'], $samples,
            $full ? 'full' : ($growing ? 'growing' : 'steady'),
            $confidence,
            $slope * 30,
            $days !== null && $days <= self::HORIZON ? $days : null,
        );
    }
}
