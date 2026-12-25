<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\ThemePackages;
use App\Domain\Settings\Themes;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Light or dark mode, language, and the theme an administrator uses
 * themself (docs/adr/0067 §4). Guests and the sign-in pages keep the
 * panel-wide theme; a chosen theme that is removed later falls back to it.
 */
class AppearanceController extends Controller
{
    public function edit(Request $request, Themes $themes, ThemePackages $packages): Response
    {
        /** @var User $user */
        $user = $request->user();
        $choices = $themes->choices();
        $panel = PanelSettings::theme();

        return Inertia::render('settings/Appearance', [
            'themes' => $choices,
            'theme' => $user->theme !== null && in_array($user->theme, array_column($choices, 'key'), true) ? $user->theme : null,
            'panelTheme' => collect($choices)->firstWhere('key', $panel)['name'] ?? 'Default',
            'themeLocked' => (bool) config('proxmotion.force_default'),
            'manage' => Gate::forUser($user)->allows('manage-themes') && EnsureTwoFactorIsEnabled::satisfiedBy($user) ? $this->manage($request, $themes, $packages) : null,
        ]);
    }

    /**
     * The panel-wide theme and the installed packages, for those who manage them.
     * Like the admin pages, only with two-factor authentication.
     *
     * @return array<string, mixed>
     */
    private function manage(Request $request, Themes $themes, ThemePackages $packages): array
    {
        return [
            'themes' => $themes->listing(), 'active' => $themes->active(), 'selected' => PanelSettings::theme(),
            'forced' => (bool) config('proxmotion.force_default'),
            'feed' => filled(config('proxmotion.theme_feed')),
            // A Vite development server (public/hot) serves the theme it was started with.
            'devServer' => Vite::isRunningHot(),
            'inspection' => $request->session()->get('themeInspection'),
            'publishers' => $packages->publishers(),
            'updates' => $request->session()->get('themeUpdates'),
        ];
    }

    public function update(Request $request, Themes $themes): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'theme' => ['nullable', 'string', Rule::in(array_column($themes->choices(), 'key'))],
        ]);
        $theme = $validated['theme'] ?? null;

        if ($theme !== $user->theme) {
            $previous = $user->theme;
            $user->forceFill(['theme' => $theme])->save();
            AuditLog::record('user.theme_changed', $user, $user, ['previous' => $previous, 'theme' => $theme], $request->ip());
        }

        return back();
    }
}
