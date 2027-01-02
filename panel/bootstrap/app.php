<?php

use App\Domain\Errors\ErrorContext;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Infrastructure\OsIcons;
use App\Domain\Settings\Branding;
use App\Http\Controllers\Admin\ThemeAssetController;
use App\Http\Controllers\BrandingFileController;
use App\Http\Controllers\DownloadBackupController;
use App\Http\Controllers\ModuleFileController;
use App\Http\Controllers\OsIconController;
use App\Http\ErrorPages;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\AuthenticateConsoleProxy;
use App\Http\Middleware\CheckCustomerMaintenance;
use App\Http\Middleware\DownloadAddress;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureResourceScope;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Http\Middleware\ForceAppUrl;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleFrameworkMaintenance;
use App\Http\Middleware\HandleIdempotency;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HostTimeCookies;
use App\Http\Middleware\RefuseMalformedText;
use App\Http\Middleware\RequireApiScope;
use App\Http\Middleware\RestrictPanelNetworks;
use App\Http\Middleware\ScopeToBillingSystem;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ThrottlePasswordReset;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Http\Middleware\TrustProxies;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([AuthenticateApiToken::class, 'throttle:api', SubstituteBindings::class, ScopeToBillingSystem::class])
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api.php'));

            // No session history or Inertia props may retain the grant.
            Route::get('{server}/{backup}', DownloadBackupController::class)->whereUuid(['server', 'backup'])->name('backup.download');

            // Personal assets use the administrator's session and cannot be cached publicly.
            Route::get('theme-assets/personal/{theme}/{version}/{digest}/{file}', ThemeAssetController::class)
                ->where(['digest' => '[a-f0-9]{64}', 'file' => '.*'])
                ->middleware([RestrictPanelNetworks::class, EncryptCookies::class, StartSession::class, EnsureAccountIsActive::class, 'throttle:240,1,theme-assets'])
                ->name('theme.personal-asset');

            // Opaque frames send no session. A token grants only the static files of one version.
            Route::get('module-files/{token}/{file}', ModuleFileController::class)->where('file', '.*')
                ->middleware(RestrictPanelNetworks::class)->name('module-files');

            // The panel-wide theme is also used by guests and needs no session.
            Route::get('theme-assets/{theme}/{version}/{digest}/{file}', ThemeAssetController::class)->where(['digest' => '[a-f0-9]{64}', 'file' => '.*'])->middleware('throttle:240,1,theme-assets')->name('theme.asset');

            // Uploaded logos and favicon (docs/adr/0053), also on the sign-in pages and the customer
            // console. Without the web group: a publicly cached image must never carry a session or
            // XSRF cookie, and needs none of the page middleware.
            Route::get('branding/{file}', BrandingFileController::class)
                ->where('file', Branding::FILE_PATTERN)
                ->name('branding.image');

            // Uploaded icons of operating systems (docs/adr/0114), also shown by billing systems.
            Route::get('os-icons/{file}', OsIconController::class)
                ->where('file', OsIcons::FILE_PATTERN)
                ->name('os-icon');

            // The proxy first, then its own limiter: every console's heartbeat comes from the
            // proxy's one address, so a shared per-address limit capped the sessions.
            Route::middleware([AuthenticateConsoleProxy::class, 'throttle:console-proxy'])
                ->prefix('internal')
                ->name('internal.')
                ->group(base_path('routes/internal.php'));
        },
    )
    // Private channels are for administrators only, behind the same checks as admin pages (docs/adr/0036).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth', 'verified', '2fa']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(PreventRequestsDuringMaintenance::class, HandleFrameworkMaintenance::class);
        // Forwarded headers only from TRUSTED_PROXIES (docs/adr/0054).
        $middleware->replace(BaseTrustProxies::class, TrustProxies::class);
        // After TrustProxies, so forwarded scheme, host and port count only from trusted proxies.
        $middleware->append(ForceAppUrl::class);
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        // Guest scripts (admin OS template page) are stored exactly as typed.
        $middleware->trimStrings(except: ['script']);

        // Every response, error pages and the API included (no route, no web group).
        $middleware->append(SecurityHeaders::class);
        $middleware->append(DownloadAddress::class);
        // 400 instead of a server error once such bytes reach JSON or the database.
        $middleware->append(RefuseMalformedText::class);
        // Outermost: it sees the cookies of every other middleware (docs/adr/0077).
        $middleware->prepend(HostTimeCookies::class);

        $middleware->authenticateSessions();

        // Before the session is read: the staff panel only from the allowed networks (docs/adr/0080).
        $middleware->web(prepend: [RestrictPanelNetworks::class], append: [
            // Disabled accounts and ended sessions sign out before anything else runs (docs/adr/0067 §3).
            EnsureAccountIsActive::class,
            ThrottlePasswordReset::class,
            SetLocale::class,
            HandleAppearance::class,
            // No Link header for preloaded assets: @vite writes the same tags into the page, and with it
            // the headers outgrow the 4 KiB an nginx in front of the panel reads by default (502).
            HandleInertiaRequests::class,
        ]);

        // Billing API: token, then its rate limit, then its scope — all before route
        // model binding, so a bad token or scope never learns whether a server exists.
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateApiToken::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireApiScope::class);
        // Admin pages: e-mail verification and two-factor authentication before route model
        // binding, so a user who has not passed them never learns whether a record exists.
        // A disabled account or an ended session signs out before any other check (docs/adr/0067 §3).
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureAccountIsActive::class);
        // The language of whoever is signed in, for the error pages of all that follows.
        $middleware->prependToPriorityList(SubstituteBindings::class, SetLocale::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureEmailIsVerified::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTwoFactorIsEnabled::class);
        // Then the route's permissions (docs/adr/0067 §1.5): 403 before any record is looked up.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePermission::class);
        // After route model binding: bound records outside the scope answer 404 (docs/adr/0067 §2.5).
        $middleware->appendToPriorityList(SubstituteBindings::class, EnsureResourceScope::class);

        $middleware->alias([
            '2fa' => EnsureTwoFactorIsEnabled::class,
            'admin.permission' => EnsurePermission::class,
            'admin.scope' => EnsureResourceScope::class,
            'api.scope' => RequireApiScope::class,
            'api.customer' => CheckCustomerMaintenance::class,
            'api.idempotent' => HandleIdempotency::class,
            // One counter per route for `throttle:N,M`, not one per user for all of them.
            'throttle' => ThrottleRequestsPerRoute::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_key', 'api_token', 'api_url', 'private_key', 'secret', 'key', 'password', 'root_password']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Every reported exception goes to the error center too (docs/adr/0073), and the
        // application log names it with the reference number shown there.
        $exceptions->context(fn (): array => ['error_reference' => ErrorContext::correlation()]);
        $exceptions->report(function (Throwable $e): void {
            app(ErrorRecorder::class)->report($e);
        });
        // The panel's own error page for browser requests (403, 404, 500, 503).
        $exceptions->respond(ErrorPages::respond(...));
    })->create();
