<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class StartHostUpgradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasPermission(Permission::UpdatesManage) && $user->hasUnrestrictedScope();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['target' => ['required', 'string', 'max:80', 'regex:/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-(?:rc|beta)\.(0|[1-9][0-9]*))?$/'],
            'confirm_version' => ['required', 'same:target'], 'password' => ['required', 'current_password'], 'plan' => ['required', 'uuid'], 'channel' => ['required', 'in:stable,rc,beta']];
    }
}
