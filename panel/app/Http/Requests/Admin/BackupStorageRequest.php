<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Google\GoogleDrive;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class BackupStorageRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        $reader = $this->routeIs('admin.storages.reader');
        $rules = $reader ? ['type' => ['required', Rule::in(['none', 'mount', 'sftp'])]] : [
            'type' => ['required', Rule::in(['sftp', 's3', 'google']), function (string $attribute, mixed $value, Closure $fail): void {
                // An update never changes the connection.
                if ($value === 'google' && $this->routeIs('admin.backup-targets.store') && GoogleDrive::connected() === null) {
                    $fail('An Owner has to sign in to Google on Panel settings first.')->translate();
                }
            }],
            'name' => ['required', 'string', 'max:100'],
            'customers' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'retention_days' => ['nullable', 'integer', 'between:1,3650'],
        ];
        if ($this->routeIs('admin.backup-targets.update')) {
            return $rules;
        }

        return $rules + match ($this->input('type')) {
            'mount','sftp' => ['base' => ['required', 'string', 'max:500', 'regex:~\A(?:/[a-zA-Z0-9_-][a-zA-Z0-9_. -]*)+\z~']] + ($this->input('type') === 'mount' ? [] : [
                'host' => ['required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.:-]+\z/'],
                'port' => ['required', 'integer', 'between:1,65535'],
                'username' => ['required', 'string', 'max:128'],
                'fingerprint' => ['required', 'string', 'regex:~\ASHA256:[A-Za-z0-9+/]{43}\z~'],
                'password' => ['nullable', 'required_without:private_key', 'string', 'max:1024'],
                'private_key' => ['nullable', 'required_without:password', 'string', 'max:16384'],
            ]),
            's3' => [
                'endpoint' => ['required', 'string', 'max:300', $this->boolean('allow_http') ? 'url:http,https' : 'url:https', 'regex:~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~'],
                'allow_http' => ['required', 'boolean'],
                'bucket' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/'],
                'region' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9-]+\z/'],
                'key' => ['required', 'string', 'max:256'],
                'secret' => ['required', 'string', 'max:512'],
            ],
            default => [],
        };
    }

    /** @return array<string,mixed> */
    public function connection(): array
    {
        if ($this->input('type') === 'google') {
            return GoogleDrive::connected() ?? [];
        }

        return $this->safe()->except(['type', 'name', 'customers', 'is_active', 'retention_days']);
    }
}
