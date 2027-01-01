<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

trait ValidatesResourceChange
{
    /** @return array<string, list<string>> */
    private function resourceRules(bool $api): array
    {
        $prefix = $api ? 'resources.' : '';
        $presence = $api ? 'nullable' : 'required';
        $diskUnit = $api ? 1024 : 1;
        $trafficUnit = $api ? 1000 ** 3 : 1;
        $addresses = [$presence, 'integer', 'between:0,64'];

        return [
            $prefix.'cpu_cores' => [$presence, 'integer', 'between:1,512'],
            $prefix.'memory_mib' => [$presence, 'integer', 'between:128,4194304'],
            ($api ? 'resources.disk_mib' : 'disk_gib') => [$presence, 'integer', 'between:'.$diskUnit.','.(65536 * $diskUnit)],
            $prefix.'ipv4_count' => $addresses,
            $prefix.'ipv6_count' => $addresses,
            $prefix.'port_speed_mbps' => ['nullable', 'integer', 'between:1,400000'],
            ($api ? 'resources.traffic_bytes' : 'traffic_gb') => ['nullable', 'integer', 'between:1,'.(10000000 * $trafficUnit)],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            // A package that failed validation (an array, an unknown UUID) is never looked up.
            if ($validator->errors()->isNotEmpty() || ! $this->filled('package')) {
                return;
            }

            $package = $this->package();

            if ($package !== null && ! $package->allowsNetworkModel($this->targetServer()->network_model)) {
                $validator->errors()->add('package', __('This package does not allow the network model of the server.'));
            }
        }];
    }
}
