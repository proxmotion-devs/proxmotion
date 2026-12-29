<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Extensions\DeviceLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Limits of one figure of a device; what is left empty is not watched. */
final class ExtensionDeviceLimitsRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'metric' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_.-]{0,79}\z/'],
            ...array_fill_keys(DeviceLimits::BOUNDS, ['nullable', 'numeric', 'between:-1000000000000000,1000000000000000']),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $last = null;
            foreach ($this->bounds() as $name => $bound) {
                if ($bound !== null && $last !== null && $bound <= $last) {
                    $validator->errors()->add($name, __('It must be higher than the limits before it.'));

                    return;
                }
                $last = $bound ?? $last;
            }
        }];
    }

    /** @return array<string, float|null> */
    public function bounds(): array
    {
        $bounds = [];
        foreach (DeviceLimits::BOUNDS as $name) {
            $value = $this->input($name);
            $bounds[$name] = is_numeric($value) ? (float) $value : null;
        }

        return $bounds;
    }
}
