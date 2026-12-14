<?php

namespace App\Http\Middleware;

use App\Domain\Dashboard\Attention;
use App\Domain\Settings\Branding;
use App\Domain\Settings\Themes;
use App\Models\User;
use App\Support\Broadcasting\ReverbClient;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Vite;
use Inertia\Middleware;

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
        // Reload open tabs when the operator switches the selected build.
        $themes = app(Themes::class);
        $key = $themes->active();
        $request->attributes->set('themePackage', $themes->entries($key));
        Vite::useBuildDirectory($themes->directory($key));

        return hash('sha256', $key.'|'.(Vite::manifestHash() ?? parent::version($request)));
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
            'manageThemes' => $request->user()?->can('manage-themes') ?? false,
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
