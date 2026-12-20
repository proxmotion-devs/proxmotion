<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\Permission;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The escalation rules of docs/adr/0067 §1.7 and the protection of the last
 * Owner (§1.8). Every change to someone's access goes through these checks
 * on the server, whatever the page offered.
 */
final class AccessGrants
{
    /**
     * Whether $actor may change $target's role, overrides, scope or state.
     */
    public function mayEdit(User $actor, User $target): bool
    {
        return $actor->isNot($target)
            && $actor->hasPermission(Permission::UsersManage)
            && (! $target->isOwner() || $actor->isOwner());
    }

    /**
     * Whether $actor may give $role to someone: only what they hold themselves.
     */
    public function mayAssign(User $actor, Role $role): bool
    {
        if ($role->is_owner) {
            return $actor->isOwner();
        }

        return $this->holdsAll($actor, $role->grants());
    }

    /**
     * Whether $actor may grant these permissions as overrides. Denies only take away.
     *
     * @param  list<Permission>  $allow
     */
    public function mayAllow(User $actor, array $allow): bool
    {
        return $this->holdsAll($actor, $allow);
    }

    /**
     * Whether $actor may change $role to hold $permissions.
     *
     * @param  list<Permission>  $permissions
     */
    public function mayEditRole(User $actor, Role $role, array $permissions): bool
    {
        if ($role->is_owner || ! $actor->hasPermission(Permission::RolesManage)) {
            return false;
        }

        // A role given to someone the actor could not edit (an Owner, or the actor) stays theirs to change.
        $holders = $role->users()->get();
        foreach ($holders as $holder) {
            if ($holder->is($actor) || ! $this->mayEdit($actor, $holder)) {
                return $actor->isOwner();
            }
        }

        return $this->holdsAll($actor, [...$role->grants(), ...$permissions]);
    }

    /**
     * Runs $change, which may take the Owner role from $target, and refuses
     * it when no other Owner would be left. The Owners are locked while it
     * runs, so two concurrent changes cannot both remove one.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function keepingAnOwner(User $target, Closure $change): mixed
    {
        return DB::transaction(function () use ($target, $change) {
            $owners = User::query()
                ->whereHas('role', fn ($query) => $query->where('is_owner', true))
                ->lockForUpdate()
                ->pluck('id');

            $result = $change();

            $still = $target->fresh('role');
            if ($owners->contains($target->id) && $still?->isOwner() !== true && $owners->count() <= 1) {
                throw new AccessRefused('The last Owner cannot lose the Owner role.');
            }

            return $result;
        });
    }

    /**
     * @param  list<Permission>  $permissions
     */
    private function holdsAll(User $actor, array $permissions): bool
    {
        $held = $actor->permissions();

        foreach ($permissions as $permission) {
            if (! in_array($permission, $held, true)) {
                return false;
            }
        }

        return true;
    }
}
