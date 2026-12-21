<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\ThemePackages;
use App\Domain\Settings\Themes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ThemeRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

final class ThemeController extends Controller
{
    public function index(Request $request, Themes $themes): Response
    {
        return Inertia::render('admin/Themes', [
            'themes' => $themes->listing(), 'active' => $themes->active(), 'selected' => PanelSettings::theme(),
            'forced' => (bool) config('proxmotion.force_default'),
            'feed' => filled(config('proxmotion.theme_feed')),
            // A Vite development server (public/hot) serves the theme it was started with.
            'devServer' => Vite::isRunningHot(),
            'inspection' => $request->session()->get('themeInspection'),
            'updates' => $request->session()->get('themeUpdates'),
        ]);
    }

    public function store(ThemeRequest $request, #[CurrentUser] User $user, Themes $themes, ThemePackages $packages): RedirectResponse
    {
        $action = (string) $request->string('action');
        $key = (string) $request->string('key');
        $audit = ['key' => $key];
        try {
            if ($action === 'updates') {
                $request->session()->flash('themeUpdates', $packages->updates());
            } else {
                Cache::lock('manage-themes', 120)->block(5, function () use ($action, $key, $packages, $request, $themes, &$audit) {
                    $audit['previous'] = PanelSettings::theme();
                    if ($action === 'inspect' || $action === 'install') {
                        $file = $request->file('package');
                        if (! $file instanceof UploadedFile) {
                            abort(422);
                        }
                        $details = $packages->upload(
                            $file->getPathname(),
                            $action === 'install' ? (string) $request->string('digest') : null,
                            $request->filled('replaces') ? (string) $request->string('replaces') : null,
                        );
                        $audit['digest'] = $details['digest'];
                        $audit['replaces'] = $details['replaces'];
                        $audit['key'] = $details['key'];
                        $audit['publisher'] = $details['publisher'];
                        if ($action === 'inspect') {
                            $request->session()->flash('themeInspection', $details);
                        }
                    } else {
                        $audit['publisher'] = $packages->installed($key)['publisher'] ?? null;
                        $themes->change($key, $action === 'remove');
                    }
                });
            }
        } catch (Throwable $error) {
            AuditLog::record('theme.'.$action.'_failed', $user, null, $audit, $request->ip());
            if ($error instanceof LockTimeoutException) {
                throw ValidationException::withMessages(['theme' => __('Too many requests. Wait a moment and try again.')]);
            }
            if ($action === 'updates' && ($error instanceof ConnectionException || $error instanceof RuntimeException)) {
                throw ValidationException::withMessages(['theme' => __('Could not check for theme updates.')]);
            }
            throw $error;
        }
        AuditLog::record('theme.'.$action, $user, null, $audit, $request->ip());
        if (in_array($action, ['activate', 'install', 'remove'], true)) {
            $this->toast('success', 'Themes updated.');
        }

        return to_route('admin.themes.index');
    }
}
