<?php

declare(strict_types=1);

namespace App\Domain\Energy;

use App\Domain\Reports\Reports;
use App\Models\EnergyTariff;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Keep scaled quantities per tariff. Apply each price once, then round
 * only the final rational sums within a currency (ADR 0110).
 *
 * @phpstan-type Amount array{currency: string|null, kwh: string, net: string|null, vat: string|null, gross: string|null}
 */
final class EnergyTotal
{
    /** @var array<int, BigInteger> */
    private array $units = [];

    /** @var array<int, EnergyTariff|null> */
    private array $rates = [];

    /** @var array<string, true> */
    private array $methods = [];

    public int $seconds = 0;

    public bool $gap = false;

    public bool $reset = false;

    public bool $uncertain = false;

    public function add(\stdClass $hour, ?EnergyTariff $rate): void
    {
        $this->gap = $this->gap || $hour->gap;
        $this->reset = $this->reset || $hour->reset;
        $this->uncertain = $this->uncertain || $hour->uncertain;
        $this->methods[$hour->method] = true;
        if ($hour->seconds > 0) {
            $this->seconds += (int) $hour->seconds;
            $id = $rate->id ?? 0;
            $this->rates[$id] = $rate;
            $this->units[$id] = ($this->units[$id] ?? BigInteger::of(0))->plus($hour->kwh_units);
        }
    }

    private function quantity(): BigRational
    {
        $sum = BigInteger::of(0);
        foreach ($this->units as $units) {
            $sum = $sum->plus($units);
        }

        return BigRational::of($sum)->dividedBy(EnergyRecorder::PER_KWH);
    }

    public function kwh(): ?string
    {
        return $this->seconds === 0 ? null : self::decimal($this->quantity());
    }

    /** Enough of the time was measured to say what a month comes to. */
    public function covers(int $elapsed): bool
    {
        return $elapsed > 0 && $this->seconds * 5 >= $elapsed * 4;
    }

    private function projected(?int $monthSeconds): ?BigRational
    {
        return $monthSeconds === null || $this->seconds === 0 ? null : $this->quantity()->multipliedBy($monthSeconds)->dividedBy($this->seconds);
    }

    /**
     * What several devices come to in a month, each from its own hours.
     *
     * @param  array<int, self>  $totals
     */
    public static function projection(array $totals, int $monthSeconds): string
    {
        $sum = BigRational::of(0);
        foreach ($totals as $total) {
            $sum = $sum->plus($total->projected($monthSeconds) ?? 0);
        }

        return self::decimal($sum);
    }

    /** @return array<string, mixed> */
    public function summary(int $elapsed, ?int $monthSeconds = null): array
    {
        $coverage = Reports::percent($this->seconds, $elapsed);

        return [
            'kwh' => $this->kwh(), 'seconds' => $this->seconds, 'coverage' => $coverage,
            'methods' => array_keys($this->methods), 'gap' => $this->gap, 'reset' => $this->reset, 'uncertain' => $this->uncertain,
            'amounts' => $this->amounts(),
            'projection' => ($month = $this->projected($monthSeconds)) !== null && $this->covers($elapsed) ? self::decimal($month) : null,
        ];
    }

    /** @return list<Amount> */
    private function amounts(): array
    {
        $groups = [];
        $zero = BigRational::of(0);
        foreach ($this->units as $id => $units) {
            $rate = $this->rates[$id];
            $currency = $rate->currency ?? '';
            $quantity = BigRational::of($units)->dividedBy(EnergyRecorder::PER_KWH);
            [$kwh, $net, $gross] = $groups[$currency] ?? [$zero, $zero, $zero];
            if ($rate !== null) {
                $cost = $quantity->multipliedBy($rate->price);
                $factor = BigRational::of($rate->vat)->dividedBy(100)->plus(1);
                $net = $net->plus($rate->inclusive ? $cost->dividedBy($factor) : $cost);
                $gross = $gross->plus($rate->inclusive ? $cost : $cost->multipliedBy($factor));
            }
            $groups[$currency] = [$kwh->plus($quantity), $net, $gross];
        }

        $amounts = [];
        foreach ($groups as $code => [$kwh, $net, $gross]) {
            $amounts[] = [
                'currency' => $code === '' ? null : (string) $code, 'kwh' => self::decimal($kwh),
                'net' => $code === '' ? null : self::decimal($net),
                'vat' => $code === '' ? null : self::decimal($gross->minus($net)),
                'gross' => $code === '' ? null : self::decimal($gross),
            ];
        }

        return $amounts;
    }

    private static function decimal(BigRational $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HalfUp);
    }
}
