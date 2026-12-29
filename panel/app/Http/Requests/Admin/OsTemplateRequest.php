<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\CloneMode;
use App\Http\Requests\Admin\Concerns\ChoosesOsIcon;
use App\Models\OsTemplate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An OS template is of one version from the administrators' list of
 * operating systems (docs/adr/0026); the system, version and platform are
 * copied from it.
 */
class OsTemplateRequest extends FormRequest
{
    use ChoosesOsIcon;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'operating_system_version_id' => ['required', 'integer', Rule::exists('operating_system_versions', 'id')],
            'is_active' => ['required', 'boolean'],
            'clone_mode' => ['sometimes', Rule::enum(CloneMode::class)],
            'sort_order' => ['sometimes', 'integer', 'between:0,65535'],
            ...$this->iconRules(),
            'proxmox_template_ids' => ['array'],
            'proxmox_template_ids.*' => ['integer', 'distinct', Rule::exists('proxmox_templates', 'id')],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $current = $this->route('osTemplate');
            $this->checkIcon($validator, $current instanceof OsTemplate ? $current : null);
        }];
    }

    /**
     * The OS template's columns.
     *
     * @return array<string, mixed>
     */
    public function templateData(): array
    {
        return $this->safe()->except(['proxmox_template_ids', 'icon_source', 'icon_value', 'icon_file']);
    }
}
