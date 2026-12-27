<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\ThemePackages;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ThemePreviewController
{
    public function __invoke(ThemePackages $packages, string $theme, string $version, string $digest): BinaryFileResponse
    {
        $key = $theme.'@'.$version;
        $data = $packages->installed($key);
        abort_unless(isset($data['files']['preview.png']) && hash_equals($data['digest'], $digest), 404);

        $path = $packages->root().'/'.$key.'/preview.png';
        abort_unless(is_file($path) && filesize($path) <= 524288
            && hash_file('sha256', $path) === $data['files']['preview.png'], 404);

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }
}
