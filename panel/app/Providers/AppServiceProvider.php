<?php

namespace App\Providers;

use App\Console\Commands\UpgradePanel;
use App\Domain\Backups\SmbAdapter;
use App\Domain\Backups\SmbShare;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\ErrorSubscriber;
use App\Domain\Google\GoogleDrive;
use App\Domain\Google\GoogleDriveAdapter;
use App\Domain\Health\HealthSource;
use App\Domain\Health\PanelHealthSource;
use App\Domain\Settings\PanelMail;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Middleware\StartSession;
use App\Models\ApiToken;
use App\Models\Server;
use App\Models\User;
use App\Support\Broadcasting\ReverbFallback;
use App\Support\Database\SqliteConnector;
use App\Support\Time\ClockedGoogle2FA;
use App\Support\Time\InternetClock;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Route as MatchedRoute;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use League\Flysystem\Filesystem;
use PragmaRX\Google2FA\Google2FA;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HealthSource::class, PanelHealthSource::class);
        // Remembers per process which exceptions are recorded already (docs/adr/0073).
        $this->app->singleton(ErrorRecorder::class);
        $this->app->singleton(ErrorSubscriber::class);
        // `php artisan serve` hands its PHP server only the variables listed here. Without TEMP and TMP,
        // PHP on Windows uses C:\Windows as its temporary directory, where Symfony Process cannot
        // write a command's output, so the App Store's refresh could not run git (docs/adr/0041).
        ServeCommand::$passthroughVariables = array_values(array_unique([...ServeCommand::$passthroughVariables, 'TEMP', 'TMP', 'TMPDIR']));

        // Two-factor codes are checked against the panel's corrected time (docs/adr/0077).
        $this->app->bind(Google2FA::class, ClockedGoogle2FA::class);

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
        Storage::extend('smb', function (Application $app, array $config): FilesystemAdapter {
            $adapter = new SmbAdapter($app->make(SmbShare::class, ['config' => $config['account']]));

            return new FilesystemAdapter(new Filesystem($adapter, ['throw' => true]), $adapter, $config);
        });
        Storage::extend('google-drive', function (Application $app, array $config): FilesystemAdapter {
            $adapter = new GoogleDriveAdapter(GoogleDrive::with($config['account']), $config['folder']);

            return new FilesystemAdapter(new Filesystem($adapter, ['throw' => true]), $adapter, $config);
        });
        // The mail server saved on Panel settings (docs/adr/0081): when a request first sends mail,
        // and before every job of a worker, which outlives a change.
        $this->app->resolving('mail.manager', static fn () => PanelMail::apply());
        Event::listen(JobProcessing::class, static fn () => PanelMail::apply());
        // The session lifetime saved there. Without a database or cache the one of .env applies.
        $this->app->resolving('session', static function (): void {
            try {
                config(['session.lifetime' => (int) PanelSettings::get('session_lifetime_minutes')]);
            } catch (Throwable) {
            }
        });
        Event::subscribe(ErrorSubscriber::class);
        // Once open, the next maintenance mode is not the failed upgrade's any more, whoever sets it.
        Event::listen(MaintenanceModeDisabled::class, static function (): void {
            @unlink(UpgradePanel::upgradeMarker(storage_path()));
        });

        Route::bind('server', static function (string $value, ?MatchedRoute $route = null): Server|string {
            // Broadcasting also calls explicit binders, with only the value. Keep its implicit binding.
            if ($route === null) {
                return $value;
            }

            $token = request()->attributes->get('api_token');

            if ($route->getPrefix() === 'api/v1' && $token instanceof ApiToken) {
                $server = Str::isUuid($value) ? Server::query()->where('uuid', $value)
                    ->where('billing_system_id', $token->billing_system_id)->first() : null;
            } else {
                $server = (new Server)->resolveRouteBinding($value, $route->bindingFieldFor('server'));
            }

            return $server instanceof Server ? $server : throw (new ModelNotFoundException)->setModel(Server::class, [$value]);
        });

        // Permission values are abilities too (docs/adr/0067): @can('servers.reinstall'), can:… middleware.
        Gate::before(static fn (User $user, string $ability): ?bool => Permission::tryFrom($ability) !== null
            ? $user->hasPermission($ability) : null);

        // Theme packages need the permission and the deployment's own list (docs/adr/0067 §4).
        Gate::define('manage-themes', static function (User $user): bool {
            $admins = config('proxmotion.theme_admins');

            return $user->hasPermission(Permission::ThemesManage)
                && ($admins === '*' || in_array($user->uuid, array_map('trim', explode(',', (string) $admins)), true));
        });

        // Before the channels are registered (bootstrap/app.php, after boot): an unconfigured Reverb must not stop the panel.
        ReverbFallback::apply(config());

        AboutCommand::add('Proxmotion', fn (): array => ['Version' => config('proxmotion.version')]);

        // Both header endpoints share one budget across theme versions (ADR 0063).
        RateLimiter::for('admin-search', fn (Request $request): Limit => Limit::perMinute(120)
            ->by('admin-search:'.$request->user()?->getAuthIdentifier()));

        // Errors browsers report (docs/adr/0073 §4): a page in a loop must not fill the error center.
        RateLimiter::for('browser-errors', fn (Request $request): array => [
            Limit::perMinute(10)->by('browser-errors:user:'.$request->user()?->getAuthIdentifier()),
            Limit::perMinute(100)->by('browser-errors:ip:'.$request->ip()),
        ]);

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

        // Tests set their own time.
        // Whether internet time is switched on is only asked where it is measured (clock:measure):
        // booting must need neither the database nor the cache.
        if (! app()->runningUnitTests()) {
            InternetClock::install();
        }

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
