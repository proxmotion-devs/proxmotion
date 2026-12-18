import { router } from '@inertiajs/vue3';
import { logout } from '@/routes';
import { edit } from '@/routes/profile';

export function useAccountMenu() {
    return {
        profile: edit(),
        logout: logout(),
        beforeLogout: () => router.flushAll(),
    };
}
