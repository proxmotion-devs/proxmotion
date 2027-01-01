<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\TargetsServer;
use App\Http\Requests\Concerns\ValidatesResourceChange;
use App\Models\Package;
use App\Provisioning\BackupSlots;
use App\Provisioning\ResourceChange;
use App\Provisioning\ResourceLimits;
use App\Provisioning\ServerSpec;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The admin form for new resources: every value is sent (the form starts
 * with the current ones); "package" empty means custom resources.
 */
class ChangeResourcesRequest extends FormRequest
{
    use TargetsServer;
    use ValidatesResourceChange;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // Same limits as the server and package forms.
        return [
            'package' => ['nullable', 'string', Rule::exists('packages', 'uuid')],
            ...$this->resourceRules(api: false),
            // Empty: unlimited (docs/adr/0034).
            ...ResourceLimits::rules(),
            // Empty: none (docs/adr/0051 §2).
            ...BackupSlots::rules(),
            'reboot' => ['boolean'],
        ];
    }

    public function toChange(): ResourceChange
    {
        return new ResourceChange(
            spec: new ServerSpec(
                cpuCores: $this->integer('cpu_cores'),
                memoryMib: $this->integer('memory_mib'),
                diskMib: $this->integer('disk_gib') * 1024,
                ipv4Count: $this->integer('ipv4_count'),
                ipv6Count: $this->integer('ipv6_count'),
                portSpeedMbps: $this->filled('port_speed_mbps') ? $this->integer('port_speed_mbps') : null,
                trafficBytes: $this->filled('traffic_gb') ? $this->integer('traffic_gb') * 1000 ** 3 : null,
                limits: ResourceLimits::fromRequest($this),
                slots: BackupSlots::fromRequest($this),
            ),
            package: $this->package(),
            reboot: $this->boolean('reboot'),
        );
    }

    private function package(): ?Package
    {
        return $this->filled('package') ? Package::query()->where('uuid', $this->string('package'))->first() : null;
    }
}
