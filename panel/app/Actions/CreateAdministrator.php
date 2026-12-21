<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Creates an administrator: Administrators → New and proxmotion:install
 * (docs/adr/0052 §3). The installer's administrator is an Owner; others start
 * without a role or scope until someone grants them access (docs/adr/0067 §1.9).
 */
class CreateAdministrator
{
    /**
     * @param  bool  $checkPassword  false for a password the panel generated:
     *                               random, so the strength rules (and their
     *                               breach lookup in production) are pointless
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $checkPassword = true): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', ...($checkPassword ? [Password::defaults()] : [])],
        ];
    }

    /**
     * @param  array{name: string, email: string, password: string}  $validated
     * @param  array<string, string>  $properties  added to the audit entry
     * @param  bool  $owner  true for the first administrator (proxmotion:install)
     */
    public function create(array $validated, ?User $by, ?string $ipAddress = null, array $properties = [], bool $owner = false): User
    {
        $user = new User;
        $user->forceFill([
            ...$validated,
            'email' => Str::lower(trim($validated['email'])),
            // Created by an administrator or the installer: the address
            // doesn't need to be confirmed again.
            'email_verified_at' => now(),
            'role_id' => $owner ? Role::owner()->id : null,
            'scope_all' => $owner,
            'created_by_id' => $by?->id,
        ])->save();

        AuditLog::record('user.created', $by, $user, ['email' => $user->email, ...$properties], $ipAddress);

        return $user;
    }
}
