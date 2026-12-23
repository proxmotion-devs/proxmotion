<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Google\DriveFailed;
use App\Domain\Google\GoogleApi;
use App\Domain\Google\GoogleDrive;
use App\Domain\Settings\Connections;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Signing in to a Google account with a code (docs/adr/0083): Owners only,
 * after confirming their password. The device code stays on the server.
 */
final class GoogleSignInController extends Controller
{
    private const string KEY = 'google-sign-in';

    public function start(#[CurrentUser] User $user, GoogleApi $google): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);
        $client = Connections::saved('google')['client_id'] ?? null;

        if (! is_string($client)) {
            $this->toast('error', 'Save the client ID and secret first.');

            return back();
        }

        try {
            $code = $google->code($client);
            Cache::put(self::KEY, Crypt::encryptString(json_encode([...$code, 'client' => $client, 'until' => now()->addSeconds($code['seconds'])->toIso8601String()], JSON_THROW_ON_ERROR)), $code['seconds']);
        } catch (DriveFailed $e) {
            $this->toast('error', $e->getMessage());
        }

        return back();
    }

    /** Asked by the page every few seconds until somebody entered the code. */
    public function check(Request $request, #[CurrentUser] User $user, GoogleApi $google): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);
        $pending = self::state();
        $saved = Connections::saved('google') ?? [];

        // Expired, or the client was changed meanwhile.
        if ($pending === null || ($saved['client_id'] ?? null) !== $pending['client']) {
            Cache::forget(self::KEY);

            return back();
        }

        // Google refuses to be asked more often, whoever asks.
        if (! Cache::add(self::KEY.':asked', true, (int) $pending['interval'])) {
            return back();
        }

        try {
            $token = $google->granted((string) $pending['client'], (string) $saved['client_secret'], (string) $pending['device_code']);

            if ($token === null) {
                return back();
            }
        } catch (DriveFailed $e) {
            // No answer, or Google has trouble: the code is still good.
            if ($e->status >= 400 && $e->status < 500) {
                Cache::forget(self::KEY);
                $this->toast('error', $e->getMessage());
            }

            return back();
        }

        try {
            Cache::forget(self::KEY);
            $values = ['client_id' => $saved['client_id'], 'client_secret' => $saved['client_secret'], 'refresh_token' => $token];
            $owner = (new GoogleDrive($google, $values))->owner();
            Connections::save('google', $values + ['account_id' => $owner['id'], 'account_email' => $owner['email']]);
            AuditLog::record('settings.google_connected', $user, null, ['account' => $owner['email']], $request->ip());
            $this->toast('success', 'Signed in to Google.');
        } catch (DriveFailed $e) {
            $this->toast('error', $e->getMessage());
        }

        return back();
    }

    /**
     * What the page shows of a sign-in under way.
     *
     * @return array{code: string, url: string, interval: int, until: string}|null
     */
    public static function pending(): ?array
    {
        $state = self::state();

        return $state === null ? null : ['code' => (string) $state['user_code'], 'url' => (string) $state['url'], 'interval' => (int) $state['interval'], 'until' => (string) $state['until']];
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /** @return array<string, mixed>|null */
    private static function state(): ?array
    {
        $kept = Cache::get(self::KEY);

        try {
            $state = is_string($kept) ? json_decode(Crypt::decryptString($kept), true) : null;
        } catch (DecryptException) {
            return null;
        }

        return is_array($state) ? $state : null;
    }
}
