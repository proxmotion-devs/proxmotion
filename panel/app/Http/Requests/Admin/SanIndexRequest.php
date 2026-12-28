<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SanIndexRequest extends FormRequest
{
    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(['all', 'attention', 'unused', 'missing'])],
            'transport' => ['nullable', 'string', 'max:32'],
            'cluster' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array{state: string, transport: string|null, cluster: string|null, search: string|null} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return ['state' => $text('state') ?? 'all', 'transport' => $text('transport'), 'cluster' => $text('cluster'), 'search' => $text('search')];
    }
}
