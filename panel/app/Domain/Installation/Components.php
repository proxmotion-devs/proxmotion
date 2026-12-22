<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use RuntimeException;
use stdClass;

/** @phpstan-type Package array{ecosystem:string,name:string,version:string} */
class Components
{
    /** @return list<Package> */
    public function installed(): array
    {
        $composer = self::read(base_path('vendor/composer/installed.json'));
        if (! is_array($composer->packages ?? null) || ! is_array($composer->{'dev-package-names'} ?? null)) {
            throw new RuntimeException;
        }
        $packages = [];
        foreach ($composer->packages as $package) {
            if (! in_array($package->name, $composer->{'dev-package-names'}, true)) {
                $packages[] = self::package('Packagist', $package->name, preg_replace('/^v(?=\d)/', '', $package->version));
            }
        }

        // Built into the panel's pages.
        array_push($packages, ...self::locked(base_path('package-lock.json')));

        foreach ([base_path('../console-proxy/package-lock.json'), base_path('../deploy/console-proxy/package-lock.json')] as $lock) {
            if (is_file($lock)) {
                return self::complete([...$packages, ...self::locked($lock)]);
            }
        }

        $built = self::manifest(self::read(base_path('components.json')), trim((string) file_get_contents(base_path('VERSION'))));

        return self::complete([...$packages, ...array_filter($built, fn (array $row): bool => $row['ecosystem'] === 'npm')]);
    }

    /** @return list<Package> the production packages of an npm lock file */
    private static function locked(string $lock): array
    {
        $packages = [];
        foreach (self::read($lock)->packages as $path => $package) {
            // Optional and peer ones serve the build: its binaries for other systems, and TypeScript.
            if ($path !== '' && ! array_intersect(['dev', 'optional', 'devOptional', 'peer'], array_keys((array) $package))) {
                $packages[] = self::package('npm', $package->name ?? preg_replace('~^.*node_modules/~', '', $path), $package->version);
            }
        }

        return $packages;
    }

    private static function read(string $path): stdClass
    {
        if (! is_file($path)) {
            throw new RuntimeException;
        }

        return json_decode((string) file_get_contents($path), false, 64, JSON_THROW_ON_ERROR);
    }

    /** @return list<Package> */
    public static function manifest(object $data, string $release): array
    {
        if (($data->release ?? null) !== $release || ! is_array($data->packages ?? null) || count($data->packages) > 500) {
            throw new RuntimeException;
        }

        $packages = [];
        foreach ($data->packages as $p) {
            $packages[] = self::package($p->ecosystem ?? '', $p->name ?? '', $p->version ?? '');
        }

        return self::complete($packages);
    }

    /** @return Package */
    private static function package(string $ecosystem, string $name, string $version): array
    {
        if (! in_array($ecosystem, ['Packagist', 'npm'], true)
            || ! preg_match('~\A@?[a-z0-9][a-zA-Z0-9._-]{0,99}(?:/[a-z0-9][a-zA-Z0-9._-]{0,99})?\z~', $name)
            || ! preg_match('/\A[0-9a-zA-Z][0-9a-zA-Z.+_-]{0,79}\z/', $version)) {
            throw new RuntimeException;
        }

        return compact('ecosystem', 'name', 'version');
    }

    /**
     * @param  list<Package>  $packages
     * @return list<Package>
     */
    private static function complete(array $packages): array
    {
        $packages = array_values(array_unique($packages, SORT_REGULAR));
        if (count($packages) > 500 || count(array_unique(array_column($packages, 'ecosystem'))) !== 2) {
            throw new RuntimeException;
        }

        return $packages;
    }
}
