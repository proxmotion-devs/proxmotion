<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\Permission;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\ExtensionVersion;

/**
 * What the *Extensions* page shows (docs/adr/0109 §8).
 *
 * @phpstan-type Details array{key: string, name: string, version: string, publisher: string, fingerprint: string|null, category: string, description: string, notes: string|null, homepage: string|null, panel: string|null, dependencies: array<string, string>, requests: list<string>, permissions: list<string>, connection: string|null, languages: list<string>, size: int}
 */
final readonly class ExtensionCenter
{
    public function __construct(private Extensions $extensions, private Publishers $publishers, private ExtensionCatalog $catalog) {}

    /** @return list<array<string, mixed>> */
    public function installed(): array
    {
        return array_values(Extension::query()->orderBy('name')
            ->withCount(['devices' => fn ($query) => $query->inScope(), 'devices as failing_count' => fn ($query) => $query->inScope()
                ->where('is_enabled', true)->whereNotIn('status', [ExtensionDevice::OK, ExtensionDevice::WAITING])])
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED), 'currentVersion.installer:id,name'])->get()
            ->map(fn (Extension $extension): array => $this->row($extension))->all());
    }

    /** @return Details */
    public function package(ExtensionPackage $package): array
    {
        return self::details($package->manifest, $package->publicKey, $package->languages(), $package->size());
    }

    /** @return array<string, mixed> */
    public function row(Extension $extension): array
    {
        $version = $extension->currentVersion;
        $row = ['key' => $extension->key, 'name' => $extension->name, 'version' => $version?->version,
            'installed_at' => $version?->created_at?->toIso8601String(), 'installed_by' => $version?->installer?->name,
            'devices' => (int) $extension->getAttribute('devices_count'), 'failing' => (int) $extension->getAttribute('failing_count'),
            // A disabled extension may also be damaged: what the button does depends on this alone.
            'enabled' => $extension->disabled_at === null,
            'state' => $extension->disabled_at === null ? 'ready' : 'disabled', 'problem' => null, 'details' => null, 'update' => null, 'trust' => null];
        if ($extension->uninstalled_at !== null) {
            return [...$row, 'state' => 'uninstalled'];
        }
        if ($version === null) {
            return [...$row, 'state' => 'damaged', 'problem' => self::problem('The files of the extension are missing.')];
        }
        $row['trust'] = $this->publishers->trust($extension->public_key, $extension->key, $version->digest);
        $row['update'] = $this->update($extension, $version);
        try {
            $manifest = $version->parsedManifest();
        } catch (InvalidExtension) {
            return [...$row, 'state' => 'incompatible', 'problem' => self::problem('This version of the panel cannot read the extension.')];
        }
        $row['details'] = self::details($manifest, $extension->public_key, $version->languages, $version->size);
        if ($manifest->module !== null) {
            $row['automation'] = ['roles' => $extension->module_roles, 'billing' => $extension->module_billing, 'onConfigure' => $manifest->module->onConfigure, 'reports' => array_column(array_filter($manifest->module->routes, fn (array $route): bool => $route['billing']), 'name'), 'feeds' => array_values($manifest->module->feeds), 'schedule' => $manifest->module->schedule,
                'digest' => $version->digest, 'enabled' => $extension->module_scheduler_id !== null, 'allowed' => $extension->module_feeds ?? []];
        }
        $refusal = in_array($row['trust'], [Publishers::REVOKED, Publishers::WITHDRAWN], true) ? $this->publishers->refusal($extension->public_key, $version->digest) : null;
        if ($refusal !== null) {
            return [...$row, 'state' => 'untrusted', 'problem' => $refusal];
        }
        if (! $manifest->isSupported() || ! $manifest->fitsPanel((string) config('proxmotion.version'))) {
            return [...$row, 'state' => 'incompatible', 'problem' => self::problem('It was not made for this version of the panel.')];
        }
        try {
            $this->extensions->files($version, $extension->key);
        } catch (InvalidExtension) {
            return [...$row, 'state' => 'damaged', 'problem' => self::problem('Its files were changed or cannot be read.')];
        }

        return $row;
    }

    /** The newer version the catalog offers for an installed extension. */
    private function update(Extension $extension, ExtensionVersion $version): ?string
    {
        $listed = $this->catalog->current()['extensions'][$extension->key] ?? null;
        $newest = $listed !== null && hash_equals($listed['key'], $extension->public_key) ? $this->catalog->newest($listed) : null;

        return $newest !== null && version_compare($newest['version'], $version->version, '>') ? $newest['version'] : null;
    }

    /**
     * What the catalog offers; installed ones are named with their version.
     *
     * @return array{enabled: bool, checked_at: string|null, failed: bool, extensions: list<array<string, mixed>>}
     */
    public function catalog(): array
    {
        $locale = app()->getLocale();
        $installed = Extension::query()->installed()->join('extension_versions', 'extension_versions.id', '=', 'extensions.current_version_id')->pluck('extension_versions.version', 'extensions.key')->all();
        $offers = [];
        foreach ($this->catalog->current()['extensions'] ?? [] as $listed) {
            $newest = $this->catalog->newest($listed);
            $offers[] = [
                'key' => $listed['id'], 'name' => $listed['name'], 'publisher' => $listed['publisher'], 'category' => $listed['category'],
                'description' => $listed['description'][$locale] ?? $listed['description']['en'], 'homepage' => $listed['homepage'],
                'version' => $newest['version'] ?? null, 'installed' => $installed[$listed['id']] ?? null,
            ];
        }

        return [...$this->catalog->state(), 'extensions' => $offers];
    }

    /** @return array{key: string, params: array<string, string>} */
    private static function problem(string $key): array
    {
        return ['key' => $key, 'params' => []];
    }

    /**
     * @param  list<string>  $languages
     * @return Details
     */
    private static function details(ExtensionManifest $manifest, string $publicKey, array $languages, int $size): array
    {
        $locale = app()->getLocale();

        return [
            'key' => $manifest->id, 'name' => $manifest->name, 'version' => $manifest->version, 'publisher' => $manifest->publisher,
            'fingerprint' => ExtensionPackage::fingerprintOf($publicKey), 'category' => $manifest->category,
            'description' => $manifest->description[$locale] ?? $manifest->description['en'],
            'notes' => $manifest->notes[$locale] ?? $manifest->notes['en'] ?? null,
            'homepage' => $manifest->homepage, 'panel' => $manifest->panel, 'dependencies' => $manifest->dependencies,
            'requests' => [...array_map(fn (AllowedRequest $request): string => "{$request->method} {$request->pattern}", $manifest->requests), ...($manifest->module?->capabilities() ?? [])],
            'permissions' => self::labels($manifest->module->permissions ?? []), 'connection' => $manifest->scheme, 'languages' => $languages, 'size' => $size,
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string> their names, as English keys
     */
    public static function labels(array $permissions): array
    {
        return array_map(fn (string $permission): string => Permission::from($permission)->label(), $permissions);
    }
}
