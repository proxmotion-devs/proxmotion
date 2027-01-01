<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Extensions\DeviceCertificate;
use App\Domain\Extensions\DeviceHistory;
use App\Domain\Extensions\DeviceInventory;
use App\Domain\Extensions\DeviceLimits;
use App\Domain\Extensions\DevicePages;
use App\Domain\Extensions\Devices;
use App\Domain\Extensions\DeviceStorages;
use App\Domain\Notifications\Incidents;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExtensionDeviceLimitsRequest;
use App\Http\Requests\Admin\ExtensionDeviceRequest;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** The devices of an extension (docs/adr/0109 §9). */
final class ExtensionDeviceController extends Controller
{
    public function __construct(private readonly Devices $devices, private readonly DevicePages $pages) {}

    public function inventory(Request $request): Response
    {
        return Inertia::render('admin/devices/Index', DeviceInventory::page($request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'extension' => ['nullable', 'string', 'max:63'],
            'health' => ['nullable', Rule::enum(StorageHealth::class)],
            'status' => ['nullable', 'string', Rule::in(DeviceInventory::STATUSES)],
            'node' => ['nullable', 'uuid'],
        ])));
    }

    public function index(Request $request, Extension $extension, #[CurrentUser] User $user): Response
    {
        return Inertia::render('admin/extensions/Show', [
            'extension' => $this->pages->extension($extension),
            'devices' => $this->pages->devices($extension),
            ...$this->editing($request, $extension, $user),
        ]);
    }

    public function show(Request $request, Extension $extension, ExtensionDevice $device, #[CurrentUser] User $user): Response
    {
        return Inertia::render('admin/extensions/Device', [
            'extension' => $extension->only(['key', 'name']) + [
                'state' => $extension->uninstalled_at !== null ? 'uninstalled' : ($extension->disabled_at !== null ? 'disabled' : 'ready'),
                // How far two readings may be apart before the chart shows a gap.
                'interval' => DevicePages::manifest($extension)->intervalSeconds ?? 300,
            ],
            'device' => $this->pages->device($device->setRelation('extension', $extension), $user->hasPermission(Permission::ExtensionsManage)),
            // Proxmox's storages belong to those who may see the nodes.
            'storages' => $user->hasPermission(Permission::NodesView) ? DeviceStorages::of($device) : null,
            'troubles' => Incidents::ofDevice($device, $user),
            'storage_choices' => $user->hasPermission(Permission::NodesView) && $user->hasPermission(Permission::ExtensionsManage) ? DeviceStorages::choices($device) : null,
            ...$this->editing($request, $extension, $user),
        ]);
    }

    public function readings(Request $request, Extension $extension, ExtensionDevice $device, DeviceHistory $history): JsonResponse
    {
        $asked = $request->validate(['metric' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_.-]{0,79}\z/'], 'range' => ['required', Rule::in(array_keys(DeviceHistory::RANGES))]]);

        return response()->json(['points' => $history->series($device, $asked['metric'], $asked['range'])]);
    }

    /** What certificate a device shows, for the form. */
    public function certificate(Request $request, Extension $extension): RedirectResponse
    {
        abort_if(DevicePages::manifest($extension) === null, 404);
        $asked = $request->validate(['host' => 'required|string|max:253', 'port' => 'required|integer|between:1,65535']);
        $host = strtolower(trim($asked['host']));
        try {
            $found = DeviceCertificate::of($host, (int) $asked['port']);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['public_key' => __('No certificate was found there. Check the address and the port.')]);
        }

        return back()->with('extension_certificate', [
            'host' => $host, 'port' => (int) $asked['port'], 'public_key' => $found->publicKey, 'fingerprint' => $found->fingerprint,
            'subject' => $found->subject, 'expires_at' => $found->expires === null ? null : now()->setTimestamp($found->expires)->toIso8601String(),
        ]);
    }

    public function store(ExtensionDeviceRequest $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $device = $this->devices->save($extension, $request->manifest(), null, $request->entered());
        $this->audit('created', $user, $device, $request);
        $this->toast('success', 'Device added. It is read within a minute.');

        return to_route('admin.extensions.devices.show', [$extension, $device]);
    }

    public function update(ExtensionDeviceRequest $request, Extension $extension, ExtensionDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        $entered = $request->entered();
        $changed = array_keys(array_filter($entered, fn (mixed $value, string $key): bool => $key === 'password' ? $value !== null : $device->getAttribute($key) !== $value, ARRAY_FILTER_USE_BOTH));
        $device = $this->devices->save($extension, $request->manifest(), $device, $entered);
        // Which fields, never their values: a user name or a setting may be a secret.
        $this->audit('updated', $user, $device, $request, ['changed' => $changed]);
        $this->toast('success', 'Device saved.');

        return back();
    }

    public function read(Extension $extension, ExtensionDevice $device): RedirectResponse
    {
        abort_if($extension->current_version_id === null || $extension->disabled_at !== null || ! $device->is_enabled, 409, __('This device is not read.'));
        $this->devices->readSoon($device);
        $this->toast('success', 'The device is read within a minute.');

        return back();
    }

    /** The limits of one figure; all of them empty removes them. */
    public function limits(ExtensionDeviceLimitsRequest $request, Extension $extension, ExtensionDevice $device, DeviceLimits $limits, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($limits->set($device, $request->string('metric')->value(), $request->bounds()), 404);
        $this->audit('limits_changed', $user, $device, $request, ['metric' => $request->string('metric')->value(), ...$request->bounds()]);
        if ($extension->current_version_id !== null && $extension->disabled_at === null && $device->is_enabled) {
            $this->devices->readSoon($device);
        }
        $this->toast('success', 'Limits saved. They apply from the next reading on.');

        return back();
    }

    /** Storages on the device that Proxmox reaches under another address. */
    public function storages(Request $request, Extension $extension, ExtensionDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        $asked = $request->validate(['storages' => ['present', 'array', 'max:500'], 'storages.*' => ['integer', 'distinct']]);
        $ids = array_map(intval(...), $asked['storages']);
        DeviceStorages::choose($device, $ids);
        $this->audit('storages_changed', $user, $device, $request, ['storages' => $device->networkStorages()->orderBy('name')->pluck('name')->all()]);
        $this->toast('success', 'Storages of the device saved.');

        return back();
    }

    public function destroy(Request $request, Extension $extension, ExtensionDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        $this->audit('deleted', $user, $device, $request);
        $device->delete();
        $this->toast('success', 'Device deleted with its history.');

        return to_route('admin.extensions.show', $extension);
    }

    /** @return array<string, mixed> */
    private function editing(Request $request, Extension $extension, User $user): array
    {
        $manage = $user->hasPermission(Permission::ExtensionsManage);

        return [
            'form' => $manage ? $this->pages->form($extension) : null,
            'certificate' => $request->session()->get('extension_certificate'),
            'manage' => $manage,
            'confirmed' => ExtensionController::confirmed($request),
        ];
    }

    /** @param array<string, mixed> $more */
    private function audit(string $action, User $user, ExtensionDevice $device, Request $request, array $more = []): void
    {
        AuditLog::record("extension_device.{$action}", $user, $device, ['extension' => $device->extension->key, 'host' => $device->host, ...$more], $request->ip());
    }
}
