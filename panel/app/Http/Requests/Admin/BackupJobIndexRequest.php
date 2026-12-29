<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\BackupJob;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BackupJobIndexRequest extends FormRequest
{
    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', Rule::in([BackupJob::BACKUP, BackupJob::REPLICATION])],
            'state' => ['nullable', Rule::in(['all', 'attention'])],
        ];
    }

    /** @return array{kind: string|null, state: string} */
    public function filters(): array
    {
        return [
            'kind' => $this->filled('kind') ? (string) $this->string('kind') : null,
            'state' => $this->filled('state') ? (string) $this->string('state') : 'all',
        ];
    }
}
