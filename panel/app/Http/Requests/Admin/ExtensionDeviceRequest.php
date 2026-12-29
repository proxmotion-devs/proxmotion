<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Extensions\DeviceAddress;
use App\Domain\Extensions\DevicePages;
use App\Domain\Extensions\Devices;
use App\Domain\Extensions\ExtensionManifest;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\Location;
use App\Models\Node;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Validator;
use RuntimeException;

/** A device of an extension, with the settings its manifest declares (docs/adr/0109 §9). */
final class ExtensionDeviceRequest extends FormRequest
{
    private ?ExtensionManifest $manifest = null;

    public function manifest(): ExtensionManifest
    {
        $extension = $this->route('extension');

        return $this->manifest ??= ($extension instanceof Extension ? DevicePages::manifest($extension) : null) ?? abort(409, __('The extension is not installed.'));
    }

    private function device(): ?ExtensionDevice
    {
        $device = $this->route('device');

        return $device instanceof ExtensionDevice ? $device : null;
    }

    /** @return array<string, list<ValidationRule|string|Rule|In|Exists>> */
    public function rules(): array
    {
        $manifest = $this->manifest();
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:253'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => [in_array($manifest->auth, ['basic', 'digest'], true) ? 'required' : 'nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'public_key' => ['nullable', 'string', 'regex:~\Asha256//[A-Za-z0-9+/]{43}=\z~'],
            'node' => ['nullable', 'uuid'],
            'location' => ['nullable', 'uuid'],
            // Whoever is saved already may stay, also once disabled.
            'responsible' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($query) => $query->where(fn ($query) => $query->whereNull('disabled_at')->orWhere('id', $this->device()?->responsible_id)))],
            'is_enabled' => ['required', 'boolean'],
            'settings' => ['nullable', 'array'],
        ];
        foreach ($manifest->settings as $field) {
            $rules["settings.{$field['key']}"] = [$field['required'] && $field['default'] === null ? 'required' : 'nullable', ...match ($field['type']) {
                'number' => ['numeric', 'between:-1000000000000,1000000000000'],
                'boolean' => ['boolean'],
                'select' => [Rule::in($field['options'])],
                default => ['string', 'max:255'],
            }];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $names = [];
        foreach ($this->manifest()->settings as $field) {
            $names["settings.{$field['key']}"] = $field['label'][app()->getLocale()] ?? $field['label']['en'];
        }

        return $names;
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            try {
                app(DeviceAddress::class)->of($this->host());
            } catch (RuntimeException) {
                $validator->errors()->add('host', __('This server cannot be found, or its address is not allowed.'));
            }
            if (! $this->filled('password') && Devices::needsPassword($this->manifest(), $this->device(), $this->host(), $this->integer('port'), $this->publicKey())) {
                $validator->errors()->add('password', $this->device()?->password === null
                    ? __('Enter the password of the device.')
                    : __('Enter the password again: the address or the key of the device changed.'));
            }
        }];
    }

    public function host(): string
    {
        return strtolower(trim($this->string('host')->toString()));
    }

    private function publicKey(): ?string
    {
        return $this->manifest()->scheme === 'https' && $this->filled('public_key') ? $this->string('public_key')->toString() : null;
    }

    /** @return array{name: string, host: string, port: int, username: string|null, password: string|null, public_key: string|null, node_id: int|null, location_id: int|null, responsible_id: int|null, settings: array<string, mixed>, is_enabled: bool} */
    public function entered(): array
    {
        $settings = [];
        foreach ($this->manifest()->settings as $field) {
            $value = $this->input("settings.{$field['key']}");
            $settings[$field['key']] = $value === null || $value === '' ? null : match ($field['type']) {
                'number' => (float) $value === floor((float) $value) ? (int) $value : (float) $value,
                'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                default => (string) $value,
            };
        }
        $auth = $this->manifest()->auth !== 'none';
        $node = $this->filled('node') ? Node::query()->inScope()->where('uuid', $this->input('node'))->firstOrFail() : null;

        return [
            'name' => $this->string('name')->trim()->toString(), 'host' => $this->host(), 'port' => $this->integer('port'),
            'username' => $auth && $this->filled('username') ? (string) $this->input('username') : null,
            'password' => $auth && $this->filled('password') ? (string) $this->input('password') : null,
            'public_key' => $this->publicKey(), 'node_id' => $node?->id,
            // A node already says where the device is.
            'location_id' => $node === null && $this->filled('location') ? Location::query()->inScope()->where('uuid', $this->input('location'))->firstOrFail()->id : null,
            'responsible_id' => $this->filled('responsible') ? $this->integer('responsible') : null,
            'settings' => $settings, 'is_enabled' => $this->boolean('is_enabled'),
        ];
    }
}
