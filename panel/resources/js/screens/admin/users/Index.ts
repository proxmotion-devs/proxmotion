import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onScopeDispose, ref, watch } from 'vue';
import {
    destroy as destroyRole,
    store as storeRole,
    update as updateRole,
} from '@/routes/admin/roles';
import { disable, enable, store, update } from '@/routes/admin/users';
import { destroy as endSessions } from '@/routes/admin/users/sessions';
import { reset as resetTwoFactor } from '@/routes/admin/users/two-factor';

/** One permission of the catalogue; group and label are English keys. */
export type PermissionItem = {
    value: string;
    group: string;
    label: string;
    /** Takes effect only for administrators who see all infrastructure. */
    global: boolean;
};

export type RoleItem = {
    uuid: string;
    name: string;
    description: string | null;
    is_owner: boolean;
    is_system: boolean;
    permissions: string[];
    users_count: number;
    /** Whether the current administrator may give this role. */
    assignable: boolean;
};

export type AdministratorItem = {
    uuid: string;
    name: string;
    email: string;
    two_factor: boolean;
    created_at: string | null;
    created_by: string | null;
    last_login_at: string | null;
    last_login_ip: string | null;
    disabled: boolean;
    role: string | null;
    role_name: string | null;
    is_owner: boolean;
    scope_all: boolean;
    allow: string[];
    deny: string[];
    is_self: boolean;
    /** Whether the current administrator may change this account. */
    editable: boolean;
};

export type Props = {
    users: AdministratorItem[];
    roles?: RoleItem[];
    permissions?: PermissionItem[];
    canManage?: boolean;
    canManageRoles?: boolean;
};

/** How one permission is set for one administrator. */
export type Override = 'role' | 'allow' | 'deny';

export type PermissionGroup = { title: string; items: PermissionItem[] };

/** The catalogue in its groups, in the order the server sent them. */
export function groupPermissions(
    permissions: PermissionItem[],
): PermissionGroup[] {
    const groups = new Map<string, PermissionItem[]>();
    for (const permission of permissions) {
        groups.set(permission.group, [
            ...(groups.get(permission.group) ?? []),
            permission,
        ]);
    }
    return [...groups].map(([title, items]) => ({ title, items }));
}

export function useIndex() {
    const dialogOpen = ref(false);
    const form = useForm({ name: '', email: '', password: '' });

    const forgetPassword = () => {
        form.password = '';
    };
    watch(
        dialogOpen,
        (open) => {
            if (!open) forgetPassword();
        },
        { flush: 'sync' },
    );
    onScopeDispose(forgetPassword);
    const openForm = () => {
        if (form.processing || dialogOpen.value) return;
        form.reset();
        form.clearErrors();
        dialogOpen.value = true;
    };

    const submit = () => {
        if (!dialogOpen.value || form.processing) return;
        form.submit(store(), {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return { dialogOpen, form, openForm, submit };
}

/** The access dialog of one administrator: role, overrides and scope. */
export function useAccessEditor() {
    const editing = ref<AdministratorItem | null>(null);
    const open = ref(false);
    const form = useForm({
        role: null as string | null,
        allow: [] as string[],
        deny: [] as string[],
        scope_all: false,
    });

    const edit = (user: AdministratorItem) => {
        if (!user.editable || form.processing) return;
        editing.value = user;
        form.defaults({
            role: user.role,
            allow: [...user.allow],
            deny: [...user.deny],
            scope_all: user.scope_all,
        });
        form.reset();
        form.clearErrors();
        open.value = true;
    };

    const overrideOf = (value: string): Override =>
        form.deny.includes(value)
            ? 'deny'
            : form.allow.includes(value)
              ? 'allow'
              : 'role';

    const setOverride = (value: string, override: Override) => {
        form.allow = form.allow.filter((item) => item !== value);
        form.deny = form.deny.filter((item) => item !== value);
        if (override === 'allow') form.allow = [...form.allow, value];
        if (override === 'deny') form.deny = [...form.deny, value];
    };

    const submit = () => {
        const user = editing.value;
        if (!user || form.processing) return;
        form.submit(update(user.uuid), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    return { editing, open, form, edit, overrideOf, setOverride, submit };
}

/** Disable, enable, reset two-factor authentication and end sessions. */
export function useAccountActions() {
    const pending = ref<string | null>(null);
    const confirming = ref<{
        kind: 'disable' | 'two-factor' | 'sessions';
        user: AdministratorItem;
    } | null>(null);

    const run = (user: AdministratorItem, kind: string) => {
        if (pending.value !== null) return;
        const action =
            kind === 'disable'
                ? disable(user.uuid)
                : kind === 'enable'
                  ? enable(user.uuid)
                  : kind === 'two-factor'
                    ? resetTwoFactor(user.uuid)
                    : endSessions(user.uuid);
        router.visit(action, {
            preserveScroll: true,
            onStart: () => (pending.value = `${kind}:${user.uuid}`),
            onFinish: () => (pending.value = null),
        });
    };

    const ask = (
        user: AdministratorItem,
        kind: 'disable' | 'two-factor' | 'sessions',
    ) => {
        if (user.editable) confirming.value = { kind, user };
    };

    const confirm = () => {
        const current = confirming.value;
        confirming.value = null;
        if (current) run(current.user, current.kind);
    };

    const confirmOpen = computed({
        get: () => confirming.value !== null,
        set: (value: boolean) => {
            if (!value) confirming.value = null;
        },
    });

    return {
        pending,
        confirming,
        confirmOpen,
        ask,
        confirm,
        enable: (user: AdministratorItem) => run(user, 'enable'),
    };
}

/** The role dialog: create, copy or change a role. */
export function useRoleEditor() {
    const editing = ref<RoleItem | null>(null);
    const open = ref(false);
    const form = useForm({
        name: '',
        description: '',
        permissions: [] as string[],
    });

    const start = (role: RoleItem | null, copy = false) => {
        if (form.processing) return;
        editing.value = copy ? null : role;
        form.defaults({
            name: role
                ? copy
                    ? trans(':name (copy)', { name: role.name })
                    : role.name
                : '',
            description: role?.description ?? '',
            permissions: role ? [...role.permissions] : [],
        });
        form.reset();
        form.clearErrors();
        open.value = true;
    };

    const toggle = (value: string, on: boolean) => {
        form.permissions = on
            ? [...new Set([...form.permissions, value])]
            : form.permissions.filter((item) => item !== value);
    };

    const toggleGroup = (group: PermissionGroup, on: boolean) => {
        for (const item of group.items) toggle(item.value, on);
    };

    const submit = () => {
        if (form.processing) return;
        const role = editing.value;
        form.submit(role ? updateRole(role.uuid) : storeRole(), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    // Deleting asks first: the page sets `deleting` and calls `remove` on yes.
    const deleting = ref<RoleItem | null>(null);
    const remove = () => {
        const role = deleting.value;
        deleting.value = null;
        if (role)
            router.visit(destroyRole(role.uuid), { preserveScroll: true });
    };

    return {
        editing,
        open,
        form,
        start,
        toggle,
        toggleGroup,
        submit,
        deleting,
        remove,
    };
}
