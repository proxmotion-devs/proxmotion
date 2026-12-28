<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Energy\EnergyOverview;
use App\Domain\Energy\EnergyPeriod;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

final class EnergyReport implements Report
{
    public function rules(): array
    {
        return ['period' => ['nullable', 'string', Rule::in(array_column($this->months(), 'value'))]];
    }

    public function filters(array $input): array
    {
        return ['period' => $input['period'] ?? $this->months()[0]['value']];
    }

    public function filterOptions(): array
    {
        return ['period' => ['label' => __('Month'), 'all' => null, 'options' => $this->months()]];
    }

    public function tables(array $filters): array
    {
        $start = CarbonImmutable::parse((string) $filters['period'], PanelTime::zone());
        $period = EnergyPeriod::make('custom', $start->toDateString(), $start->endOfMonth()->toDateString());

        return [new ReportTable('energy', __('Energy'), __('Daily consumption and cost per device in the panel time zone.'), [
            new ReportColumn('day', __('Day')), new ReportColumn('device', __('Device')),
            new ReportColumn('node', __('Node')), new ReportColumn('location', __('Location')),
            new ReportColumn('kwh', __('Energy (kWh)')), new ReportColumn('currency', __('Currency')),
            new ReportColumn('net', __('Net')), new ReportColumn('vat', __('VAT')), new ReportColumn('gross', __('Gross')),
            new ReportColumn('coverage', __('Coverage'), 'percent'), new ReportColumn('measured', __('Measured'), 'boolean'),
            new ReportColumn('estimated', __('Estimated'), 'boolean'), new ReportColumn('gap', __('Gap'), 'boolean'),
            new ReportColumn('reset', __('Counter reset'), 'boolean'), new ReportColumn('uncertain', __('Uncertain allocation'), 'boolean'),
        ], (new EnergyOverview)->report($period))];
    }

    /** @return list<array{value: string, label: string}> */
    private function months(): array
    {
        $start = PanelTime::local(now())->startOfMonth();

        return array_map(function (int $offset) use ($start): array {
            $month = $start->subMonthsNoOverflow($offset);

            return ['value' => $month->toDateString(), 'label' => $month->format('Y-m')];
        }, range(0, 23));
    }
}
