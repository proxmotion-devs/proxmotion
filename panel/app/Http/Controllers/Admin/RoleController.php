<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Access\AccessRefused;
use App\Domain\Access\RoleAdmin;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Roles of *Administrators → Roles* (docs/adr/0067 §1.2). The list itself is
 * part of the administrators page; these routes only change it.
 */
class RoleController extends Controller
{
    public function store(Request $request, #[CurrentUser] User $admin, RoleAdmin $roles): RedirectResponse
    {
        $validated = $this->validated($request);

        try {
            $role = $roles->create($admin, $validated['name'], $validated['description'] ?? null, Permission::fromValues($validated['permissions'] ?? []), $request->ip());
        } catch (AccessRefused $refused) {
            $this->toast('error', $refused->getMessage());

            return back();
        }

        $this->toast('success', 'Role :name created.', ['name' => $role->name]);

        return back();
    }

    public function update(Request $request, #[CurrentUser] User $admin, Role $role, RoleAdmin $roles): RedirectResponse
    {
        $validated = $this->validated($request, $role);

        try {
            $roles->update($admin, $role, $validated['name'], $validated['description'] ?? null, Permission::fromValues($validated['permissions'] ?? []), $request->ip());
        } catch (AccessRefused $refused) {
            $this->toast('error', $refused->getMessage());

            return back();
        }

        $this->toast('success', 'Role :name saved.', ['name' => $role->name]);

        return back();
    }

    public function destroy(Request $request, #[CurrentUser] User $admin, Role $role, RoleAdmin $roles): RedirectResponse
    {
        try {
            $roles->delete($admin, $role, $request->ip());
        } catch (AccessRefused $refused) {
            $this->toast('error', $refused->getMessage());

            return back();
        }

        $this->toast('success', 'Role :name deleted.', ['name' => $role->name]);

        return back();
    }

    /**
     * @return array{name: string, description?: string|null, permissions?: list<string>}
     */
    private function validated(Request $request, ?Role $role = null): array
    {
        $values = array_map(fn (Permission $p): string => $p->value, Permission::cases());

        /** @var array{name: string, description?: string|null, permissions?: list<string>} */
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($role?->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['array', 'max:'.count($values)],
            'permissions.*' => ['string', Rule::in($values)],
        ]);
    }
}
