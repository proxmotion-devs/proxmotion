<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $data = $request->validated();

        if (is_string($data['email'] ?? null)) {
            $data['email'] = Str::lower(trim($data['email']));
        }

        $oldEmail = Str::lower($user->email);
        $emailChanged = is_string($data['email'] ?? null) && $data['email'] !== $oldEmail;

        if ($emailChanged) {
            $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
            $timeout = (int) config('auth.password_timeout', 10800);

            if (now()->unix() - $confirmedAt > $timeout) {
                $request->session()->put('url.intended', route('profile.edit'));

                return to_route('password.confirm');
            }
        }

        $user->fill($data);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            AuditLog::record('user.email_changed', $user, $user, [
                'from' => $oldEmail,
                'to' => $user->email,
            ], $request->ip());

            Notification::route('mail', $oldEmail)->notify(
                (new AdminAlert(
                    event: null,
                    subject: 'Email address changed',
                    lines: [
                        ['The email address of your administrator account was changed from :from to :to.', ['from' => $oldEmail, 'to' => $user->email]],
                        ['If you did not make this change, contact another administrator immediately and rotate your credentials.'],
                    ],
                ))->locale($user->locale ?? app()->getLocale()),
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }
}
