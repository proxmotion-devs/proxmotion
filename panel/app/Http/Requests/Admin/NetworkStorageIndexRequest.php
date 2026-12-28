<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class NetworkStorageIndexRequest extends FormRequest
{
    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(['all', 'attention', 'disabled', 'missing'])],
            'type' => ['nullable', Rule::in(['nfs', 'cifs'])],
            'cluster' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{state: string, type: string|null, cluster: string|null, search: string|null} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return ['state' => $text('state') ?? 'all', 'type' => $text('type'), 'cluster' => $text('cluster'), 'search' => $text('search')];
    }
}
