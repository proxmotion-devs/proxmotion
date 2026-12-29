<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Extensions\DeviceInventory;
use App\Domain\Extensions\DevicePages;

/** The last good reading stays visible alongside the status of the latest attempt. */
final class DeviceReport implements Report
{
    public function rules(): array
    {
        return [];
    }

    public function filters(array $input): array
    {
        return [];
    }

    public function filterOptions(): array
    {
        return [];
    }

    public function tables(array $filters): array
    {
        $devices = $figures = [];
        $rows = DeviceInventory::placed()->addSelect(['device', 'metrics', 'translations'])
            ->with(['node.cluster:id,location_id', 'node.cluster.location:id,name'])->get();
        foreach ($rows as $device) {
            $devices[] = [
                'name' => $device->name, 'extension' => $device->extension->name, 'node' => $device->node?->name,
                'location' => $device->node?->cluster->location->name ?? $device->location?->name,
                'health' => $device->health->value, 'status' => DeviceInventory::enabled($device) ? $device->status : 'paused',
                'vendor' => $device->device['vendor'] ?? null, 'model' => $device->device['model'] ?? null,
                'serial' => $device->device['serial'] ?? null, 'firmware' => $device->device['firmware'] ?? null,
                'read_at' => $device->read_at?->toIso8601String(),
            ];
            $text = DevicePages::summaryText($device);
            foreach ($device->metrics ?? [] as $metric) {
                $figures[] = [
                    'device' => $device->name, 'figure' => $text($metric['label']),
                    'value' => $metric['value'], 'unit' => $metric['unit'],
                ];
            }
        }

        return [
            new ReportTable('devices', __('Devices'), null, [
                new ReportColumn('name', __('Name')), new ReportColumn('extension', __('Extension')),
                new ReportColumn('node', __('Node')), new ReportColumn('location', __('Location')),
                new ReportColumn('health', __('Health'), 'device_health'), new ReportColumn('status', __('Status'), 'device_status'),
                new ReportColumn('vendor', __('Manufacturer')), new ReportColumn('model', __('Model')),
                new ReportColumn('serial', __('Serial number')), new ReportColumn('firmware', __('Firmware')),
                new ReportColumn('read_at', __('Last reading'), 'datetime'),
            ], $devices),
            new ReportTable('figures', __('Latest figures'), null, [
                new ReportColumn('device', __('Device')), new ReportColumn('figure', __('Figure')),
                new ReportColumn('value', __('Value'), 'number'), new ReportColumn('unit', __('Unit'), 'device_unit'),
            ], $figures),
        ];
    }
}
