<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Backups\SmbShare;
use App\Domain\Google\GoogleDrive;
use App\Models\Storage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class BackupStorageRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        $reader = $this->routeIs('admin.storages.reader');
        $rules = $reader ? ['type' => ['required', Rule::in($this->readers()), $this->supported(...)]] : [
            'type' => ['required', Rule::in(['sftp', 's3', 'smb', 'google']), $this->supported(...), function (string $attribute, mixed $value, Closure $fail): void {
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
            'smb' => self::smb(),
            // An API token of Proxmox Backup Server (docs/adr/0085).
            'pbs' => [
                'host' => ['required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.:-]+\z/'],
                'port' => ['required', 'integer', 'between:1,65535'],
                'datastore' => ['required', 'string', 'max:128', 'regex:/\A[a-zA-Z0-9_][a-zA-Z0-9._-]*\z/'],
                'namespace' => ['nullable', 'string', 'max:256', 'regex:~\A[a-zA-Z0-9_][a-zA-Z0-9._-]*(?:/[a-zA-Z0-9_][a-zA-Z0-9._-]*)*\z~'],
                'username' => ['required', 'string', 'max:128', 'regex:/\A[^\s:\/@!]+@[a-zA-Z0-9._-]+![a-zA-Z0-9._-]+\z/'],
                'password' => ['required', 'string', 'max:256', 'regex:/\A[\x21-\x7e]+\z/'],
                'fingerprint' => ['required', 'string', 'regex:/\A[0-9a-fA-F]{2}(?::[0-9a-fA-F]{2}){31}\z/'],
            ],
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

    /**
     * A folder on a Windows or Samba share (docs/adr/0084).
     *
     * @return array<string, list<string>>
     */
    public static function smb(): array
    {
        return [
            'host' => ['required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.-]+\z/'],
            // What Windows allows in the name of a share.
            'share' => ['required', 'string', 'max:80', 'regex:~\A[^\\\\/:*?"<>|\[\]+=;,\x00-\x1f]+\z~u'],
            'base' => ['nullable', 'string', 'max:500', 'regex:~\A/?[^\\\\/:*?"<>|\x00-\x1f]+(?:/[^\\\\/:*?"<>|\x00-\x1f]+)*\z~u', 'not_regex:~(?:\A|/)\.{1,2}(?:/|\z)~'],
            'domain' => ['nullable', 'string', 'max:64', 'regex:/\A[\w.-]+\z/'],
            'username' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'max:1024'],
        ];
    }

    /**
     * Proxmox Backup Server keeps no files to read, and other storages have no such server.
     *
     * @return list<string>
     */
    private function readers(): array
    {
        $storage = $this->route('storage');

        return $storage instanceof Storage && $storage->type === 'pbs' ? ['none', 'pbs'] : ['none', 'mount', 'sftp', 'smb'];
    }

    private function supported(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === 'smb' && ! app(SmbShare::class, ['config' => []])::supported()) {
            $fail('The PHP extension smbclient is not installed on the panel server.')->translate();
        }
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
