<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StorageCenterRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['cluster' => ['nullable', 'uuid'], 'node' => ['nullable', 'uuid']];
    }
}
