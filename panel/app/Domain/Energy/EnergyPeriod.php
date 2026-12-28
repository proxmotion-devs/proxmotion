<?php

declare(strict_types=1);

namespace App\Domain\Energy;

use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final readonly class EnergyPeriod
{
    public const array CHOICES = ['today', 'month', 'cycle', 'last', 'custom'];

    private function __construct(
        public string $period,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public CarbonImmutable $now,
    ) {}

    public static function make(string $period = 'month', ?string $from = null, ?string $to = null): self
    {
        $now = PanelTime::local(now())->startOfSecond();
        $month = $now->startOfMonth();
        $start = match ($period) {
            'today' => $now->startOfDay(),
            'last', 'cycle' => $month->subMonthNoOverflow(),
            'custom' => CarbonImmutable::parse($from, $now->timezone)->startOfDay(),
            default => $month,
        };
        $end = match ($period) {
            'last' => $month,
            'custom' => CarbonImmutable::parse($to, $now->timezone)->addDay()->startOfDay()->min($now),
            default => $now,
        };
        if ($period === 'custom' && ($start->gt($now) || $start->lt($now->subMonthsNoOverflow(24)->startOfDay())
            || $end->gt($start->addMonthsNoOverflow(24)))) {
            throw ValidationException::withMessages(['from' => __('Choose up to 24 months within the retained history.')]);
        }

        return new self($period, $start, $end, $now);
    }

    public function startFor(?int $day): CarbonImmutable
    {
        if ($this->period !== 'cycle') {
            return $this->start;
        }
        $start = $this->now->startOfMonth()->setDay($day ?? 1);

        return $start->gt($this->now) ? $start->subMonthNoOverflow() : $start;
    }

    public function monthSeconds(): ?int
    {
        return $this->period === 'month' ? $this->start->addMonthNoOverflow()->getTimestamp() - $this->start->getTimestamp() : null;
    }
}
