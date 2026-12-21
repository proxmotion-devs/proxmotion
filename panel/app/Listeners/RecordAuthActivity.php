<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Sign-ins, sign-outs, failed sign-ins and changes to two-factor
 * authentication and passkeys in the audit log (docs/adr/0067 §5.3).
 * Never the password, the code, a recovery code or the passkey itself.
 */
final class RecordAuthActivity
{
    public function __construct(private Request $request) {}

    public function handleLogin(Login $event): void
    {
        $this->record('auth.signed_in', $event->user);
    }

    public function handleLogout(Logout $event): void
    {
        $this->record('auth.signed_out', $event->user);
    }

    /**
     * The typed email is kept only when it names an account: anything else
     * could be a password typed into the wrong field.
     */
    public function handleFailed(Failed $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;
        $email = $event->credentials[Fortify::username()] ?? null;

        // Fortify's authenticateUsing() reports failures without the user.
        if ($user === null && is_string($email) && $email !== '') {
            $user = User::query()->where(Fortify::username(), $email)->first();
        }

        AuditLog::record('auth.failed', $user, $user, [], $this->request->ip(), 'failed', 'These credentials do not match our records.');
    }

    public function handleTwoFactorEnabled(TwoFactorAuthenticationEnabled $event): void
    {
        $this->record('user.two_factor_enabled', $event->user);
    }

    public function handleTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->record('user.two_factor_confirmed', $event->user);
    }

    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->record('user.two_factor_disabled', $event->user);
    }

    public function handleRecoveryCodes(RecoveryCodesGenerated $event): void
    {
        $this->record('user.recovery_codes_generated', $event->user);
    }

    public function handlePasskeyRegistered(PasskeyRegistered $event): void
    {
        $this->record('user.passkey_added', $event->user, ['passkey' => $this->passkeyName($event->passkey->getAttribute('name'))]);
    }

    public function handlePasskeyDeleted(PasskeyDeleted $event): void
    {
        $this->record('user.passkey_removed', $event->user, ['passkey' => $this->passkeyName($event->passkey->getAttribute('name'))]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(string $action, mixed $user, array $properties = []): void
    {
        if (! $user instanceof User) {
            return;
        }

        AuditLog::record($action, $user, $user, $properties, $this->request->ip());
    }

    private function passkeyName(mixed $name): ?string
    {
        return is_string($name) ? mb_substr($name, 0, 100) : null;
    }
}
