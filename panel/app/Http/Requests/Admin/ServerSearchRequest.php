<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ServerSearchRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['search' => 'nullable|string|max:100'];
    }
}
