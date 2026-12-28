<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionVersion;

/**
 * What the *Extensions* page shows (docs/adr/0109 §8).
 *
 * @phpstan-type Details array{key: string, name: string, version: string, publisher: string, fingerprint: string, category: string, description: string, notes: string|null, homepage: string|null, panel: string|null, dependencies: array<string, string>, requests: list<string>, connection: string, languages: list<string>, size: int}
 */
final readonly class ExtensionCenter
{
    public function __construct(private Extensions $extensions) {}

    /** @return list<array<string, mixed>> */
    public function installed(): array
    {
        return array_values(Extension::query()->orderBy('name')
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED), 'currentVersion.installer:id,name'])->get()
            ->map(fn (Extension $extension): array => $this->row($extension))->all());
    }

    /** @return Details */
    public function package(ExtensionPackage $package): array
    {
        return self::details($package->manifest, $package->publicKey, $package->languages(), $package->size());
    }

    /** @return array<string, mixed> */
    private function row(Extension $extension): array
    {
        $version = $extension->currentVersion;
        $row = ['key' => $extension->key, 'name' => $extension->name, 'version' => $version?->version,
            'installed_at' => $version?->created_at?->toIso8601String(), 'installed_by' => $version?->installer?->name,
            'state' => 'ready', 'problem' => null, 'details' => null];
        if ($version === null) {
            return [...$row, 'state' => 'damaged', 'problem' => 'The files of the extension are missing.'];
        }
        try {
            $manifest = $version->parsedManifest();
        } catch (InvalidExtension) {
            return [...$row, 'state' => 'incompatible', 'problem' => 'This version of the panel cannot read the extension.'];
        }
        $row['details'] = self::details($manifest, $extension->public_key, $version->languages, $version->size);
        if (! $manifest->isSupported() || ! $manifest->fitsPanel((string) config('proxmotion.version'))) {
            return [...$row, 'state' => 'incompatible', 'problem' => 'It was not made for this version of the panel.'];
        }
        try {
            $this->extensions->files($version, $extension->key);
        } catch (InvalidExtension) {
            return [...$row, 'state' => 'damaged', 'problem' => 'Its files were changed or cannot be read.'];
        }

        return $row;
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
            'fingerprint' => hash('sha256', (string) base64_decode($publicKey, true)), 'category' => $manifest->category,
            'description' => $manifest->description[$locale] ?? $manifest->description['en'],
            'notes' => $manifest->notes[$locale] ?? $manifest->notes['en'] ?? null,
            'homepage' => $manifest->homepage, 'panel' => $manifest->panel, 'dependencies' => $manifest->dependencies,
            'requests' => array_map(fn (AllowedRequest $request): string => "{$request->method} {$request->pattern}", $manifest->requests),
            'connection' => $manifest->scheme, 'languages' => $languages, 'size' => $size,
        ];
    }
}
