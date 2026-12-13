<?php

namespace App\Http\Middleware;

use App\Domain\Dashboard\Attention;
use App\Domain\Settings\Branding;
use App\Models\User;
use App\Support\Broadcasting\ReverbClient;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Remembers the page an Inertia visit showed as the session's previous URL.
     *
     * Pages are sent with `Referrer-Policy: no-referrer` (SecurityHeaders), so
     * `back()` falls back to the session, and Laravel records only full page
     * loads there (never XHR). Without this, saving anything on a page reached
     * by an Inertia link went back to the last page loaded in full, e.g. a
     * storage's checkbox on the cluster page opened the OS templates page.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($request->isMethod('GET') && $request->headers->has('X-Inertia') && ! $request->prefetch()
            && $request->route() !== null && $request->hasSession() && $response->getStatusCode() === 200) {
            $request->session()->setPreviousUrl($request->fullUrl());
        }

        return $response;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => Branding::name(),
            // docs/adr/0053; the root view reads the colour and favicon from it too.
            'branding' => Branding::forPages(),
            'locale' => App::getLocale(),
            'availableLocales' => Locales::SUPPORTED,
            'auth' => [
                'user' => $request->user(),
            ],
            // Live server statistics, for administrators only (docs/adr/0036, 0054).
            'reverb' => fn () => $request->user() === null ? null : ReverbClient::forPages(),
            // The bell's alerts on admin pages (docs/adr/0059 §5); partial reloads leave them out unless asked.
            'alerts' => fn () => $request->user() instanceof User && $request->routeIs('admin.*')
                ? app(Attention::class)->items($request->user())
                : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
