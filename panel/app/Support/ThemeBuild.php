<?php

declare(strict_types=1);

namespace App\Support;

final class ThemeBuild
{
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
        if (! is_array($registration) || ($registration['id'] ?? null) !== $id || ($registration['api'] ?? null) !== '1.0') {
            return 'build';
        }

        return $directory;
    }
}
