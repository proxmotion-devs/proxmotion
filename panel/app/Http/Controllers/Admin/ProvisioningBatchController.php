<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\NetworkModel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkServerRequest;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\ProvisioningBatch;
use App\Models\ProvisioningBatchItem;
use App\Models\User;
use App\Provisioning\BulkProvisioning;
use App\Provisioning\HostnameGenerator;
use App\Provisioning\NewServer;
use App\Provisioning\ServerCreator;
use App\Provisioning\ServerSpec;
use App\Support\ScalarInput;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProvisioningBatchController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('admin/servers/bulk/Create', [
            'requestUuid' => (string) Str::uuid(),
            'maxQuantity' => BulkProvisioning::MAX_QUANTITY,
            'locations' => Location::query()->inScope()->orderBy('name')->get()->map(fn (Location $location) => [
                'value' => $location->uuid,
                'label' => $location->name,
                'disabled' => ($location->hostname_template ?? '') === '',
            ]),
            'initial' => ScalarInput::only($request, ['location', 'package', 'os_template', 'network_model', 'resource_mode', ...array_keys(ServerSpec::INPUT_LIMITS)]),
            'packages' => Package::query()->where('is_active', true)->with('osTemplates:id,uuid')->orderBy('name')->get()
                ->map(fn (Package $package) => [
                    'value' => $package->uuid,
                    'label' => $package->name,
                    'networks' => $package->network_models->reject(fn (NetworkModel $model) => $model === NetworkModel::Nat)->values(),
                    'templates' => $package->osTemplates->pluck('uuid')->values(),
                    'cpu' => $package->cpu_cores,
                    'memory' => $package->memory_mib,
                    'disk' => $package->disk_mib,
                    'ipv4' => $package->ipv4_count,
                    'ipv6' => $package->ipv6_count,
                ])->filter(fn (array $package) => $package['networks']->isNotEmpty())->values(),
            'templates' => OsTemplate::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (OsTemplate $template) => ['value' => $template->uuid, 'label' => $template->name]),
            'recent' => ProvisioningBatch::query()->inScope()->latest('id')->limit(10)->get()
                ->map(fn (ProvisioningBatch $batch) => [
                    'uuid' => $batch->uuid,
                    'quantity' => $batch->quantity,
                    'createdAt' => $batch->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function store(BulkServerRequest $request, BulkProvisioning $provisioning, #[CurrentUser] User $admin): RedirectResponse
    {
        $requestUuid = $request->string('request_uuid')->lower()->toString();
        $existing = ProvisioningBatch::query()->where('user_id', $admin->id)->where('request_uuid', $requestUuid)->first();

        if ($existing !== null) {
            return to_route('admin.server-batches.show', $existing);
        }

        [$location, $package, $template, $network] = $this->selection($request);

        $batch = $provisioning->submit($admin, $requestUuid, [
            'location' => $location->uuid,
            ...($package === null
                ? ['resources' => $request->resources()]
                : ['package' => $package->uuid, 'spec_hash' => BulkProvisioning::specHash($package)]),
            'os_template' => $template->uuid,
            'network_model' => $network->value,
        ], $request->integer('quantity'));

        return to_route('admin.server-batches.show', $batch);
    }

    public function preview(BulkServerRequest $request, ServerCreator $creator): JsonResponse
    {
        [$location, $package, $template, $network] = $this->selection($request);

        return response()->json($creator->preview(new NewServer(
            location: $location,
            spec: $package === null ? ServerSpec::fromResources($request->resources()) : ServerSpec::fromPackage($package),
            osTemplate: $template,
            networkModel: $network,
            hostname: null,
            rootPassword: '',
            package: $package,
        ), $request->integer('quantity')));
    }

    /** @return array{Location, Package|null, OsTemplate, NetworkModel} */
    private function selection(BulkServerRequest $request): array
    {
        $location = Location::query()->inScope()->where('uuid', $request->string('location'))->first();
        $package = $request->isCustom()
            ? null
            : Package::query()->where('uuid', $request->string('package'))->where('is_active', true)->first();
        $template = OsTemplate::query()->where('uuid', $request->string('os_template'))->where('is_active', true)->first();
        $network = NetworkModel::from($request->string('network_model')->toString());

        if ($location === null) {
            throw ValidationException::withMessages(['location' => __('Select an available location.')]);
        }

        if (($problem = HostnameGenerator::missingHostname($location->uuid)) !== null) {
            throw ValidationException::withMessages(['location' => $problem]);
        }

        if (! $request->isCustom() && $package === null) {
            throw ValidationException::withMessages(['package' => __('Select an active package.')]);
        }

        if ($template === null && $request->isCustom()) {
            throw ValidationException::withMessages(['os_template' => __('Select an active OS template.')]);
        }

        if ($template === null || ($package !== null && ! $package->allowsOsTemplate($template))) {
            throw ValidationException::withMessages(['os_template' => __('Select an active OS template allowed by this package.')]);
        }

        if ($package !== null && ! $package->network_models->contains($network)) {
            throw ValidationException::withMessages(['network_model' => __('This package does not allow the selected network model.')]);
        }

        return [$location, $package, $template, $network];
    }

    public function show(ProvisioningBatch $batch): Response
    {
        $items = $batch->items()->with(['server:id,uuid,hostname', 'server.latestCreationTask', 'task:id,status,error'])->orderBy('position')->get();

        return Inertia::render('admin/servers/bulk/Show', [
            'batch' => [
                'uuid' => $batch->uuid,
                'quantity' => $batch->quantity,
                'newBatchUrl' => route('admin.server-batches.create', [
                    ...collect($batch->configuration)->except(['spec_hash', 'resources'])->all(),
                    ...(! isset($batch->configuration['resources']) ? [] : [
                        'resource_mode' => 'custom',
                        ...$batch->configuration['resources'],
                    ]),
                ]),
            ],
            'items' => $items->map(function (ProvisioningBatchItem $item): array {
                $task = $item->server->latestCreationTask ?? $item->task;

                return [
                    'position' => $item->position,
                    'status' => $task?->status->value ?? match (true) {
                        $item->error !== null || $item->server_id !== null => 'failed',
                        $item->waiting_for_cluster => 'waiting_for_cluster',
                        default => 'pending',
                    },
                    'error' => match (true) {
                        $task?->error !== null => __($task->error),
                        $item->error !== null => __($item->error, $item->error_parameters ?? []),
                        default => null,
                    },
                    'server' => $item->server === null ? null : ['uuid' => $item->server->uuid, 'hostname' => $item->server->hostname],
                    'canRetry' => $item->error !== null && $item->error !== BulkProvisioning::CONFIGURATION_CHANGED && $item->server_id === null && $item->task_id === null,
                    'configurationChanged' => $item->error === BulkProvisioning::CONFIGURATION_CHANGED,
                ];
            }),
        ]);
    }

    public function retry(ProvisioningBatch $batch, int $position, #[CurrentUser] User $admin): RedirectResponse
    {
        $retried = $batch->items()->where('position', $position)->whereNull('server_id')->whereNull('task_id')
            ->where('error', '!=', BulkProvisioning::CONFIGURATION_CHANGED)
            ->update(['attempts' => 0, 'retry_at' => null, 'error' => null, 'error_parameters' => null, 'waiting_for_cluster' => false]);

        if ($retried > 0) {
            AuditLog::record('server.bulk_create_retried', $admin, $batch, ['position' => $position]);
        }

        return to_route('admin.server-batches.show', $batch);
    }
}
