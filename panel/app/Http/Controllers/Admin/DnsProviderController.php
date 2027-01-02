<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Networking\ReverseDns\PowerDnsDriver;
use App\Domain\Networking\ReverseDns\ReverseDnsDrivers;
use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DnsProviderRequest;
use App\Models\AuditLog;
use App\Models\DnsProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where reverse DNS is published (docs/adr/0003). API keys are write-only.
 */
class DnsProviderController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/dns-providers/Index', [
            'providers' => DnsProvider::query()->withCount('ipPools')->orderBy('name')->get()->map(fn (DnsProvider $provider) => [
                'uuid' => $provider->uuid,
                'name' => $provider->name,
                'driver' => $provider->driver,
                'api_url' => PowerDnsDriver::validApiUrl($provider->options['api_url'] ?? '') ? ($provider->options['api_url'] ?? null) : null,
                'server_id' => $provider->options['server_id'] ?? null,
                'default_ttl' => (int) ($provider->options['default_ttl'] ?? 300),
                'has_api_token' => ($provider->credentials['api_token'] ?? '') !== '',
                'has_api_key' => ($provider->credentials['api_key'] ?? '') !== '',
                'ip_pools_count' => $provider->ip_pools_count,
            ]),
        ]);
    }

    public function store(DnsProviderRequest $request): RedirectResponse
    {
        $provider = $request->fillProvider(new DnsProvider);
        $provider->save();
        AuditLog::record('dns_provider.created', $request->user(), $provider, ['name' => $provider->name, 'driver' => $provider->driver], $request->ip());
        $this->toast('success', 'DNS provider created.');

        return to_route('admin.dns-providers.index');
    }

    public function update(DnsProviderRequest $request, DnsProvider $dnsProvider): RedirectResponse
    {
        $request->fillProvider($dnsProvider)->save();
        AuditLog::record('dns_provider.updated', $request->user(), $dnsProvider, ['name' => $dnsProvider->name, 'driver' => $dnsProvider->driver], $request->ip());
        $this->toast('success', 'DNS provider updated.');

        return back();
    }

    public function destroy(Request $request, DnsProvider $dnsProvider): RedirectResponse
    {
        if ($dnsProvider->ipPools()->exists()) {
            $this->toast('error', 'IP pools still use this DNS provider. Change them first.');

            return back();
        }

        AuditLog::record('dns_provider.deleted', $request->user(), $dnsProvider, ['name' => $dnsProvider->name, 'driver' => $dnsProvider->driver], $request->ip());
        $dnsProvider->delete();
        $this->toast('success', 'DNS provider deleted.');

        return back();
    }

    public function test(DnsProvider $dnsProvider, ReverseDnsDrivers $drivers): RedirectResponse
    {
        try {
            $drivers->for($dnsProvider)->test();
        } catch (ReverseDnsFailed $e) {
            $this->toast('error', 'Connection failed: :message', ['message' => $e->getMessage()]);

            return back();
        }

        $this->toast('success', 'Connection works.');

        return back();
    }
}
