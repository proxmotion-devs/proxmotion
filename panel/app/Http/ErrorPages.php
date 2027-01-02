<?php

declare(strict_types=1);

namespace App\Http;

use App\Console\Commands\UpgradePanel;
use App\Domain\Errors\ErrorContext;
use App\Domain\Settings\Branding;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Inertia;
use RedisException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The panel's own page for errors of browser requests, instead of Laravel's
 * plain HTML (which Inertia shows in an overlay): forbidden, not found,
 * server error and maintenance. A server error keeps Laravel's page with its
 * stack trace while debugging; API requests and files keep their responses.
 * An expired page (CSRF token, 419) and too many requests (429) go back with
 * a toast instead, so a form in a dialog is not replaced by a page.
 */
final class ErrorPages
{
    public const array STATUSES = [403, 404, 500, 503];

    /** Paths that never answer with a page: the API, images, the console proxy. */
    private const array SKIPPED_PATHS = ['api/*', 'branding/*', 'os-icons/*', 'theme-assets/*', 'internal/*', 'build/*'];

    public static function respond(Response $response, Throwable $exception, Request $request): Response
    {
        // A Redis outage also prevents reading sessions and the cached branding/settings.
        // Return an independent response so rendering the error cannot reconnect to Redis.
        if ($exception instanceof RedisException) {
            $message = __('The panel is temporarily unavailable. Please try again shortly.');
            $headers = ['Retry-After' => '15', 'Cache-Control' => 'no-store'];

            if ($request->expectsJson() || $request->is('api/*', 'internal/*')) {
                return response()->json(['message' => $message], 503, $headers);
            }

            return response($message, 503, [...$headers, 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $status = $response->getStatusCode();

        if ($request->is('module-files/*')) {
            return response('', $status, ['Cache-Control' => 'no-store', 'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff']);
        }
        if ($request->routeIs('admin.modules.call')) {
            $message = match ($status) {
                419 => __('The page expired. Please try again.'),
                403 => __('You cannot call this module route.'),
                404 => __('Not found.'),
                429 => __('Too many requests. Wait a moment and try again.'),
                default => __('The module request was refused.'),
            };

            $headers = ['Cache-Control' => 'no-store'];
            if ($status === 429 && $response->headers->has('Retry-After')) {
                $headers['Retry-After'] = (string) $response->headers->get('Retry-After');
            }

            return response()->json(['message' => $message], $status, $headers);
        }
        if ($request->expectsJson() || $request->is(...self::SKIPPED_PATHS)) {
            return $response;
        }

        if ($status === 419) {
            if (! self::canGoBack($request)) {
                return $response;
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => __('The page expired. Please try again.')]);

            return redirect()->to(self::backTarget($request));
        }

        if ($status === 429) {
            if (! self::canGoBack($request)) {
                return $response;
            }

            $seconds = (int) $response->headers->get('Retry-After', '0');
            Inertia::flash('toast', ['type' => 'error', 'message' => $seconds > 0
                ? __('Too many requests. Try again in :seconds seconds.', ['seconds' => (string) $seconds])
                : __('Too many requests. Wait a moment and try again.')]);

            return redirect()->to(self::backTarget($request));
        }

        if (! in_array($status, self::STATUSES, true) || ($status === 500 && config('app.debug') === true)) {
            return $response;
        }

        return Inertia::render('errors/Show', [...self::shared($request), 'status' => $status, 'reference' => $status === 500 ? ErrorContext::correlation() : null,
            'stopped' => $status === 503 && app()->isDownForMaintenance() && UpgradePanel::stopped()])
            ->toResponse($request)
            ->setStatusCode($status);
    }

    /**
     * Only a form sent from a page goes back to it with a toast. A page itself
     * (a GET) keeps its plain answer: sent back to itself, it would be refused
     * again and loop.
     */
    private static function canGoBack(Request $request): bool
    {
        return ! $request->isMethodSafe();
    }

    /**
     * The page the request came from, when it is one of the panel's own pages;
     * the start page otherwise, so a forged Referer never sends anyone away.
     */
    private static function backTarget(Request $request): string
    {
        $referer = $request->headers->get('referer');
        $home = url('/');

        if (! is_string($referer) || $referer === '' || str_contains($referer, '\\')) {
            return $home;
        }

        if (str_starts_with($referer, '/') && ! str_starts_with($referer, '//')) {
            return $referer;
        }

        $parts = parse_url($referer);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return $home;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        $sameOrigin = $scheme === $request->getScheme()
            && strtolower($parts['host']) === strtolower($request->getHost())
            && $port === $request->getPort();

        return $sameOrigin ? $referer : $home;
    }

    /**
     * The props every page gets. A request that matched no route never ran
     * the middleware and has no session, so it gets only what needs none.
     *
     * @return array<string, mixed>
     */
    private static function shared(Request $request): array
    {
        try {
            return app(HandleInertiaRequests::class)->share($request);
        } catch (Throwable) {
            return [
                'name' => Branding::name(),
                'branding' => Branding::forPages(),
                'locale' => App::getLocale(),
                'availableLocales' => Locales::SUPPORTED,
                'auth' => ['user' => null],
                'errors' => (object) [],
            ];
        }
    }
}
