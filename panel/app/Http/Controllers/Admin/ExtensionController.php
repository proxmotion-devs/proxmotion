<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Extensions\ExtensionCenter;
use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\InvalidExtension;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExtensionPackageRequest;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The *Extensions* page (docs/adr/0109 §8). */
final class ExtensionController extends Controller
{
    public function __construct(private readonly Extensions $extensions) {}

    public function index(Request $request, ExtensionCenter $center, #[CurrentUser] User $user): Response
    {
        return Inertia::render('admin/extensions/Index', [
            'extensions' => $center->installed(),
            'inspection' => $request->session()->get('extension_inspection'),
            'manage' => $user->hasPermission(Permission::ExtensionsManage),
            'confirmed' => now()->unix() - (int) $request->session()->get('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout', 10800),
        ]);
    }

    /** Asks for the password (password.confirm) before a package is chosen: a redirect would lose the file. */
    public function unlock(): RedirectResponse
    {
        return to_route('admin.extensions.index');
    }

    public function inspect(ExtensionPackageRequest $request, ExtensionPackages $packages, ExtensionCenter $center, #[CurrentUser] User $user): RedirectResponse
    {
        $package = $this->checked(fn () => $packages->read($request->file('package')->getRealPath()));
        $known = $this->extensions->knowsPublisher($package->publicKey);

        return back()->with('extension_inspection', [
            'digest' => $package->digest,
            'details' => $center->package($package),
            'objections' => $this->extensions->objections($package),
            'new_publisher' => ! $known,
            'allowed' => $known || $user->isOwner(),
        ]);
    }

    public function store(ExtensionPackageRequest $request, ExtensionPackages $packages, #[CurrentUser] User $user): RedirectResponse
    {
        $path = $request->file('package')->getRealPath();
        $package = $this->checked(fn () => $packages->read($path));
        if (! $user->isOwner() && ! $this->extensions->knowsPublisher($package->publicKey)) {
            throw ValidationException::withMessages(['package' => __('Only an Owner may install the first extension of a publisher.')]);
        }
        $extension = $this->checked(fn () => $this->extensions->install($path, (string) $request->string('digest'), $user));
        AuditLog::record('extension.installed', $user, $extension, [
            'extension' => $extension->key, 'version' => $package->manifest->version, 'publisher' => $package->manifest->publisher,
            'fingerprint' => $package->fingerprint(), 'digest' => $package->digest,
        ], $request->ip());
        $this->toast('success', 'Extension installed.');

        return back();
    }

    public function repair(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $this->checked(fn () => $this->extensions->repair($extension));
        AuditLog::record('extension.repaired', $user, $extension, ['extension' => $extension->key], $request->ip());
        $this->toast('success', 'The files of the extension were written again.');

        return back();
    }

    public function destroy(Request $request, Extension $extension, #[CurrentUser] User $user): RedirectResponse
    {
        $this->checked(fn () => $this->extensions->uninstall($extension));
        AuditLog::record('extension.uninstalled', $user, $extension, ['extension' => $extension->key], $request->ip());
        $this->toast('success', 'Extension uninstalled.');

        return back();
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
