<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\Themes;
use App\Domain\Settings\ThemeSettings;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Light or dark mode, language, and the theme an administrator uses
 * themself (docs/adr/0067 §4). Guests and the sign-in pages keep the
 * panel-wide theme; a chosen theme that is removed later falls back to it.
 */
class AppearanceController extends Controller
{
    public function edit(Request $request, Themes $themes): Response
    {
        /** @var User $user */
        $user = $request->user();
        $choices = $themes->choices();
        $panel = PanelSettings::theme();
        ['key' => $active, 'package' => $package] = $themes->activeSelection($user);

        return Inertia::render('settings/Appearance', [
            'themes' => $choices,
            'theme' => $user->theme !== null && in_array($user->theme, array_column($choices, 'key'), true) ? $user->theme : null,
            'panelTheme' => collect($choices)->firstWhere('key', $panel)['name'] ?? 'Default',
            'themeSettingsForm' => [
                'theme' => ThemeSettings::owner($active),
                'name' => collect($choices)->firstWhere('key', $active)['name'] ?? 'Default',
                'fields' => ThemeSettings::form($themes->settings($active, $package)),
            ],
            'themeLocked' => (bool) config('proxmotion.force_default'),
            'manageThemes' => Gate::forUser($user)->allows('manage-themes') && EnsureTwoFactorIsEnabled::satisfiedBy($user),
        ]);
    }

    public function update(Request $request, Themes $themes): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['theme' => ['nullable', 'string']]);
        $theme = $validated['theme'] ?? null;

        try {
            Cache::lock('manage-themes', 120)->block(5, function () use ($request, $themes, $user, $theme): void {
                $user->refresh();
                if ($theme !== null && (($theme !== 'default' && config('proxmotion.force_default')) || ! $themes->verifySelection($theme))) {
                    throw ValidationException::withMessages(['theme' => __('This theme is unavailable or protected.')]);
                }
                if ($theme !== $user->theme) {
                    $previous = $user->theme;
                    $user->forceFill(['theme' => $theme])->save();
                    AuditLog::record('user.theme_changed', $user, $user, ['previous' => $previous, 'theme' => $theme], $request->ip());
                }
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['theme' => __('Too many requests. Wait a moment and try again.')]);
        }

        return back();
    }

    /** What the active theme lets its user adjust (docs/adr/0113); `values` null goes back to its defaults. */
    public function settings(Request $request, Themes $themes): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['theme' => ['required', 'string'], 'values' => ['present', 'nullable', 'array']]);
        ['key' => $key, 'package' => $package] = $themes->activeSelection($user);
        $theme = ThemeSettings::owner($key);
        if ($validated['theme'] !== $theme) {
            throw ValidationException::withMessages(['values' => __('The theme changed meanwhile. Reload the page.')]);
        }
        $values = ThemeSettings::validate($themes->settings($key, $package), $request->array('values'));

        DB::transaction(function () use ($request, $user, $theme, $values): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $all = $locked->theme_settings ?? [];
            $previous = $all[$theme] ?? [];
            $changed = array_values(array_filter(
                array_keys([...$previous, ...$values]),
                fn (string $key): bool => ! ThemeSettings::same($previous[$key] ?? null, $values[$key] ?? null),
            ));
            if ($changed === []) {
                return;
            }
            unset($all[$theme]);
            $locked->forceFill(['theme_settings' => ($values === [] ? $all : [...$all, $theme => $values]) ?: null])->save();
            AuditLog::record('user.theme_settings_changed', $user, $user, ['theme' => $theme, 'settings' => $changed], $request->ip());
        });
        $this->toast('success', 'Theme settings saved.');

        return back();
    }
}
