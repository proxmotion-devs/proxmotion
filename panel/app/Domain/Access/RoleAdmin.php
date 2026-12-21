<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;

/**
 * Creating, changing, copying and deleting roles (docs/adr/0067 §1.2,
 * §1.7). The Owner role is never changed or deleted.
 */
final class RoleAdmin
{
    public function __construct(private AccessGrants $grants) {}

    /**
     * @param  list<Permission>  $permissions
     */
    public function create(User $actor, string $name, ?string $description, array $permissions, ?string $ipAddress = null): Role
    {
        if (! $actor->hasPermission(Permission::RolesManage) || ! $this->grants->mayAllow($actor, $permissions)) {
            throw new AccessRefused('You can only give a role permissions you hold yourself.');
        }

        $role = new Role(['name' => $name, 'description' => $description]);
        $role->forceFill(['permissions' => self::values($permissions), 'is_system' => false, 'is_owner' => false])->save();

        AuditLog::record('role.created', $actor, $role, ['name' => $name, 'permissions' => self::values($permissions)], $ipAddress);

        return $role;
    }

    /**
     * @param  list<Permission>  $permissions
     */
    public function update(User $actor, Role $role, string $name, ?string $description, array $permissions, ?string $ipAddress = null): void
    {
        if (! $this->grants->mayEditRole($actor, $role, $permissions)) {
            throw new AccessRefused($role->is_owner
                ? 'The Owner role cannot be changed.'
                : 'You can only change a role within your own permissions, and not one you or an Owner holds.');
        }

        $before = ['name' => $role->name, 'permissions' => self::values($role->grants())];
        $role->fill(['name' => $name, 'description' => $description]);
        $role->forceFill(['permissions' => self::values($permissions)])->save();
        $after = ['name' => $role->name, 'permissions' => self::values($permissions)];

        // Its administrators' next request sees the new permissions.
        $role->users()->increment('access_version');

        if ($before !== $after) {
            AuditLog::record('role.updated', $actor, $role, ['before' => $before, 'after' => $after], $ipAddress);
        }
    }

    public function delete(User $actor, Role $role, ?string $ipAddress = null): void
    {
        if ($role->is_owner || ! $actor->hasPermission(Permission::RolesManage)) {
            throw new AccessRefused('The Owner role cannot be deleted.');
        }

        if ($role->users()->exists()) {
            throw new AccessRefused('Give its administrators another role before deleting it.');
        }

        AuditLog::record('role.deleted', $actor, $role, ['name' => $role->name, 'permissions' => self::values($role->grants())], $ipAddress);
        $role->delete();
    }

    /**
     * @param  list<Permission>  $permissions
     * @return list<string>
     */
    private static function values(array $permissions): array
    {
        $values = array_values(array_unique(array_map(fn (Permission $p): string => $p->value, $permissions)));
        sort($values);

        return $values;
    }
}
