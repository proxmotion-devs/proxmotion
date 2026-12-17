import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { home } from '@/routes';
import { dashboard } from '@/routes/admin';
import { edit as appearance } from '@/routes/appearance';
import { edit as notifications } from '@/routes/notifications';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
import type { BreadcrumbItem } from '@/types/navigation';

export type AppLayoutProps = { breadcrumbs?: BreadcrumbItem[] };
export type AuthLayoutProps = { title?: string; description?: string };

export function useLayoutLinks() {
    const page = usePage();
    const path = computed(() => new URL(page.url, 'http://localhost').pathname);
    function isActive(href: BreadcrumbItem['href'], descendants = false) {
        const url = typeof href === 'string' ? href : href.url;
        const target = new URL(url, 'http://localhost').pathname;
        return (
            path.value === target ||
            (descendants && path.value.startsWith(target + '/'))
        );
    }
    const settings = computed(() =>
        [
            { title: 'Profile', href: profile() },
            { title: 'Security', href: security() },
            { title: 'Appearance', href: appearance() },
            { title: 'Notifications', href: notifications() },
        ].map((item) => ({ ...item, active: isActive(item.href, true) })),
    );
    return {
        sidebarOpen: computed(() => page.props.sidebarOpen),
        home: home(),
        dashboard: dashboard(),
        settings,
        isActive,
    };
}
export type LayoutLinks = ReturnType<typeof useLayoutLinks>;
