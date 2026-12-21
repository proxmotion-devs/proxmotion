<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\ClearsHistoryOnLogout;
use App\Http\Responses\ConfirmsPasswordOnLogin;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend(LoginResponse::class, fn (LoginResponse $response) => new ConfirmsPasswordOnLogin($response));
        $this->app->extend(TwoFactorLoginResponse::class, fn (TwoFactorLoginResponse $response) => new ConfirmsPasswordOnLogin($response));
        $this->app->extend(LogoutResponse::class, fn (LogoutResponse $response) => new ClearsHistoryOnLogout($response));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Fortify's own check, refusing disabled accounts with the same answer as a wrong
        // password, so a disabled account cannot be told apart (docs/adr/0067 §3).
        Fortify::authenticateUsing(static function (Request $request): ?User {
            $user = User::query()->where(Fortify::username(), $request->input(Fortify::username()))->first();

            return $user instanceof User && ! $user->isDisabled()
                && Hash::check((string) $request->input('password'), $user->password) ? $user : null;
        });

        // Return the same response for unknown emails as for sent links so unauthenticated
        // callers cannot enumerate administrator email addresses.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn ($app, array $params) => new class((string) ($params['status'] ?? '')) implements FailedPasswordResetLinkRequestResponse
        {
            public function __construct(private readonly string $status) {}

            public function toResponse($request)
            {
                if ($this->status === PasswordBroker::INVALID_USER) {
                    $message = trans(PasswordBroker::RESET_LINK_SENT);

                    return $request->wantsJson()
                        ? new JsonResponse(['message' => $message], 200)
                        : back()->with('status', $message);
                }

                if ($request->wantsJson()) {
                    throw ValidationException::withMessages([
                        Fortify::email() => [trans($this->status)],
                    ]);
                }

                return back()
                    ->withInput($request->only(Fortify::email()))
                    ->withErrors([Fortify::email() => trans($this->status)]);
            }
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        // Offer a passkey only to someone who has one: the button cannot work without.
        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/ConfirmPassword', [
            'hasPasskeys' => Features::canManagePasskeys() && (bool) $request->user()?->passkeys()->exists(),
        ]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $username = $request->input(Fortify::username());
            $throttleKey = Str::transliterate(Str::lower(is_string($username) ? $username : '').'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->ip());
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credential = $request->input('credential.id');
            $subject = is_string($credential) && $credential !== '' ? $credential : $request->session()->getId();

            // The credential id is chosen by the client, so a limit on it alone is no limit:
            // the address is limited too, however many credential ids it tries.
            return [
                Limit::perMinute(10)->by('passkeys:'.$subject.'|'.$request->ip()),
                Limit::perMinute(30)->by('passkeys-ip:'.$request->ip()),
            ];
        });
    }
}
