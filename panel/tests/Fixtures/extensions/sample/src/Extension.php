<?php

declare(strict_types=1);

namespace Example\Sensors;

use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;
use Proxmotion\Extension\DeviceExtension;
use Proxmotion\Extension\Observation;

final class Extension implements DeviceExtension
{
    public function collect(Device $device): Observation
    {
        $path = '/redfish/v1/Chassis/'.rawurlencode((string) $device->settings['chassis']);
        $chassis = $device->json($path) ?? throw new CollectFailed('The device has no such chassis.');
        $found = (new Observation)->device($chassis['Manufacturer'] ?? null, $chassis['Model'] ?? null, $chassis['SerialNumber'] ?? null);

        foreach ($device->json("{$path}/Thermal")['Temperatures'] ?? [] as $i => $sensor) {
            $health = Health::of($sensor);
            $found->component('temperature', "temperature-{$i}", $sensor['Name'], $health, problem: in_array($health, ['warning', 'critical'], true) ? 'The temperature is outside its limits.' : null);
            // A sensor without a reading says null, not 0.
            if (isset($sensor['ReadingCelsius'])) {
                $found->metric("temperature.{$i}", $sensor['Name'], $sensor['ReadingCelsius'], 'celsius', "temperature-{$i}");
            }
        }

        return $found->remember(['readings' => ($device->state['readings'] ?? 0) + 1]);
    }
}
