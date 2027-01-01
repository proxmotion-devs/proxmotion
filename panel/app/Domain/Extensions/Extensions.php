<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\ExtensionPublisher;
use App\Models\ExtensionVersion;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The extensions of this panel (docs/adr/0109 §8 and §9). The database holds the signed
 * packages; the files a version runs from are written from them.
 */
final readonly class Extensions
{
    public function __construct(private ExtensionPackages $packages, private Publishers $publishers, private ExtensionCatalog $catalog) {}

    /**
     * What is wrong with installing a package here, as English keys with their values.
     *
     * @return list<array{key: string, params: array<string, string>}>
     */
    public function objections(ExtensionPackage $package): array
    {
        $manifest = $package->manifest;
        $found = $this->misfits($manifest, $package->publicKey, $package->digest);
        if ($this->publishers->refusal($package->publicKey, $package->digest) === null && $this->catalog->impersonates($manifest->publisher, $package->publicKey)) {
            $found[] = ['key' => 'It names the publisher :name, but is not signed with the key of that publisher.', 'params' => ['name' => $manifest->publisher]];
        }
        if ($package->publicKey === '' && ! $this->catalog->fresh()->approves('', $manifest->id, $package->digest)) {
            // Nobody vouches for it, so not even an Owner can accept it.
            $found[] = ['key' => 'It is not signed, and the catalog does not list it.', 'params' => []];
        }
        $extension = Extension::query()->where('key', $manifest->id)->first();
        if ($extension !== null && ! hash_equals($extension->public_key, $package->publicKey)) {
            $found[] = $extension->uninstalled_at === null
                ? ['key' => 'An extension with this ID is installed and was signed with another key.', 'params' => []]
                : ['key' => 'The panel still has the history of an extension with this ID that was signed with another key. Delete the history first.', 'params' => []];
        } elseif (($current = $this->installedVersions()[$manifest->id] ?? null) !== null) {
            if (version_compare($manifest->version, $current, '<=')) {
                $found[] = ['key' => 'Version :version is installed. Choose a newer one.', 'params' => ['version' => $current]];
            }
        }

        return $found;
    }

    /**
     * Why a version cannot run here, whether it is installed or gone back to.
     *
     * @return list<array{key: string, params: array<string, string>}>
     */
    private function misfits(ExtensionManifest $manifest, string $publicKey, string $digest): array
    {
        $found = [];
        if (! $manifest->isSupported()) {
            $found[] = ['key' => 'It needs a newer version of the panel.', 'params' => []];
        } elseif (! $manifest->fitsPanel((string) config('proxmotion.version'))) {
            $found[] = ['key' => 'It was made for panel versions :range.', 'params' => ['range' => (string) $manifest->panel]];
        }
        $refusal = $this->publishers->refusal($publicKey, $digest);
        if ($refusal !== null) {
            $found[] = $refusal;
        }
        foreach ($manifest->missing($this->installedVersions()) as $id => $range) {
            $found[] = ['key' => 'It needs the extension :id :range.', 'params' => ['id' => $id, 'range' => $range]];
        }
        foreach ($this->dependants($manifest->id) as $other) {
            if (isset($other->missing([$manifest->id => $manifest->version])[$manifest->id])) {
                $found[] = ['key' => ':name needs version :range of it.', 'params' => ['name' => $other->name, 'range' => $other->dependencies[$manifest->id]]];
            }
        }

        return $found;
    }

    /**
     * The version an update replaced, which rollback() goes back to.
     *
     * @return array{version: string, problems: list<array{key: string, params: array<string, string>}>, unencrypted: bool}|null null when none is kept
     */
    public function previous(Extension $extension): ?array
    {
        $previous = $this->kept($extension);
        if ($previous === null) {
            return null;
        }
        try {
            $manifest = $previous->parsedManifest();
        } catch (InvalidExtension) {
            return ['version' => $previous->version, 'problems' => [['key' => 'This version of the panel cannot read the extension.', 'params' => []]], 'unencrypted' => false];
        }
        try {
            $scheme = $extension->currentVersion()->select(ExtensionVersion::LISTED)->first()?->parsedManifest()->scheme;
        } catch (InvalidExtension) {
            $scheme = null;
        }

        return [
            'version' => $previous->version, 'problems' => $this->misfits($manifest, $extension->public_key, $previous->digest),
            'unencrypted' => $manifest->scheme === 'http' && $scheme !== 'http',
        ];
    }

    private function kept(Extension $extension): ?ExtensionVersion
    {
        return $extension->current_version_id === null ? null
            : $extension->versions()->select(ExtensionVersion::LISTED)->whereKeyNot($extension->current_version_id)->latest('id')->first();
    }

    /**
     * Goes back to the version the last update replaced. It needs nothing of the
     * current one, so it also gets rid of a version that cannot be read. The devices
     * and their history stay; what the newer version remembered of them does not.
     *
     * @param  string  $version  the version the administrator agreed to
     * @return string the version that was given up
     *
     * @throws InvalidExtension
     */
    public function rollback(Extension $extension, string $version): string
    {
        return $this->locked(function () use ($extension, $version): string {
            $extension = Extension::query()->installed()->find($extension->id);
            $target = $extension === null ? null : $this->kept($extension);
            $previous = $extension === null ? null : $this->previous($extension);
            if ($extension === null || $target === null || $previous === null || $target->version !== $version) {
                throw new InvalidExtension([__('The panel no longer has that version. Reload the page.')]);
            }
            if ($previous['problems'] !== []) {
                throw new InvalidExtension(array_map(fn (array $o): string => __($o['key'], $o['params']), $previous['problems']));
            }
            $given = $extension->current_version_id;
            $name = (string) $extension->versions()->whereKey($given)->value('version');
            // Before anything else changes: a stored package that cannot be read leaves the current version running.
            $this->packages->remove($extension->key, $target->version);
            $this->write($target, $extension->key);
            try {
                DB::transaction(function () use ($extension, $target, $given, $previous): void {
                    $extension->forceFill(['current_version_id' => $target->id, 'name' => $target->parsedManifest()->name])->save();
                    // Gone, so that it can be installed again.
                    $extension->versions()->whereKey($given)->delete();
                    $extension->devices()->toBase()->update(['state' => null]);
                    if ($previous['unencrypted']) {
                        $this->forgetSignIns($extension);
                    }
                    $this->interrupt($extension, $target->parsedManifest());
                });
            } catch (\Throwable $e) {
                $this->packages->remove($extension->key, $target->version);
                throw $e;
            }
            $this->packages->remove($extension->key, $name);

            return $name;
        });
    }

    /**
     * The installed extensions a version of the panel cannot run, by name, with the
     * version of the catalog that fits it.
     *
     * @return array{installed: int, unfit: array<string, string|null>}
     */
    public function unfitFor(string $panel): array
    {
        $extensions = Extension::query()->installed()->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)])->orderBy('name')->get();
        $unfit = [];
        foreach ($extensions as $extension) {
            try {
                $manifest = $extension->currentVersion?->parsedManifest();
            } catch (InvalidExtension) {
                $manifest = null;
            }
            if ($manifest !== null && $manifest->isSupported() && $manifest->fitsPanel($panel)) {
                continue;
            }
            $listed = $this->catalog->current()['extensions'][$extension->key] ?? null;
            $newest = $listed !== null && hash_equals($listed['key'], $extension->public_key) ? $this->catalog->newest($listed, $panel) : null;
            $unfit[$extension->name] = $newest !== null && version_compare($newest['version'], (string) $extension->currentVersion?->version, '>') ? $newest['version'] : null;
        }

        return ['installed' => $extensions->count(), 'unfit' => $unfit];
    }

    /**
     * What a package changes about the installed version it would replace.
     *
     * @return array{from: string, requests: list<string>, permissions?: list<string>, connection: array{from: string, to: string}|null, unencrypted: bool}|null null when it is not installed
     */
    public function changes(ExtensionPackage $package): ?array
    {
        $version = Extension::query()->where('key', $package->manifest->id)->first()?->currentVersion()->select(ExtensionVersion::LISTED)->first();
        if ($version === null) {
            return null;
        }
        try {
            $old = $version->parsedManifest();
        } catch (InvalidExtension) {
            $old = null;
        }
        $requests = fn (?ExtensionManifest $manifest): array => [...array_map(fn (AllowedRequest $request): string => "{$request->method} {$request->pattern}", $manifest->requests ?? []), ...($manifest?->module?->capabilities() ?? [])];
        $new = $package->manifest;

        return [
            'from' => $version->version, 'requests' => array_values(array_diff($requests($new), $requests($old))),
            ...($new->module === null ? [] : ['permissions' => array_values(array_diff($new->module->permissions, $old->module->permissions ?? []))]),
            'connection' => $old !== null && [$old->scheme, $old->auth] === [$new->scheme, $new->auth] ? null
                : ['from' => $old === null ? '?' : ($old->scheme === null ? '—' : "{$old->scheme}, {$old->auth}"),
                    'to' => $new->scheme === null ? '—' : "{$new->scheme}, {$new->auth}"],
            // The saved sign-ins were entered for an encrypted connection.
            'unencrypted' => $new->scheme === 'http' && $old?->scheme !== 'http',
        ];
    }

    /** Whether an update may do more than the installed version: the administrator has to agree again. */
    public function expands(ExtensionPackage $package): bool
    {
        $changes = $this->changes($package);

        return $changes !== null && (($changes['permissions'] ?? []) !== [] || $changes['requests'] !== [] || $changes['connection'] !== null);
    }

    /**
     * Installs a package, or replaces an older version of it. Devices and their
     * history stay, also those left by an uninstalled one.
     *
     * @param  bool  $trusted  whether an Owner agreed to trust its publisher
     * @param  string|null  $from  the installed version the administrator compared it with
     * @param  bool  $expansion  whether they agreed to what it may do more than that one
     * @return array{Extension, array{from: string, requests: list<string>, permissions?: list<string>, connection: array{from: string, to: string}|null, unencrypted: bool}|null} with what it changed
     *
     * @throws InvalidExtension
     */
    public function install(string $path, string $digest, User $user, bool $trusted = false, ?string $from = null, bool $expansion = false): array
    {
        return $this->locked(function () use ($path, $digest, $user, $trusted, $from, $expansion): array {
            $package = $this->packages->read($path);
            if (! hash_equals($package->digest, $digest)) {
                throw new InvalidExtension([__('This is not the package you looked at. Choose it again.')]);
            }
            $objections = $this->objections($package);
            if ($objections !== []) {
                throw new InvalidExtension(array_map(fn (array $o): string => __($o['key'], $o['params']), $objections));
            }
            $changes = $this->changes($package);
            if (($changes['from'] ?? null) !== $from) {
                throw new InvalidExtension([__('Another version was installed meanwhile. Look at the package again.')]);
            }
            if (! $expansion && $this->expands($package)) {
                if (($changes['permissions'] ?? []) !== []) {
                    throw new InvalidExtension([__('This version needs more panel permissions. Agree to them first.')]);
                }
                throw new InvalidExtension([__('This version may send new requests or connects in another way. Agree to that first.')]);
            }
            $manifest = $package->manifest;
            // Accepting a publisher is an Owner's decision; an approved package needs none.
            $accepted = ! in_array($this->publishers->trust($package->publicKey, $manifest->id, $package->digest), [Publishers::APPROVED, Publishers::TRUSTED], true);
            if ($accepted && ! $user->isOwner()) {
                throw new InvalidExtension([__('Only an Owner may install the first extension of a publisher.')]);
            }
            if ($accepted && ! $trusted) {
                throw new InvalidExtension([__('The catalog no longer approves this package. Look at it again.')]);
            }

            // Files left by an installation that failed belong to no record.
            $this->packages->remove($manifest->id, $manifest->version);
            $this->packages->unpack($package);
            try {
                [$extension, $old] = DB::transaction(function () use ($package, $manifest, $path, $user, $accepted, $changes): array {
                    $extension = Extension::query()->where('key', $manifest->id)->first() ?? new Extension;
                    $old = $extension->current_version_id;
                    $extension->forceFill([
                        'key' => $manifest->id, 'name' => $manifest->name, 'public_key' => $package->publicKey, 'uninstalled_at' => null,
                        'disabled_at' => $extension->uninstalled_at === null ? $extension->disabled_at : null,
                    ])->save();
                    $version = new ExtensionVersion;
                    $version->forceFill([
                        'extension_id' => $extension->id, 'version' => $manifest->version, 'digest' => $package->digest,
                        'manifest' => $package->files[ExtensionManifest::FILE], 'languages' => $package->languages(), 'size' => $package->size(),
                        'package' => base64_encode(File::get($path)), 'installed_by' => $user->id,
                    ])->save();
                    $extension->forceFill(['current_version_id' => $version->id])->save();
                    // Kept: this version and the one before it.
                    $extension->versions()->whereKeyNot($version->id)->when($old !== null, fn ($query) => $query->whereKeyNot($old))->delete();
                    if ($changes['unencrypted'] ?? false) {
                        $this->forgetSignIns($extension);
                    }
                    $this->interrupt($extension, $manifest);
                    if ($package->publicKey !== '') {
                        $this->publishers->record($manifest->publisher, $package->publicKey, $accepted ? $user : null);
                    }

                    return [$extension, $old === null ? null : $extension->versions()->whereKey($old)->value('version')];
                });
            } catch (\Throwable $e) {
                $this->packages->remove($manifest->id, $manifest->version);
                throw $e;
            }
            if ($old !== null) {
                $this->packages->remove($manifest->id, $old);
            }

            return [$extension, $changes];
        });
    }

    /** A disabled extension reads nothing; running readings are dropped. */
    public function setEnabled(Extension $extension, bool $enabled): void
    {
        $this->locked(fn () => DB::transaction(function () use ($extension, $enabled): void {
            Extension::query()->installed()->whereKey($extension->id)->firstOrFail()->forceFill(['disabled_at' => $enabled ? null : now()])->save();
            $this->interrupt($extension);
        }));
    }

    /**
     * Removes the packages, files and credentials. The devices and their history
     * stay until deleteHistory(); nothing is sent to a device.
     *
     * @throws InvalidExtension
     */
    public function uninstall(Extension $extension): void
    {
        $this->locked(function () use ($extension): void {
            $needed = array_map(fn (ExtensionManifest $other): string => $other->name, $this->dependants($extension->key));
            if ($needed !== []) {
                throw new InvalidExtension([__('Other extensions need it: :names', ['names' => implode(', ', $needed)])]);
            }
            $versions = $extension->versions()->pluck('version')->all();
            DB::transaction(function () use ($extension): void {
                Extension::query()->lockForUpdate()->find($extension->id);
                if ($extension->devices()->doesntExist() && $extension->moduleValues()->doesntExist()) {
                    $extension->delete();

                    return;
                }
                $extension->devices()->toBase()->update([
                    'username' => null, 'password' => null, 'state' => null, 'is_enabled' => false,
                    'status' => ExtensionDevice::WAITING, 'error' => null, 'claimed_until' => null, 'next_read_at' => null,
                ]);
                $extension->forceFill(['current_version_id' => null, 'module_nodes' => null, 'disabled_at' => null, 'uninstalled_at' => now()])->save();
                $extension->versions()->delete();
            });
            foreach ($versions as $version) {
                $this->packages->remove($extension->key, $version);
            }
        });
    }

    /** Deletes what an uninstalled extension left: its devices and everything read from them. */
    public function deleteHistory(Extension $extension): void
    {
        $this->locked(function () use ($extension): void {
            if (Extension::query()->whereKey($extension->id)->whereNotNull('uninstalled_at')->delete() !== 1) {
                throw new InvalidExtension([__('Uninstall the extension first.')]);
            }
        });
    }

    /** Writes the files of a version again from its stored package. */
    public function repair(Extension $extension): void
    {
        $this->locked(function () use ($extension): void {
            $version = $extension->versions()->whereKey($extension->current_version_id)->firstOrFail();
            $this->packages->remove($extension->key, $version->version);
            $this->write($version, $extension->key);
        });
    }

    /**
     * The checked files of a version. Missing ones are written from the stored
     * package (another host, a restored panel backup); changed ones are refused.
     *
     * @throws InvalidExtension
     */
    public function files(ExtensionVersion $version, string $key): string
    {
        $this->checked($version, $key);

        return $this->packages->path($key, $version->version);
    }

    /** Shared by device readings and modules. A menu reads one snapshot of the catalog and publishers. */
    public function checkRun(Extension $extension, ExtensionVersion $version, ExtensionManifest $manifest, bool $menu = false): void
    {
        if ($extension->disabled_at !== null || $extension->uninstalled_at !== null || $extension->current_version_id !== $version->id
            || $version->extension_id !== $extension->id || ! $manifest->isSupported() || ! $manifest->fitsPanel((string) config('proxmotion.version'))) {
            throw new InvalidExtension(['It was not made for this version of the panel.']);
        }
        $refused = $menu
            ? in_array($this->publishers->trust($extension->public_key, $extension->key, $version->digest), [Publishers::REVOKED, Publishers::WITHDRAWN], true)
            : $this->publishers->refusal($extension->public_key, $version->digest) !== null;
        if ($refused) {
            throw new InvalidExtension(['The extension may no longer run. Its page says why.']);
        }
    }

    public function checked(ExtensionVersion $version, string $key): ExtensionPackage
    {
        $directory = $this->packages->path($key, $version->version);
        if (! is_dir($directory)) {
            $this->locked(fn (): string => is_dir($directory) ? $directory : $this->write($version, $key));
        }
        $package = $this->packages->installed($directory);
        if (! hash_equals($version->digest, $package->digest) || $package->manifest->id !== $key
            || $version->version !== $package->manifest->version || $version->manifest !== $package->files[ExtensionManifest::FILE]) {
            throw new InvalidExtension(['The files of the extension belong to another package.']);
        }

        return $package;
    }

    /** An Owner trusts a publisher or no longer does; then nothing it signed runs. */
    public function trustPublisher(ExtensionPublisher $publisher, bool $trusted): void
    {
        $this->locked(fn () => DB::transaction(function () use ($publisher, $trusted): void {
            $this->publishers->change($publisher, $trusted);
            Extension::query()->installed()->where('public_key', $publisher->public_key)->get()->each(fn (Extension $extension) => $this->interrupt($extension));
        }));
    }

    /** The sign-ins were entered for an encrypted connection: they are entered again, and the devices enabled. */
    private function forgetSignIns(Extension $extension): void
    {
        $extension->devices()->toBase()->update(['username' => null, 'password' => null, 'is_enabled' => false]);
        DeviceAlerts::stop($extension->devices()->pluck('id')->all());
    }

    /** Ends what is read now, whose result is then dropped, and reads the devices again. */
    private function interrupt(Extension $extension, ?ExtensionManifest $manifest = null): void
    {
        if ($manifest !== null && $manifest->scheme === null) {
            $extension->devices()->toBase()->update(['is_enabled' => false, 'claimed_until' => null, 'next_read_at' => null]);
            DeviceAlerts::stop($extension->devices()->pluck('id')->all());

            return;
        }
        $extension->devices()->toBase()->update(['claimed_until' => null, 'next_read_at' => now()]);
    }

    /** @return list<ExtensionManifest> of the installed extensions that need this one */
    private function dependants(string $key): array
    {
        $found = [];
        foreach (Extension::query()->installed()->where('key', '!=', $key)->with(['currentVersion' => fn ($q) => $q->select(ExtensionVersion::LISTED)])->get() as $other) {
            try {
                $manifest = $other->currentVersion?->parsedManifest();
            } catch (InvalidExtension) {
                continue; // A manifest this panel cannot read needs nothing it could give.
            }
            if (isset($manifest->dependencies[$key])) {
                $found[] = $manifest;
            }
        }

        return $found;
    }

    /** @return array<string, string> */
    private function installedVersions(): array
    {
        return Extension::query()->join('extension_versions', 'extension_versions.id', '=', 'extensions.current_version_id')
            ->pluck('extension_versions.version', 'extensions.key')->all();
    }

    private function write(ExtensionVersion $version, string $key): string
    {
        $stored = ExtensionVersion::query()->whereKey($version->id)->value('package');
        $path = tempnam(sys_get_temp_dir(), 'extension');
        if ($path === false) {
            throw new RuntimeException('Could not write the extension.');
        }
        try {
            File::put($path, (string) base64_decode((string) $stored, true));
            $package = $this->packages->read($path);
        } finally {
            File::delete($path);
        }
        if (! hash_equals($version->digest, $package->digest) || $package->manifest->id !== $key) {
            throw new InvalidExtension(['The stored package of the extension was changed.']);
        }

        return $this->packages->unpack($package);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(Closure $work): mixed
    {
        try {
            return Cache::lock('manage-extensions', 120)->block(10, $work);
        } catch (LockTimeoutException) {
            throw new InvalidExtension([__('Extensions are being changed right now. Try again in a moment.')]);
        }
    }
}
