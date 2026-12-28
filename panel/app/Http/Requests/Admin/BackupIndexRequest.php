<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Backups\BackupOverview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BackupIndexRequest extends FormRequest
{
    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(BackupOverview::STATES)],
            'cluster' => ['nullable', 'uuid'],
            'storage' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{state: string, cluster: string|null, storage: string|null, search: string|null} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return ['state' => $text('state') ?? 'all', 'cluster' => $text('cluster'), 'storage' => $text('storage'), 'search' => $text('search')];
    }
}
