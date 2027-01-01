<?php

namespace App\Http\Middleware;

use App\Domain\Access\AccessScope;
use App\Domain\Dashboard\Attention;
use App\Domain\Extensions\Modules;
use App\Domain\Settings\Branding;
use App\Domain\Settings\CustomerMaintenance;
use App\Domain\Settings\Themes;
use App\Domain\Settings\ThemeSettings;
use App\Enums\Permission;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Support\Broadcasting\ReverbClient;
use App\Support\Locales;
use App\Support\ThemeBuild;
use App\Support\Time\PanelTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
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
        ['key' => $key, 'package' => $package, 'directory' => $directory] = self::theme($request);
        $user = $request->user();
        $entries = app(Themes::class)->entries($package, $user instanceof User && $user->theme === $key);
        $request->attributes->set('themePackage', $entries);
        Vite::useBuildDirectory($directory);

        return hash('sha256', $key.'|'.($entries['digest'] ?? '').'|'.(Vite::manifestHash() ?? parent::version($request)));
    }

    /**
     * The theme this page is built with.
     *
     * @return array{key: string, package: array<string, mixed>|null, directory: string}
     */
    private static function theme(Request $request): array
    {
        $themes = app(Themes::class);
        $user = $request->user();
        ['key' => $key, 'package' => $package] = $themes->activeSelection($user instanceof User ? $user : null);
        $directory = $themes->directory($key);
        if ($request->routeIs('admin.themes.index') && $key !== 'default') {
            // Existing compatible builds may predate this new Inertia component.
            $supportsPage = isset($package['script'])
                ? ($package['admin_themes'] ?? false) === true
                : ($directory === 'build' || Vite::isRunningHot() || ThemeBuild::hasThemeManagementPage($directory, public_path()));
            if (! $supportsPage) {
                $key = 'default';
                $directory = 'build';
                $package = null;
            }
        }

        return ['key' => $key, 'package' => $package, 'directory' => $directory];
    }

    /**
     * What the visitor adjusted in this theme (docs/adr/0113): the root view
     * reads the CSS on the first page, the browser on every later one.
     *
     * @return array{values: object, css: string}
     */
    private static function themeSettings(Request $request): array
    {
        ['key' => $key, 'package' => $package] = self::theme($request);
        $definitions = app(Themes::class)->settings($key, $package);
        $user = $request->user();
        $saved = ThemeSettings::saved($definitions, $key, $user instanceof User ? $user : null);

        return [
            'values' => (object) ThemeSettings::values($definitions, $saved),
            'css' => ThemeSettings::css($definitions, $saved),
        ];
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
        // Logging out clears the encryption key, so administrative data cannot be
        // recovered by going back through Inertia's history. Web Crypto is available
        // on HTTPS and loopback origins, including the local development panel.
        if ($request->user() instanceof User && ($request->secure() || in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]', '::1'], true))) {
            Inertia::encryptHistory();
        }

        return [
            ...parent::share($request),
            'name' => Branding::name(),
            'manageThemes' => self::passesAdminGates($request) && $request->user()->can('manage-themes'),
            // docs/adr/0053; the root view reads the colour and favicon from it too.
            'branding' => Branding::forPages(),
            'themeSettings' => fn (): array => self::themeSettings($request),
            'locale' => App::getLocale(),
            // What dates are shown in (docs/adr/0077).
            'timezone' => PanelTime::zone(),
            'availableLocales' => Locales::SUPPORTED,
            'auth' => [
                'user' => self::userDto($request->user()),
            ],
            // Live server statistics, for administrators only (docs/adr/0036, 0054): never before
            // the e-mail address is verified and two-factor authentication is set up.
            'reverb' => fn () => self::passesAdminGates($request) && $request->user()->hasPermission(Permission::ServersView)
                ? ReverbClient::forPages() : null,
            'customerMaintenance' => Inertia::always(fn () => self::passesAdminGates($request)
                ? CustomerMaintenance::status() : null),
            // The bell's alerts on admin pages (docs/adr/0059 §5); partial reloads leave them out unless asked.
            // In the user's own scope: a refusal is rendered outside the admin.scope middleware.
            'alerts' => fn () => self::passesAdminGates($request) && $request->routeIs('admin.*')
                && $request->user()->hasPermission(Permission::DashboardView)
                ? AccessScope::using(AccessScope::for($request->user()), fn (): array => app(Attention::class)->items($request->user()))
                : [],
            'moduleLinks' => fn (): array => self::passesAdminGates($request) ? match (true) {
                $request->routeIs('admin.servers.show') && $request->route('server') instanceof Server => app(Modules::class)->links($request->user(), $request->route('server')),
                $request->routeIs('admin.nodes.show') && $request->route('node') instanceof Node => app(Modules::class)->links($request->user(), $request->route('node')),
                $request->routeIs('admin.settings.edit') => app(Modules::class)->links($request->user(), null),
                default => [],
            } : [],
            'modules' => fn (): array => self::passesAdminGates($request) && $request->routeIs('admin.*')
                && $request->user()->hasPermission(Permission::ModulesUse) ? app(Modules::class)->menu($request->user()) : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * Explicit minimal user fields shared with Inertia pages (avoids leaking
     * future User columns when the full Eloquent model is serialized).
     *
     * @return array<string, mixed>|null
     */
    private static function userDto(?User $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'locale' => $user->locale,
            'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            // What the pages may offer (docs/adr/0067); the server checks every request again.
            'is_owner' => $user->isOwner(),
            'permissions' => array_map(fn (Permission $p): string => $p->value, $user->permissions()),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }

    /**
     * Whether the signed-in user passes the checks of admin pages (verified, 2fa).
     *
     * @phpstan-assert-if-true User $request->user()
     */
    private static function passesAdminGates(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User
            && $user->hasVerifiedEmail()
            && EnsureTwoFactorIsEnabled::satisfiedBy($user);
    }
}
