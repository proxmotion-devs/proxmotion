<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Infrastructure\OsIcons;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the uploaded icons of operating systems and OS templates
 * (docs/adr/0114) to everyone: billing systems show them to customers. An
 * SVG was cleaned when it was uploaded; opened by itself it still runs nothing.
 */
class OsIconController extends Controller
{
    public function __invoke(string $file): StreamedResponse
    {
        abort_unless(preg_match('/\A'.OsIcons::FILE_PATTERN.'\z/', $file) === 1, 404);

        $path = OsIcons::DIRECTORY.'/'.$file;

        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, $file, [
            'Content-Type' => OsIcons::TYPES[pathinfo($file, PATHINFO_EXTENSION)],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ], 'inline');
    }
}
