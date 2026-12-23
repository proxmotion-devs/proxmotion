<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Settings\PanelSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The address customers download backups from (docs/adr/0086) serves nothing
 * else: no sign-in page, no billing API, no console.
 */
final class DownloadAddress
{
    /** The path of a download: the server's UUID, then the backup's. */
    public const string PATH = '#\A/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z#';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $host = self::name($request->getHost());

        // The panel's own address needs no look at the settings.
        if ($host === self::host(config('app.url')) || preg_match(self::PATH, $request->getPathInfo()) === 1) {
            return $next($request);
        }

        // Without a database or cache nothing works anyway, and /up has to say so itself.
        $downloads = self::host(rescue(static fn (): mixed => PanelSettings::get('download_url'), null, false));

        return $downloads !== null && $host === $downloads
            ? response(__('Not found.'), 404, ['Cache-Control' => 'no-store', 'Content-Type' => 'text/plain; charset=UTF-8'])
            : $next($request);
    }

    public static function host(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) ? self::name($host) : null;
    }

    /** With a dot at its end a name is still the same one, to DNS and to nginx. */
    public static function name(string $host): string
    {
        return rtrim(strtolower($host), '.');
    }
}
