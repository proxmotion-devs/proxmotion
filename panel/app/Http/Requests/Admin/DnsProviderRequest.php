<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Networking\ReverseDns\PowerDnsDriver;
use App\Models\DnsProvider;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An empty API key on update keeps the stored one (it is never sent back to the browser).
 */
class DnsProviderRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $powerDns = $this->input('driver') === 'powerdns';
        $existing = $this->route('dnsProvider');
        $hasKey = $existing instanceof DnsProvider && $existing->driver === 'powerdns' && is_string($existing->credentials['api_key'] ?? null) && $existing->credentials['api_key'] !== '';

        $cloudflare = $this->input('driver') === 'cloudflare';
        $hasToken = $existing instanceof DnsProvider && $existing->driver === 'cloudflare' && ! empty($existing->credentials['api_token']);

        return [
            'api_token' => [Rule::requiredIf($cloudflare && ! $hasToken), 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
            'default_ttl' => ['nullable', 'integer', 'min:1', 'max:86400', function ($attribute, $value, $fail) {
                if ((int) $value !== 1 && (int) $value < 60) {
                    $fail(__('TTL must be 1 or at least 60 seconds.'));
                }
            }],
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', Rule::in(DnsProvider::DRIVERS)],
            'api_url' => [Rule::requiredIf($powerDns), 'nullable', 'url:http,https', 'max:255', function ($attribute, $value, $fail) {
                if (! is_string($value) || ! PowerDnsDriver::validApiUrl($value)) {
                    $fail(__('Enter an allowed PowerDNS API base URL without credentials, a query or a fragment.'));
                }
            }],
            'server_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', Rule::notIn(['.', '..'])],
            'api_key' => [Rule::requiredIf($powerDns && ! $hasKey), 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Apply the input to a (new or existing) provider without saving it.
     */
    public function fillProvider(DnsProvider $provider): DnsProvider
    {
        $powerDns = $this->input('driver') === 'powerdns';

        $cloudflare = $this->input('driver') === 'cloudflare';
        $changed = $provider->driver !== $this->input('driver');
        if ($changed) {
            $provider->credentials = null;
        }

        $provider->fill([
            'name' => $this->string('name')->toString(),
            'driver' => $this->string('driver')->toString(),
            'options' => $powerDns ? [
                'api_url' => $this->string('api_url')->toString(),
                'server_id' => $this->filled('server_id') ? $this->string('server_id')->toString() : 'localhost',
            ] : ($cloudflare ? ['default_ttl' => (string) ($this->filled('default_ttl') ? $this->integer('default_ttl') : 300)] : null),
        ]);

        if ($cloudflare) {
            if ($this->filled('api_token')) {
                $provider->credentials = ['api_token' => $this->string('api_token')->toString()];
            }
        } elseif (! $powerDns) {
            $provider->credentials = null;
        } elseif ($this->filled('api_key')) {
            $provider->credentials = ['api_key' => $this->string('api_key')->toString()];
        }

        return $provider;
    }
}
