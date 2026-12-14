<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ThemeRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'action' => 'required|string|in:inspect,install,activate,remove,updates',
            'key' => 'required_if:action,activate,remove|nullable|string|max:96',
            'package' => 'required_if:action,inspect,install|nullable|file|extensions:proxtheme|max:16384',
            'digest' => 'required_if:action,install|nullable|string|size:64',
        ];
    }
}
