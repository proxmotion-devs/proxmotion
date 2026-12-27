<?php

declare(strict_types=1);

namespace App\Support;

final class ThemeBuild
{
    public const API = '1.2';

    public const BUILTIN = ['default', 'harbor'];

    public static function supports(mixed $api): bool
    {
        if (! is_string($api) || ! preg_match('/\A(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $api, $parts)) {
            return false;
        }

        [$major, $minor] = explode('.', self::API);

        return $parts[1] === $major && (int) $parts[2] <= (int) $minor;
    }

    public static function hasThemeManagementPage(string $directory, string $public): bool
    {
        $path = $public.'/'.$directory.'/theme.json';
        if (! is_file($path)) {
            return false;
        }

        $registration = json_decode((string) file_get_contents($path), true);

        return ($registration['admin_themes'] ?? false) === true;
    }

    // Only Vite writes the registration file, after validating the complete ancestry.
    public static function directory(mixed $id, string $public): string
    {
        if ($id === 'default' || ! is_string($id) || ! preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $id)) {
            return 'build';
        }

        $directory = "build/themes/{$id}";
        $path = "{$public}/{$directory}";
        if (! is_file("{$path}/theme.json") || ! is_file("{$path}/manifest.json")) {
            return 'build';
        }

        $registration = json_decode((string) file_get_contents("{$path}/theme.json"), true);
        if (! is_array($registration) || ($registration['id'] ?? null) !== $id || ! self::supports($registration['api'] ?? null)) {
            return 'build';
        }

        return $directory;
    }
}
