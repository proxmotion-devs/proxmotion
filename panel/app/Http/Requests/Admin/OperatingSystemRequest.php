<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Infrastructure\Distributions;
use App\Enums\KernelFamily;
use App\Http\Requests\Admin\Concerns\ChoosesOsIcon;
use App\Models\OperatingSystem;
use App\Support\ScalarInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An operating system of the administrators' list (docs/adr/0026): a name
 * and its kernel family. Templates pin the family through the selected system version.
 */
class OperatingSystemRequest extends FormRequest
{
    use ChoosesOsIcon;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $current = $this->route('operatingSystem');

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('operating_systems', 'name')->ignore($current instanceof OperatingSystem ? $current->id : null)],
            'kernel_family' => ['required', Rule::enum(KernelFamily::class)],
            ...$this->iconRules(),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $current = $this->route('operatingSystem');
            $this->checkIcon($validator, $current instanceof OperatingSystem ? $current : null);

            // FreeBSD guests need the FreeBSD scripts and small agent writes (GuestScripts).
            if ($validator->errors()->isEmpty()
                && Distributions::idForName((string) $this->input('name')) === Distributions::FREEBSD
                && $this->input('kernel_family') !== KernelFamily::FreeBsd->value) {
                $validator->errors()->add('kernel_family', __('FreeBSD needs the FreeBSD kernel family.'));
            }

            if ($validator->errors()->isEmpty()
                && $current instanceof OperatingSystem
                && $current->kernel_family->value !== $this->input('kernel_family')
                && $current->versions()->where(fn ($versions) => $versions->whereHas('osTemplates')->orWhereHas('containerTemplates'))->exists()) {
                $validator->errors()->add('kernel_family', __('Move the templates to another operating system to change their kernel family.'));
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => ScalarInput::text($this, 'name')]);
    }
}
