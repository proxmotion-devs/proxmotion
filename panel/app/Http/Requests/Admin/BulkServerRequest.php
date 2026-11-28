<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\NetworkModel;
use App\Provisioning\BulkProvisioning;
use App\Provisioning\ServerSpec;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Validator;

class BulkServerRequest extends FormRequest
{
    /** @return array<string, list<string|Enum|In>> */
    public function rules(): array
    {
        $custom = $this->isCustom();

        return [
            'request_uuid' => ['required', 'uuid'],
            'location' => ['required', 'uuid'],
            'resource_mode' => ['sometimes', Rule::in(['package', 'custom'])],
            'package' => [$custom ? 'exclude' : 'required', 'uuid'],
            ...array_map(fn (string $limit) => [$custom ? 'required' : 'exclude', 'integer', $limit], ServerSpec::INPUT_LIMITS),
            'os_template' => ['required', 'uuid'],
            'network_model' => ['required', Rule::enum(NetworkModel::class)->except([NetworkModel::Nat])],
            'quantity' => ['required', 'integer', 'min:2', 'max:'.BulkProvisioning::MAX_QUANTITY],
        ];
    }

    public function isCustom(): bool
    {
        return $this->input('resource_mode') === 'custom';
    }

    /** @return array{cpu_cores: int, memory_mib: int, disk_gib: int, ipv4_count: int, ipv6_count: int} */
    public function resources(): array
    {
        return [
            'cpu_cores' => $this->integer('cpu_cores'),
            'memory_mib' => $this->integer('memory_mib'),
            'disk_gib' => $this->integer('disk_gib'),
            'ipv4_count' => $this->integer('ipv4_count'),
            'ipv6_count' => $this->integer('ipv6_count'),
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isCustom() && $validator->errors()->isEmpty()
                && $this->integer('ipv4_count') + $this->integer('ipv6_count') === 0) {
                $validator->errors()->add('ipv4_count', __('A server needs at least one IP address.'));
            }
        }];
    }
}
