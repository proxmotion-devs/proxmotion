<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A cluster's over-commit for its new nodes, optionally set on its nodes too.
 * Ratios as on nodes: 1 = what the hardware has, 4 = four times as much.
 */
class OvercommitRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...self::ratioRules(),
            'apply_to_nodes' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::ratioMessages();
    }

    /**
     * The forms show per cent: so do the errors.
     *
     * @return array<string, string>
     */
    public static function ratioMessages(): array
    {
        return [
            'cpu_overcommit.between' => __('Enter a CPU share between :min % and :max %.', ['min' => 10, 'max' => 3200]),
            'memory_overcommit.between' => __('Enter a memory share between :min % and :max %.', ['min' => 10, 'max' => 400]),
            'disk_overcommit.between' => __('Enter a disk share between :min % and :max %.', ['min' => 10, 'max' => 1000]),
        ];
    }

    /**
     * The limits of over-commit, shared with NodeRequest.
     *
     * @return array<string, list<string>>
     */
    public static function ratioRules(): array
    {
        return [
            'cpu_overcommit' => ['required', 'numeric', 'between:0.1,32'],
            'memory_overcommit' => ['required', 'numeric', 'between:0.1,4'],
            'disk_overcommit' => ['required', 'numeric', 'between:0.1,10'],
        ];
    }
}
