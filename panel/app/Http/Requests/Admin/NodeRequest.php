<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\MaintenanceWindowStatus;
use App\Models\MaintenanceWindow;
use App\Models\Node;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class NodeRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'is_maintenance' => ['required', 'boolean', $this->keepsMaintenance(...)],
            'lxc_provisioning_enabled' => ['sometimes', 'boolean'],
            ...OvercommitRequest::ratioRules(),
            'max_servers' => ['nullable', 'integer', 'min:0', 'max:100000'],
            // Where its API answers, when the address from the sync is not reachable from other clusters (docs/adr/0037 §5).
            'api_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.:-]+$/'],
        ];
    }

    /** A planned window ends on its own page, with its checks; a form opened before it began would end it unseen. */
    private function keepsMaintenance(string $attribute, mixed $value, Closure $fail): void
    {
        $node = $this->route('node');

        if (! $this->boolean('is_maintenance') && $node instanceof Node && MaintenanceWindow::query()
            ->where('node_id', $node->id)->where('status', MaintenanceWindowStatus::Active)->exists()) {
            $fail(__('This node is in a planned maintenance. End that maintenance instead of turning maintenance mode off here.'));
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return OvercommitRequest::ratioMessages();
    }
}
