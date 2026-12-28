<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ExtensionPackageRequest extends FormRequest
{
    /** @return array<string, string|list<string>> */
    public function rules(): array
    {
        $rules = ['package' => 'required|file|extensions:proxext,zip|max:8192'];

        return $this->routeIs('admin.extensions.store')
            ? [...$rules, 'digest' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'trusted' => 'accepted']
            : $rules;
    }
}
