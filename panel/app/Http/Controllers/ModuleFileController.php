<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ModuleFiles;
use App\Domain\Extensions\Modules;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ModuleFileController
{
    public function __invoke(Request $request, Modules $modules, string $token, string $file): Response
    {
        abort_unless(ExtensionPackages::ui($file), 404);
        // The opaque frame uses anonymous requests. Never accept a session we cannot identify here.
        $visitor = $request->user();
        abort_if($visitor === null && $request->hasCookie((string) config('session.cookie')), 404);
        $extension = ModuleFiles::extension($token, $visitor instanceof User ? $visitor : null);
        $package = $modules->open($extension);
        abort_unless(isset($package->files[$file]), 404);

        // Use the bytes already compared with the signed list. In particular an SVG opened directly is inert.
        return response($package->files[$file], 200, [
            'Content-Type' => ExtensionPackages::TYPES[pathinfo($file, PATHINFO_EXTENSION)],
            'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; base-uri 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
