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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class ThemeController extends Controller
{
    /** Themes are managed where each administrator chooses theirs. */
    public function index(): RedirectResponse
    {
        return to_route('appearance.edit');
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
                    if (in_array($action, ['revoke-publisher', 'restore-publisher'], true)) {
                        $audit['publisher'] = (string) $request->string('publisher');
                        $audit['fingerprint'] = (string) $request->string('publisher_fingerprint');
                        $selected = $packages->installed($audit['previous']);
                        $packages->setPublisherTrust($audit['publisher'], $audit['fingerprint'], $action === 'restore-publisher');
                        if ($action === 'revoke-publisher' && ($selected['publisher'] ?? null) === $audit['publisher']) {
                            PanelSettings::selectTheme('default');
                        }
                    } elseif ($action === 'inspect' || $action === 'install') {
                        $file = $request->file('package');
                        if (! $file instanceof UploadedFile) {
                            abort(422);
                        }
                        $fingerprint = $request->filled('publisher_fingerprint') ? (string) $request->string('publisher_fingerprint') : null;
                        if ($action === 'install' && $fingerprint !== null) {
                            $audit['approvedFingerprint'] = $fingerprint;
                        }
                        $details = $packages->upload(
                            $file->getPathname(),
                            $action === 'install' ? (string) $request->string('digest') : null,
                            $request->filled('replaces') ? (string) $request->string('replaces') : null,
                            $request->filled('publisher_key') ? (string) $request->string('publisher_key') : null,
                            $fingerprint,
                            allowNew: true,
                        );
                        $audit['digest'] = $details['digest'];
                        $audit['replaces'] = $details['replaces'];
                        $audit['key'] = $details['key'];
                        $audit['publisher'] = $details['publisher'];
                        $audit['newPublisherFingerprint'] = $details['newPublisherFingerprint'];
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
        if (in_array($action, ['activate', 'install', 'remove', 'revoke-publisher', 'restore-publisher'], true)) {
            $this->toast('success', 'Themes updated.');
        }

        return to_route('appearance.edit');
    }
}
