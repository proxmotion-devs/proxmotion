import { usePage } from '@inertiajs/vue3';
import { computed, readonly } from 'vue';
import type { User } from '@/types/auth';

export type StaffIdentity = Readonly<Pick<User, 'name' | 'email' | 'avatar'>>;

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
    // This controls visibility only. Laravel still checks the gate on every request.
    return { manageThemes: computed(() => page.props.manageThemes === true) };
}
