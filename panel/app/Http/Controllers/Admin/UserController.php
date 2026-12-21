<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateAdministrator;
use App\Domain\Access\AccessGrants;
use App\Domain\Access\AccessRefused;
use App\Domain\Access\UserAccess;
use App\Domain\Notifications\AdminNotifier;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff accounts and their access (docs/adr/0067 §3). There are no customer
 * accounts: customers live in the billing system (docs/adr/0007).
 */
class UserController extends Controller
{
    public function index(#[CurrentUser] User $admin, AccessGrants $grants): Response
    {
        $roles = Role::query()->withCount('users')->orderByDesc('is_owner')->orderByDesc('is_system')->orderBy('name')->get();

        return Inertia::render('admin/users/Index', [
            'users' => User::query()
                ->with(['role', 'createdBy:id,name'])
                ->orderBy('name')
                ->get()
                ->map(fn (User $user) => [
                    'uuid' => $user->uuid,
                    'name' => $user->name,
                    'email' => $user->email,
                    'two_factor' => $user->hasEnabledTwoFactorAuthentication(),
                    'created_at' => $user->created_at?->toIso8601String(),
                    'created_by' => $user->createdBy?->name,
                    'last_login_at' => $user->last_login_at?->toIso8601String(),
                    'last_login_ip' => $user->last_login_ip,
                    'disabled' => $user->isDisabled(),
                    'role' => $user->role?->uuid,
                    'role_name' => $user->role?->name,
                    'is_owner' => $user->isOwner(),
                    'scope_all' => $user->scope_all,
                    'allow' => $user->permissions_allow ?? [],
                    'deny' => $user->permissions_deny ?? [],
                    'is_self' => $user->is($admin),
                    'editable' => $grants->mayEdit($admin, $user),
                ]),
            'roles' => $roles->map(fn (Role $role) => [
                'uuid' => $role->uuid,
                'name' => $role->name,
                'description' => $role->description,
                'is_owner' => $role->is_owner,
                'is_system' => $role->is_system,
                'permissions' => array_map(fn (Permission $p): string => $p->value, $role->grants()),
                'users_count' => $role->users_count,
                'assignable' => $grants->mayAssign($admin, $role),
            ]),
            'permissions' => self::catalogue(),
            'canManage' => $admin->hasPermission(Permission::UsersManage),
            'canManageRoles' => $admin->hasPermission(Permission::RolesManage),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $admin, CreateAdministrator $creator, AdminNotifier $notifier): RedirectResponse
    {
        /** @var array{name: string, email: string, password: string} $validated */
        $validated = $request->validate(CreateAdministrator::rules());

        $user = $creator->create($validated, $admin, $request->ip());
        $notifier->adminCreated($user, $admin);

        $this->toast('success', 'Administrator :name created.', ['name' => $user->name]);

        return to_route('admin.users.index');
    }

    public function update(Request $request, #[CurrentUser] User $admin, User $user, UserAccess $access): RedirectResponse
    {
        $values = array_map(fn (Permission $p): string => $p->value, Permission::cases());
        $validated = $request->validate([
            'role' => ['nullable', 'string', Rule::exists('roles', 'uuid')],
            'allow' => ['array', 'max:'.count($values)],
            'allow.*' => ['string', Rule::in($values)],
            'deny' => ['array', 'max:'.count($values)],
            'deny.*' => ['string', Rule::in($values)],
            'scope_all' => ['required', 'boolean'],
        ]);

        $role = isset($validated['role']) ? Role::query()->where('uuid', $validated['role'])->firstOrFail() : null;

        return $this->guarded(fn () => $access->update(
            $admin,
            $user,
            $role,
            Permission::fromValues($validated['allow'] ?? []),
            Permission::fromValues($validated['deny'] ?? []),
            (bool) $validated['scope_all'],
            $request->ip(),
        ), 'Access of :name saved.', $user);
    }

    public function disable(Request $request, #[CurrentUser] User $admin, User $user, UserAccess $access): RedirectResponse
    {
        return $this->guarded(fn () => $access->disable($admin, $user, $request->ip()), ':name was disabled and signed out.', $user);
    }

    public function enable(Request $request, #[CurrentUser] User $admin, User $user, UserAccess $access): RedirectResponse
    {
        return $this->guarded(fn () => $access->enable($admin, $user, $request->ip()), ':name can sign in again.', $user);
    }

    public function resetTwoFactor(Request $request, #[CurrentUser] User $admin, User $user, UserAccess $access): RedirectResponse
    {
        return $this->guarded(fn () => $access->resetTwoFactor($admin, $user, $request->ip()), ':name sets up two-factor authentication again at the next sign-in.', $user);
    }

    public function endSessions(Request $request, #[CurrentUser] User $admin, User $user, UserAccess $access): RedirectResponse
    {
        return $this->guarded(fn () => $access->endSessions($admin, $user, $request->ip()), 'Every session of :name was ended.', $user);
    }

    /**
     * Every permission with its group and label (English keys), for the forms.
     *
     * @return list<array{value: string, group: string, label: string, global: bool}>
     */
    public static function catalogue(): array
    {
        return array_values(array_map(fn (Permission $p): array => [
            'value' => $p->value,
            'group' => $p->group(),
            'label' => $p->label(),
            'global' => $p->isGlobal(),
        ], Permission::cases()));
    }

    /**
     * @param  \Closure(): void  $change
     */
    private function guarded(\Closure $change, string $done, User $user): RedirectResponse
    {
        try {
            $change();
        } catch (AccessRefused $refused) {
            $this->toast('error', $refused->getMessage());

            return back();
        }

        $this->toast('success', $done, ['name' => $user->name]);

        return back();
    }
}
