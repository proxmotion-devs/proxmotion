<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Changes to administrators' access and accounts (docs/adr/0067 §1.7, §3).
 * Every change checks AccessGrants on the server, raises the user's
 * access_version and is audited.
 */
final class UserAccess
{
    public function __construct(private AccessGrants $grants) {}

    /**
     * @param  list<Permission>  $allow
     * @param  list<Permission>  $deny
     * @param  list<array{type: string, id: int, effect: string}>|null  $scope  the scope's rows when the scope is limited; null keeps them
     */
    public function update(User $actor, User $target, ?Role $role, array $allow, array $deny, bool $scopeAll, ?string $ipAddress = null, ?array $scope = null): void
    {
        $this->mustEdit($actor, $target);

        if ($role?->id !== $target->role_id && $role !== null && ! $this->grants->mayAssign($actor, $role)) {
            throw new AccessRefused('You can only give a role whose permissions you hold yourself.');
        }

        $added = array_values(array_filter($allow, fn (Permission $p): bool => ! in_array($p->value, $target->permissions_allow ?? [], true)));
        if (! $this->grants->mayAllow($actor, $added)) {
            throw new AccessRefused('You can only grant permissions you hold yourself.');
        }

        // Taking back a deny gives the permission when the role or an allow holds it.
        $granted = [...($role?->grants() ?? []), ...$allow];
        $lifted = array_values(array_filter(
            Permission::fromValues($target->permissions_deny ?? []),
            fn (Permission $p): bool => ! in_array($p, $deny, true) && in_array($p, $granted, true),
        ));
        if (! $this->grants->mayAllow($actor, $lifted)) {
            throw new AccessRefused('You can only grant permissions you hold yourself.');
        }

        if ($scopeAll && ! $target->scope_all && ! $actor->hasUnrestrictedScope()) {
            throw new AccessRefused('Only administrators who see the whole infrastructure can give that scope.');
        }

        $before = self::snapshot($target);

        // Only administrators who see everything hold users.manage (a global permission), so
        // a limited actor never reaches this; refused anyway (docs/adr/0067 §2.3).
        if ($scope !== null && self::scopeRows($target) !== self::normalise($scope) && ! $actor->hasUnrestrictedScope()) {
            throw new AccessRefused('Only administrators who see the whole infrastructure can give that scope.');
        }

        $this->grants->keepingAnOwner(function () use ($target, $role, $allow, $deny, $scopeAll, $scope): void {
            if ($scope !== null) {
                DB::table('user_scopes')->where('user_id', $target->id)->delete();
                DB::table('user_scopes')->insert(array_map(fn (array $row): array => [
                    'user_id' => $target->id,
                    'scope_type' => $row['type'],
                    'scope_id' => $row['id'],
                    'effect' => $row['effect'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ], self::unique($scope)));
            }

            $target->forceFill([
                'role_id' => $role?->id,
                'permissions_allow' => self::values($allow),
                'permissions_deny' => self::values($deny),
                'scope_all' => $scopeAll,
                'access_version' => $target->access_version + 1,
            ])->save();
        });

        $target->unsetRelation('role');
        $after = self::snapshot($target->load('role'));

        if ($before !== $after) {
            AuditLog::record('user.access_changed', $actor, $target, ['before' => $before, 'after' => $after], $ipAddress);
        }
    }

    public function disable(User $actor, User $target, ?string $ipAddress = null): void
    {
        $this->mustEdit($actor, $target);

        if ($target->isDisabled()) {
            return;
        }

        $this->grants->keepingAnOwner(fn () => $this->endSessionsOf($target, ['disabled_at' => now()]));

        AuditLog::record('user.disabled', $actor, $target, [], $ipAddress);
    }

    public function enable(User $actor, User $target, ?string $ipAddress = null): void
    {
        $this->mustEdit($actor, $target);

        if (! $target->isDisabled()) {
            return;
        }

        $target->forceFill(['disabled_at' => null, 'access_version' => $target->access_version + 1])->save();

        AuditLog::record('user.enabled', $actor, $target, [], $ipAddress);
    }

    /**
     * Two-factor authentication is set up again at the next sign-in; every session ends.
     */
    public function resetTwoFactor(User $actor, User $target, ?string $ipAddress = null): void
    {
        $this->mustEdit($actor, $target);

        $this->endSessionsOf($target, [
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);

        AuditLog::record('user.two_factor_reset', $actor, $target, [], $ipAddress);
    }

    public function endSessions(User $actor, User $target, ?string $ipAddress = null): void
    {
        $this->mustEdit($actor, $target);

        $this->endSessionsOf($target);

        AuditLog::record('user.sessions_ended', $actor, $target, [], $ipAddress);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function endSessionsOf(User $target, array $changes = []): void
    {
        $target->forceFill([
            ...$changes,
            'session_epoch' => $target->session_epoch + 1,
            'access_version' => $target->access_version + 1,
            // A remembered sign-in no longer matches, so it cannot open a new session either.
            'remember_token' => Str::random(60),
        ])->save();
    }

    private function mustEdit(User $actor, User $target): void
    {
        if (! $this->grants->mayEdit($actor, $target)) {
            throw new AccessRefused($actor->is($target)
                ? 'You cannot change your own access.'
                : 'Only an Owner can change an Owner.');
        }
    }

    /**
     * @return array{role: string|null, allow: list<string>, deny: list<string>, scope_all: bool, scope: list<string>}
     */
    private static function snapshot(User $user): array
    {
        $allow = $user->permissions_allow ?? [];
        $deny = $user->permissions_deny ?? [];
        sort($allow);
        sort($deny);

        return ['role' => $user->role?->name, 'allow' => $allow, 'deny' => $deny, 'scope_all' => $user->scope_all, 'scope' => self::scopeRows($user)];
    }

    /**
     * The user's scope rows as `type:id:effect`, sorted.
     *
     * @return list<string>
     */
    public static function scopeRows(User $user): array
    {
        $rows = DB::table('user_scopes')->where('user_id', $user->id)->get(['scope_type', 'scope_id', 'effect'])
            ->map(fn (object $row): string => $row->scope_type.':'.$row->scope_id.':'.$row->effect)
            ->all();
        sort($rows);

        return $rows;
    }

    /**
     * @param  list<array{type: string, id: int, effect: string}>  $scope
     * @return list<string>
     */
    private static function normalise(array $scope): array
    {
        $rows = array_map(fn (array $row): string => $row['type'].':'.$row['id'].':'.$row['effect'], self::unique($scope));
        sort($rows);

        return $rows;
    }

    /**
     * One row per resource; an exclusion wins over an inclusion of the same resource.
     *
     * @param  list<array{type: string, id: int, effect: string}>  $scope
     * @return list<array{type: string, id: int, effect: string}>
     */
    private static function unique(array $scope): array
    {
        $rows = [];

        foreach ($scope as $row) {
            $key = $row['type'].':'.$row['id'];

            if (! isset($rows[$key]) || $row['effect'] === AccessScope::EXCLUDE) {
                $rows[$key] = $row;
            }
        }

        return array_values($rows);
    }

    /**
     * @param  list<Permission>  $permissions
     * @return list<string>|null
     */
    private static function values(array $permissions): ?array
    {
        $values = array_values(array_unique(array_map(fn (Permission $p): string => $p->value, $permissions)));

        return $values === [] ? null : $values;
    }
}
