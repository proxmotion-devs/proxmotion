<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\ThemePackages;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ThemeAssetController
{
    public function __invoke(ThemePackages $packages, string $theme, string $version, string $digest, string $file): BinaryFileResponse
    {
        $key = $theme.'@'.$version;
        abort_unless(! config('proxmotion.force_default') && PanelSettings::theme() === $key, 404);
        $data = $packages->installed($key);
        abort_unless(isset($data['files'][$file]) && hash_equals($data['digest'], $digest), 404);
        $path = $packages->root().'/'.$key.'/'.$file;
        abort_unless(is_file($path) && hash_file('sha256', $path) === $data['files'][$file], 404);

        return response()->file($path, ['Cache-Control' => 'public, max-age=31536000, immutable', 'Content-Type' => ThemePackages::TYPES[pathinfo($file, PATHINFO_EXTENSION)], 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
