<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionVersion;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The extensions of this panel (docs/adr/0109 §8). The database holds the signed
 * packages; the files a version runs from are written from them.
 */
final readonly class Extensions
{
    public function __construct(private ExtensionPackages $packages) {}

    /**
     * What is wrong with installing a package here, as English keys with their values.
     *
     * @return list<array{key: string, params: array<string, string>}>
     */
    public function objections(ExtensionPackage $package): array
    {
        $manifest = $package->manifest;
        $found = [];
        if (! $manifest->isSupported()) {
            $found[] = ['key' => 'It needs a newer version of the panel.', 'params' => []];
        } elseif (! $manifest->fitsPanel((string) config('proxmotion.version'))) {
            $found[] = ['key' => 'It was made for panel versions :range.', 'params' => ['range' => (string) $manifest->panel]];
        }
        foreach ($manifest->missing($this->installedVersions()) as $id => $range) {
            $found[] = ['key' => 'It needs the extension :id :range.', 'params' => ['id' => $id, 'range' => $range]];
        }
        $installed = Extension::query()->where('key', $manifest->id)->first();
        if ($installed !== null) {
            $found[] = hash_equals($installed->public_key, $package->publicKey)
                ? ['key' => 'This extension is already installed. Uninstall it first.', 'params' => []]
                : ['key' => 'An extension with this ID is installed and was signed with another key.', 'params' => []];
        }

        return $found;
    }

    /**
     * Whether some installed extension was signed with this key, so an Owner accepted it before.
     */
    public function knowsPublisher(string $publicKey): bool
    {
        return Extension::query()->where('public_key', $publicKey)->exists();
    }

    /** @throws InvalidExtension */
    public function install(string $path, string $digest, User $user): Extension
    {
        return $this->locked(function () use ($path, $digest, $user): Extension {
            $package = $this->packages->read($path);
            if (! hash_equals($package->digest, $digest)) {
                throw new InvalidExtension([__('This is not the package you looked at. Choose it again.')]);
            }
            $objections = $this->objections($package);
            if ($objections !== []) {
                throw new InvalidExtension(array_map(fn (array $o): string => __($o['key'], $o['params']), $objections));
            }
            $manifest = $package->manifest;

            // Files left by an installation that failed belong to no record.
            $this->packages->remove($manifest->id, $manifest->version);
            $this->packages->unpack($package);
            try {
                return DB::transaction(function () use ($package, $manifest, $path, $user): Extension {
                    $extension = new Extension;
                    $extension->forceFill(['key' => $manifest->id, 'name' => $manifest->name, 'public_key' => $package->publicKey])->save();
                    $version = new ExtensionVersion;
                    $version->forceFill([
                        'extension_id' => $extension->id, 'version' => $manifest->version, 'digest' => $package->digest,
                        'manifest' => $package->files[ExtensionManifest::FILE], 'languages' => $package->languages(), 'size' => $package->size(),
                        'package' => base64_encode(File::get($path)), 'installed_by' => $user->id,
                    ])->save();
                    $extension->forceFill(['current_version_id' => $version->id])->save();

                    return $extension;
                });
            } catch (\Throwable $e) {
                $this->packages->remove($manifest->id, $manifest->version);
                throw $e;
            }
        });
    }

    /** @throws InvalidExtension */
    public function uninstall(Extension $extension): void
    {
        $this->locked(function () use ($extension): void {
            $needed = $this->neededBy($extension->key);
            if ($needed !== []) {
                throw new InvalidExtension([__('Other extensions need it: :names', ['names' => implode(', ', $needed)])]);
            }
            $versions = $extension->versions()->pluck('version')->all();
            $extension->delete();
            foreach ($versions as $version) {
                $this->packages->remove($extension->key, $version);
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
        $directory = $this->packages->path($key, $version->version);
        if (! is_dir($directory)) {
            return $this->locked(fn (): string => is_dir($directory) ? $directory : $this->write($version, $key));
        }
        if (! hash_equals($version->digest, $this->packages->installed($directory)->digest)) {
            throw new InvalidExtension(['The files of the extension belong to another package.']);
        }

        return $directory;
    }

    /** @return list<string> names of the installed extensions that need this one */
    private function neededBy(string $key): array
    {
        $names = [];
        foreach (Extension::query()->where('key', '!=', $key)->with(['currentVersion' => fn ($q) => $q->select(ExtensionVersion::LISTED)])->get() as $other) {
            try {
                if (isset($other->currentVersion?->parsedManifest()->dependencies[$key])) {
                    $names[] = $other->name;
                }
            } catch (InvalidExtension) {
                // A manifest this panel cannot read needs nothing it could give.
            }
        }

        return $names;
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
