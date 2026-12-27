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
            'action' => 'required|string|in:inspect,install,activate,remove,updates,revoke-publisher,restore-publisher',
            'key' => 'required_if:action,activate,remove|nullable|string|max:96',
            'package' => 'required_if:action,inspect,install|nullable|file|extensions:proxtheme,zip|max:16384',
            'replaces' => 'nullable|string|size:64',
            'trusted' => 'accepted_if:action,install,revoke-publisher,restore-publisher',
            'digest' => 'required_if:action,install|nullable|string|size:64',
            'publisher_key' => 'nullable|string|size:44',
            'publisher_fingerprint' => 'required_if:action,revoke-publisher,restore-publisher|nullable|string|regex:/\A[a-f0-9]{64}\z/',
            'publisher' => 'required_if:action,revoke-publisher,restore-publisher|nullable|string|max:63',
        ];
    }
}
