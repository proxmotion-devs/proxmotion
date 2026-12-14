<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\ThemePackages;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ThemeAssetController
{
    public function __invoke(ThemePackages $packages, string $theme, string $version, string $file): BinaryFileResponse
    {
        $key = $theme.'@'.$version;
        $data = $packages->installed($key);
        abort_unless(isset($data['files'][$file]), 404);
        $path = $packages->root().'/'.$key.'/'.$file;
        abort_unless(is_file($path) && hash_file('sha256', $path) === $data['files'][$file], 404);

        return response()->file($path, ['Content-Type' => ThemePackages::TYPES[pathinfo($file, PATHINFO_EXTENSION)], 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
