<?php

namespace App\Providers;

use App\Http\Middleware\StartSession;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Broadcasting\ReverbFallback;
use App\Support\Database\SqliteConnector;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // `php artisan serve` hands its PHP server only the variables listed here. Without TEMP and TMP,
        // PHP on Windows uses C:\Windows as its temporary directory, where Symfony Process cannot
        // write a command's output, so the App Store's refresh could not run git (docs/adr/0041).
        ServeCommand::$passthroughVariables = array_values(array_unique([...ServeCommand::$passthroughVariables, 'TEMP', 'TMP', 'TMPDIR']));

        // IMMEDIATE SQLite transactions on PHP 8.3 too (config/database.php).
        $this->app->bind('db.connector.sqlite', SqliteConnector::class);

        // Remembers Inertia's page visits for redirects back (App\Http\Middleware\StartSession).
        $this->app->singleton(BaseStartSession::class, fn ($app) => new StartSession(
            $app->make(SessionManager::class),
            fn () => $app->make(CacheFactory::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        $appUrl = config('app.url');

        if (is_string($appUrl) && $appUrl !== '') {
            // Pin generated URLs (password resets, verifications, signed console links) to APP_URL
            // so untrusted Host headers can never poison links sent to admins or customers.
            URL::forceRootUrl(rtrim($appUrl, '/'));
        }

        Gate::define('manage-themes', static function (User $user): bool {
            $admins = config('proxmotion.theme_admins');

            return $admins === '*' || in_array($user->uuid, array_map('trim', explode(',', (string) $admins)), true);
        });

        // Before the channels are registered (bootstrap/app.php, after boot): an unconfigured Reverb must not stop the panel.
        ReverbFallback::apply(config());

        AboutCommand::add('Proxmotion', fn (): array => ['Version' => config('proxmotion.version')]);

        // Billing API (docs/adr/0008): per token, set by AuthenticateApiToken.
        RateLimiter::for('api', function (Request $request): Limit {
            $token = $request->attributes->get('api_token');

            return Limit::perMinute(120)->by($token instanceof ApiToken ? 'token:'.$token->id : 'ip:'.$request->ip());
        });

        // The console proxy (docs/adr/0002), already authenticated: heartbeats of open sessions
        // (4 a minute each) apart from redeems, so failed tickets never starve the sessions.
        RateLimiter::for('console-proxy', fn (Request $request): Limit => $request->routeIs('internal.console.heartbeat')
            ? Limit::perMinute(6000)->by('console-proxy:heartbeat')
            : Limit::perMinute(600)->by('console-proxy:redeem'));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
