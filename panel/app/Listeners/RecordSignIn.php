<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;

/**
 * A new session starts at the account's current epoch, and the sign-in's
 * time and address are kept for *Administrators* (docs/adr/0067 §3).
 */
final class RecordSignIn
{
    public function __construct(private Request $request) {}

    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        if ($this->request->hasSession()) {
            $this->request->session()->put(EnsureAccountIsActive::SESSION_KEY, (int) $user->session_epoch);
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $this->request->ip()])->saveQuietly();
    }
}
