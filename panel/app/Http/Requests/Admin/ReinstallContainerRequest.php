<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

class ReinstallContainerRequest extends DestroyServerRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'lxc_template' => ['nullable', 'uuid'], 'lxc_archive' => ['prohibited']];
    }
}
