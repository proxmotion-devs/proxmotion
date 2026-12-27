<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Capacity\CapacityForecasts;
use App\Domain\Capacity\Forecast;
use App\Enums\CapacityResource;
use App\Support\Time\PanelTime;

/** When memory, vCPU, storages and IPv4 pools fill up at the pace of the last 90 days (docs/adr/0094 §3). */
final class ForecastReport implements Report
{
    use FiltersByLocation;

    public function rules(): array
    {
        return $this->locationRules();
    }

    public function filters(array $input): array
    {
        return ['location' => $input['location'] ?? null];
    }

    public function filterOptions(): array
    {
        return ['location' => $this->locationOptions()];
    }

    public function tables(array $filters): array
    {
        $locationId = $this->locationId($filters['location']);
        $visible = array_filter(app(CapacityForecasts::class)->visible(), fn (array $row) => $locationId === null || $row['location_id'] === $locationId);

        return array_map(fn (CapacityResource $resource) => $this->table($resource, array_values(array_filter(
            $visible,
            fn (array $row) => $row['forecast']->resource === $resource,
        ))), CapacityResource::cases());
    }

    /** @param list<array{forecast: Forecast, name: string, place: string, location_id: int, url: string}> $found */
    private function table(CapacityResource $resource, array $found): ReportTable
    {
        $unit = in_array($resource, [CapacityResource::Cpu, CapacityResource::Addresses], true) ? 'number' : 'mib';
        $today = PanelTime::local(now());

        $rows = array_map(function (array $row) use ($today, $unit) {
            $forecast = $row['forecast'];

            return [
                'place' => $row['place'],
                'name' => $row['name'],
                'used' => $unit === 'mib' ? (int) round($forecast->used) : round($forecast->used, 1),
                'capacity' => $unit === 'mib' ? (int) floor($forecast->capacity) : round($forecast->capacity, 1),
                'percent' => Reports::percent($forecast->used, $forecast->capacity),
                'per_month' => $forecast->perMonth === null ? null : ($unit === 'mib' ? (int) round($forecast->perMonth) : round($forecast->perMonth, 1)),
                'outlook' => match ($forecast->state) {
                    'insufficient' => (string) __('Not enough data yet'),
                    'full' => (string) __('Full'),
                    'steady' => (string) __('Not growing'),
                    'growing' => $forecast->daysLeft === null ? (string) __('More than 2 years') : (string) __('About :days days', ['days' => (string) $forecast->daysLeft]),
                },
                'full_on' => $forecast->daysLeft === null ? null : $today->addDays($forecast->daysLeft)->toDateString(),
                'confidence' => match ($forecast->confidence) {
                    null => null,
                    'low' => (string) __('Low'),
                    'medium' => (string) __('Medium'),
                    'high' => (string) __('High'),
                },
                'days_measured' => $forecast->samples,
            ];
        }, $found);

        return new ReportTable(
            $resource->value,
            (string) __($resource->label()),
            match ($resource) {
                CapacityResource::Memory => (string) __('An estimate from the last 90 days, not a promise: it assumes the growth goes on as it was. The panel measures once a day and needs at least :days days between its first and last measurement.', ['days' => (string) Forecast::MIN_SPAN]),
                CapacityResource::DiskUsed => (string) __('What Proxmox reports as used, against the real size of the storage. Backup storages are listed here too.'),
                CapacityResource::Addresses => (string) __('Assigned, held and reserved addresses of each IPv4 pool.'),
                default => null,
            },
            [
                new ReportColumn('place', $resource === CapacityResource::Addresses ? __('Location') : __('Cluster')),
                new ReportColumn('name', match ($resource) {
                    CapacityResource::Addresses => __('Pool'),
                    CapacityResource::Memory, CapacityResource::Cpu => __('Node'),
                    default => __('Storage'),
                }),
                new ReportColumn('used', __('Now'), $unit),
                new ReportColumn('capacity', __('Capacity'), $unit),
                new ReportColumn('percent', __('Used %'), 'percent'),
                new ReportColumn('per_month', __('Change per month'), $unit),
                new ReportColumn('outlook', __('Full in')),
                new ReportColumn('full_on', __('Full on')),
                new ReportColumn('confidence', __('Confidence')),
                new ReportColumn('days_measured', __('Days measured'), 'number'),
            ],
            $rows,
        );
    }
}
