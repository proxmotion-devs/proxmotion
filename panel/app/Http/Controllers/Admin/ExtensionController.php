<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Extensions\ExtensionCatalog;
use App\Domain\Extensions\ExtensionCenter;
use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\InvalidExtension;
use App\Domain\Extensions\Publishers;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExtensionPackageRequest;
use App\Jobs\ConfigureModule;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\ExtensionPublisher;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The *Extensions* page (docs/adr/0109 §8). */
final class ExtensionController extends Controller
{
    public function __construct(private readonly Extensions $extensions) {}

    public function index(Request $request, ExtensionCenter $center, Publishers $publishers, #[CurrentUser] User $user): Response
    {
        return Inertia::render('admin/extensions/Index', [
            'extensions' => $installed = $center->installed(),
            'moduleAccess' => $user->isOwner() && collect($installed)->contains(fn ($row) => isset($row['automation']))
                ? ['roles' => Role::query()->orderBy('name')->get(['id', 'name']), 'nodes' => Node::query()->inScope()->with('cluster:id,name')->orderBy('name')->get()->map(fn (Node $node) => [
                    'id' => $node->id, 'name' => $node->cluster->name.' / '.$node->name,
                ]), 'selected' => Extension::query()->installed()->get(['key', 'module_nodes'])->mapWithKeys(fn (Extension $e) => [$e->key => $e->module_nodes ?? []])]
                : null,
            'inspection' => $request->session()->get('extension_inspection'),
            'catalog' => $center->catalog(),
            'publishers' => $publishers->listing(),
            'manage' => $user->hasPermission(Permission::ExtensionsManage),
            'owner' => $user->isOwner(),
            'confirmed' => self::confirmed($request),
        ]);
    }

    /** Whether the password was confirmed lately, as every change needs. */
    public static function confirmed(Request $request): bool
    {
        return now()->unix() - (int) $request->session()->get('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout', 10800);
    }

    /** Asks for the password (password.confirm) before a package is chosen: a redirect would lose the file. */
    public function unlock(Request $request): RedirectResponse
    {
        $extension = Extension::query()->where('key', $request->string('extension')->toString())->first();

        return $extension === null ? to_route('admin.extensions.index') : to_route('admin.extensions.show', $extension);
    }

    public function inspect(ExtensionPackageRequest $request, ExtensionPackages $packages, ExtensionCenter $center, ExtensionCatalog $catalog, Publishers $publishers, #[CurrentUser] User $user): RedirectResponse
    {
        $package = $this->checked(fn () => $request->withPackage($catalog, fn (string $path) => $packages->read($path)));
        $trust = $publishers->trust($package->publicKey, $package->manifest->id, $package->digest);

        $changes = $this->extensions->changes($package);
        if (isset($changes['permissions'])) {
            $changes['permissions'] = ExtensionCenter::labels($changes['permissions']);
        }

        return back()->with('extension_inspection', [
            'digest' => $package->digest,
            'details' => $center->package($package),
            'changes' => $changes,
            'expands' => $this->extensions->expands($package),
            'objections' => $this->extensions->objections($package),
            'trust' => $trust,
            'allowed' => $user->isOwner() || in_array($trust, [Publishers::APPROVED, Publishers::TRUSTED], true),
        ]);
    }

    public function store(ExtensionPackageRequest $request, ExtensionPackages $packages, ExtensionCatalog $catalog, Publishers $publishers, #[CurrentUser] User $user): RedirectResponse
    {
        [$package, $trust, [$extension, $changes]] = $this->checked(fn () => $request->withPackage($catalog, function (string $path) use ($packages, $publishers, $request, $user): array {
            $package = $packages->read($path);

            return [$package, $publishers->trust($package->publicKey, $package->manifest->id, $package->digest),
                $this->extensions->install($path, (string) $request->string('digest'), $user, $request->boolean('trusted'), $request->validated('from'), $request->boolean('expansion'))];
        }));
        AuditLog::record($changes === null ? 'extension.installed' : 'extension.updated', $user, $extension, [
            ...($changes === null ? [] : ['from' => $changes['from'], 'new_requests' => $changes['requests'], 'new_permissions' => $changes['permissions'] ?? [], 'connection' => $changes['connection']]),
            'extension' => $extension->key, 'version' => $package->manifest->version, 'publisher' => $package->manifest->publisher,
            'fingerprint' => $package->fingerprint(), 'digest' => $package->digest, 'trust' => $trust,
        ], $request->ip());
        $changes === null ? $this->toast('success', 'Extension installed.') : $this->toast('success', 'Extension updated.');

        return back();
    }

    /** Downloads the catalog now instead of tonight. */
    public function refresh(ExtensionCatalog $catalog): RedirectResponse
    {
        abort_unless(ExtensionCatalog::enabled(), 409, __('The catalog is switched off.'));
        $catalog->refresh() ? $this->toast('success', 'The catalog is up to date.') : $this->toast('error', 'The catalog could not be downloaded. The last one is still used.');

        return back();
    }

    /** Whose packages may run is an Owner's decision (docs/adr/0109 §10). */
    public function publisher(Request $request, ExtensionPublisher $publisher, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);
        $trusted = (bool) $request->validate(['trusted' => 'required|boolean'])['trusted'];
        $this->checked(fn () => $this->extensions->trustPublisher($publisher, $trusted));
        AuditLog::record($trusted ? 'extension_publisher.trusted' : 'extension_publisher.withdrawn', $user, null, [
            'publisher' => $publisher->name, 'fingerprint' => hash('sha256', (string) base64_decode($publisher->public_key, true)),
        ], $request->ip());
        $trusted ? $this->toast('success', 'The extensions of the publisher may run again.') : $this->toast('success', 'The publisher is no longer trusted. Its extensions read nothing.');

        return back();
    }

    public function repair(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $this->checked(fn () => $this->extensions->repair($extension));
        AuditLog::record('extension.repaired', $user, $extension, ['extension' => $extension->key], $request->ip());
        $this->toast('success', 'The files of the extension were written again.');

        return back();
    }

    /** Goes back to the version the last update replaced. */
    public function rollback(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $version = (string) $request->validate(['version' => 'required|string|max:50'])['version'];
        $from = $this->checked(fn () => $this->extensions->rollback($extension, $version));
        AuditLog::record('extension.rolled_back', $user, $extension, ['extension' => $extension->key, 'from' => $from, 'to' => $version], $request->ip());
        $this->toast('success', 'The extension is back on its previous version.');

        return back();
    }

    public function destroy(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $this->checked(fn () => $this->extensions->uninstall($extension));
        AuditLog::record('extension.uninstalled', $user, $extension, ['extension' => $extension->key], $request->ip());
        $this->toast('success', 'Extension uninstalled.');

        return to_route('admin.extensions.index');
    }

    public function scope(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);
        $data = $request->validate(['nodes' => 'present|array|list|max:10000', 'nodes.*' => 'integer|distinct',
            'roles' => 'nullable|array|list|max:500', 'roles.*' => 'integer|distinct|exists:roles,id', 'configure' => 'boolean', 'billing' => 'boolean', 'feeds' => 'array|list|max:5', 'feeds.*' => 'string|distinct', 'schedule' => 'boolean', 'digest' => 'nullable|string']);
        $ids = Node::query()->inScope()->whereKey($data['nodes'])->pluck('id')->all();
        abort_unless(count($ids) === count($data['nodes']), 422);
        DB::transaction(function () use ($request, $extension, $ids, $user, $data): void {
            $locked = Extension::query()->installed()->lockForUpdate()->findOrFail($extension->id);
            $version = $locked->currentVersion ?? abort(404);
            $module = $version->parsedManifest()->module ?? abort(403);
            $feeds = $data['feeds'] ?? [];
            $schedule = $request->boolean('schedule');
            $configure = $request->boolean('configure');
            abort_if($configure && $module->onConfigure === null, 422);
            $billing = $request->boolean('billing');
            $roles = array_key_exists('roles', $data) ? ($data['roles'] === null ? null : array_map('intval', $data['roles'])) : $locked->module_roles;
            abort_if($billing && ! array_any($module->routes, fn (array $route): bool => $route['billing']), 422);
            abort_if(($feeds !== [] || $schedule || $billing || $configure || $roles !== $locked->module_roles) && ($data['digest'] ?? null) !== $version->digest, 409);
            abort_if(array_diff($feeds, $module->feeds) !== [] || ($schedule && $module->schedule === null), 422);
            $locked->forceFill(['module_job' => $configure ? (string) Str::uuid() : null, 'module_roles' => $roles, 'module_billing' => $billing, 'module_nodes' => $ids, 'module_feeds' => $feeds,
                'module_scheduler_id' => $schedule ? $user->id : null])->save();
            if ($locked->module_job !== null) {
                abort_unless($locked->admits($user) && $locked->disabled_at === null, 403);
                ConfigureModule::dispatch($locked->id, $user->id, $locked->module_job)->afterCommit();
            }
            AuditLog::record('extension.scope_changed', $user, $locked, ['extension' => $locked->key, 'nodes' => $ids,
                'roles' => $roles, 'billing' => $billing, 'feeds' => $feeds, 'schedule' => $schedule], $request->ip());
        });

        return back();
    }

    public function state(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $enabled = (bool) $request->validate(['enabled' => 'required|boolean'])['enabled'];
        $this->checked(fn () => $this->extensions->setEnabled($extension, $enabled));
        AuditLog::record($enabled ? 'extension.enabled' : 'extension.disabled', $user, $extension, ['extension' => $extension->key], $request->ip());
        $enabled ? $this->toast('success', 'Extension enabled.') : $this->toast('success', 'Extension disabled. Its devices are not read.');

        return back();
    }

    /** Deletes the devices and readings an uninstalled extension left. */
    public function destroyHistory(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $request->validate(['confirm' => ['required', Rule::in([$extension->key])]]);
        $devices = $extension->devices()->count();
        $this->checked(fn () => $this->extensions->deleteHistory($extension));
        AuditLog::record('extension.history_deleted', $user, null, ['extension' => $extension->key, 'devices' => $devices], $request->ip());
        $this->toast('success', 'The history of the extension was deleted.');

        return to_route('admin.extensions.index');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function checked(callable $work): mixed
    {
        try {
            return $work();
        } catch (InvalidExtension $e) {
            throw ValidationException::withMessages(['package' => array_map(fn (string $problem): string => (string) __($problem), $e->problems)]);
        }
    }
}
