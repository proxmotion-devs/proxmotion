<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Lang;

class BulkTerminateRequest extends FormRequest
{
    /** @return array<string, list<string|Closure>> */
    public function rules(): array
    {
        return [
            'servers' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'servers.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'confirmation' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $phrase = Lang::string('I CONFIRM');

                if (! is_string($value) || trim($value) !== $phrase) {
                    $fail(__('Type :phrase to confirm.', ['phrase' => $phrase]));
                }
            }],
        ];
    }

    /** @return list<string> */
    public function serverUuids(): array
    {
        /** @var list<string> $uuids */
        $uuids = $this->validated('servers');

        return array_map(strtolower(...), $uuids);
    }
}
