<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\Permission;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

final class ModuleFiles
{
    public static function token(Extension $extension, User $user): string
    {
        $encrypted = Crypt::encryptString(json_encode([
            'module' => $extension->key, 'version' => $extension->current_version_id, 'user' => $user->uuid,
            'epoch' => (int) $user->session_epoch, 'expires' => now()->addHours(8)->unix(),
        ], JSON_THROW_ON_ERROR));

        return rtrim(strtr($encrypted, '+/', '-_'), '=');
    }

    public static function extension(string $token, ?User $visitor): Extension
    {
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{1,2048}\z/', $token) === 1, 404);
        try {
            $data = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true, 4);
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(is_array($data) && is_string($data['module'] ?? null) && is_int($data['version'] ?? null)
            && is_string($data['user'] ?? null) && is_int($data['expires'] ?? null) && $data['expires'] > now()->unix()
            && ($visitor === null || $visitor->uuid === $data['user']), 404);
        $user = User::query()->where('uuid', $data['user'])->firstOrFail();
        abort_unless(! $user->isDisabled() && (int) $user->session_epoch === ($data['epoch'] ?? null) && $user->hasVerifiedEmail()
            && EnsureTwoFactorIsEnabled::satisfiedBy($user) && $user->hasPermission(Permission::ModulesUse), 404);

        $extension = Extension::query()->where('key', $data['module'])->where('current_version_id', $data['version'])->firstOrFail();
        abort_unless($extension->admits($user), 404);

        return $extension;
    }
}
