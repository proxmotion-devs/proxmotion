import { usePage } from '@inertiajs/vue3';
import { computed, readonly } from 'vue';
import type { User } from '@/types/auth';

export type StaffIdentity = Readonly<Pick<User, 'name' | 'email' | 'avatar'>>;

export function useModuleLinks() {
    const page = usePage();
    return computed(() => readonly(page?.props?.moduleLinks ?? []));
}

export function useBranding() {
    const page = usePage();
    return computed(() => readonly(page.props.branding));
}

export function useAuth() {
    const page = usePage();
    const user = computed<StaffIdentity | null>(() => {
        // Guest pages share the same root layout. Never forward the complete user payload.
        const current = page.props.auth?.user;
        if (!current) return null;
        const { name, email, avatar } = current;
        return Object.freeze({ name, email, avatar });
    });
    return { user, authenticated: computed(() => user.value !== null) };
}

export function usePermissions() {
    const page = usePage();
    // This controls visibility only. Laravel still checks every request (docs/adr/0067).
    const granted = computed(() => {
        const list = page.props?.auth?.user?.permissions;
        return new Set(Array.isArray(list) ? (list as string[]) : []);
    });
    return {
        manageThemes: computed(() => page.props.manageThemes === true),
        /** Whether the signed-in administrator holds a permission value. */
        can: (permission: string) => granted.value.has(permission),
    };
}
