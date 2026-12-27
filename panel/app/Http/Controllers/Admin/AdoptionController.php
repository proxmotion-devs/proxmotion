<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Migration\AdoptServer;
use App\Domain\Networking\ProtectedAddresses;
use App\Enums\NetworkModel;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Support\ScalarInput;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Take over VMs that already exist on Proxmox. Nothing is changed on Proxmox.
 */
class AdoptionController extends Controller
{
    public function create(Request $request, AdoptServer $adopt, ProtectedAddresses $protected): Response
    {
        $protectedByPool = [];
        $cluster = Cluster::query()->inScope()->where('uuid', ScalarInput::text($request, 'cluster'))->first();
        $candidates = [];
        $error = null;

        if ($cluster !== null) {
            try {
                $present = fn (VmResource $vm) => [
                    'vmid' => $vm->vmid,
                    'name' => $vm->name,
                    'type' => $vm->type,
                    'node' => $vm->node,
                    'pool' => $vm->pool,
                    'lock' => $vm->lock,
                    'status' => $vm->status,
                    'cpus' => $vm->cpus,
                    'memory_bytes' => $vm->memoryBytes,
                    'disk_bytes' => $vm->diskBytes,
                ];
                // Only the resource pool's VMs: the panel sees nothing outside it (docs/adr/0071).
                $candidates = array_map($present, $adopt->candidates($cluster));
            } catch (ProxmoxException $e) {
                $error = $e->getMessage();
            }
        }

        return Inertia::render('admin/servers/Adopt', [
            'clusters' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name', 'resource_pool'])
                ->map(fn (Cluster $c) => ['value' => $c->uuid, 'label' => $c->name, 'resource_pool' => $c->resource_pool]),
            'cluster' => $cluster?->uuid,
            'candidates' => $candidates,
            'error' => $error,
            'billingSystems' => BillingSystem::options(),
            'packages' => Package::query()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Package $package) => ['value' => $package->uuid, 'label' => $package->name]),
            'addresses' => $cluster === null ? [] : IpAddress::query()->inScope()
                ->with('pool')
                ->whereNull('server_id')
                ->whereNull('server_move_id')
                ->where('is_reserved', false)
                ->whereHas('pool', fn ($query) => $query->where('location_id', $cluster->location_id)->where('network_model', '!=', NetworkModel::Nat))
                ->orderBy('id')
                ->limit(2000)
                ->get(['id', 'address', 'ip_pool_id'])
                // Never offered: a gateway, network, broadcast or node address in the IP set would allow spoofing it.
                ->reject(function (IpAddress $address) use ($protected, &$protectedByPool): bool {
                    $protectedByPool[$address->ip_pool_id] ??= $protected->for($address->pool);

                    return isset($protectedByPool[$address->ip_pool_id][$address->address]);
                })
                ->values()
                ->map(fn (IpAddress $address) => [
                    'value' => $address->id,
                    'label' => $address->address,
                    'pool' => $address->pool->name,
                    'network_model' => $address->pool->network_model,
                ]),
            'osTemplates' => OsTemplate::query()->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (OsTemplate $template) => [
                    'value' => $template->uuid,
                    'label' => $template->name,
                    'active' => $template->is_active,
                    'platform' => $template->platform,
                ]),
        ]);
    }

    public function store(Request $request, AdoptServer $adopt, #[CurrentUser] User $admin): RedirectResponse
    {
        $billingSystem = $request->filled('billing_system') ? BillingSystem::query()->where('uuid', ScalarInput::text($request, 'billing_system'))->first() : null;

        $validated = $request->validate([
            'cluster' => ['required', 'string', Rule::exists('clusters', 'uuid')->whereNull('deleted_at')],
            'vmid' => ['required', 'integer', 'min:100'],
            'billing_system' => ['nullable', 'required_with:external_id,external_client_id', 'string', Rule::exists('billing_systems', 'uuid')],
            'external_id' => ['nullable', 'string', 'max:191', Rule::unique('servers', 'live_external_id')->where('billing_system_id', $billingSystem?->id)],
            'external_client_id' => ['nullable', 'string', 'max:191'],
            'package' => ['nullable', 'string', Rule::exists('packages', 'uuid')],
            'network_model' => ['required', Rule::enum(NetworkModel::class)->except([NetworkModel::Nat])],
            'addresses' => ['array'],
            'addresses.*' => ['integer', 'distinct'],
            'os_template' => ['nullable', 'string', Rule::exists('os_templates', 'uuid')],
            // Whatever the VM already has: no minimum length.
            'root_password' => ['nullable', 'string', 'max:128', 'regex:/^[^\p{C}]+$/u'],
        ]);

        try {
            $server = $adopt->adopt(
                cluster: Cluster::query()->inScope()->where('uuid', $validated['cluster'])->firstOrFail(),
                vmid: (int) $validated['vmid'],
                package: isset($validated['package']) ? Package::query()->where('uuid', $validated['package'])->firstOrFail() : null,
                networkModel: NetworkModel::from($validated['network_model']),
                ipAddressIds: array_values(array_map(intval(...), $validated['addresses'] ?? [])),
                actor: $admin,
                externalId: isset($validated['external_id']) ? trim($validated['external_id']) : null,
                externalClientId: isset($validated['external_client_id']) ? trim($validated['external_client_id']) : null,
                billingSystem: $billingSystem,
                osTemplate: isset($validated['os_template']) ? OsTemplate::query()->where('uuid', $validated['os_template'])->firstOrFail() : null,
                rootPassword: $validated['root_password'] ?? null,
            );
        } catch (ProvisioningException $e) {
            throw ValidationException::withMessages(['vmid' => $e->translatedMessage()]);
        } catch (ProxmoxException $e) {
            throw ValidationException::withMessages(['vmid' => __('Could not connect to Proxmox: :error', ['error' => $e->getMessage()])]);
        }

        AuditLog::record('server.adopted', $admin, $server, ['hostname' => $server->hostname, 'vmid' => $server->vmid, 'external_id' => $server->external_id, 'os_template' => $server->osTemplate?->name, 'password_recorded' => $server->root_password !== null], $request->ip());
        $this->toast('success', 'VM :vmid is now managed by the panel.', ['vmid' => (string) $server->vmid]);

        return to_route('admin.servers.show', $server);
    }
}
