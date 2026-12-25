<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\ThemePackages;
use App\Domain\Settings\Themes;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ThemeAssetController
{
    public function __invoke(Request $request, Themes $themes, ThemePackages $packages, string $theme, string $version, string $digest, string $file): BinaryFileResponse
    {
        $key = $theme.'@'.$version;
        $personal = $request->routeIs('theme.personal-asset');
        if ($personal) {
            $user = $request->user();
            abort_unless($user instanceof User && $user->theme === $key && $themes->active($user) === $key, 404);
        } else {
            abort_unless($themes->active() === $key, 404);
        }
        $data = $packages->installed($key);
        abort_unless(isset($data['files'][$file]) && hash_equals($data['digest'], $digest), 404);
        $path = $packages->root().'/'.$key.'/'.$file;
        abort_unless(is_file($path) && hash_file('sha256', $path) === $data['files'][$file], 404);

        $response = response()->file($path, [
            'Cache-Control' => $personal ? 'no-store' : 'public, max-age=31536000, immutable',
            'Content-Type' => ThemePackages::TYPES[pathinfo($file, PATHINFO_EXTENSION)],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
        if ($personal) {
            $response->setPrivate();
        }

        return $response;
    }
}
