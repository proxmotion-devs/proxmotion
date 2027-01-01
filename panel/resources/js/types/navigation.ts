import type { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';

export type SharedModulePage = {
    title: string;
    href: string;
};

export type SharedModule = {
    key: string;
    name: string;
    pages: SharedModulePage[];
};

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    /** Third-party text already in the reader's language; never translated as a panel key. */
    literal?: boolean;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isActive?: boolean;
    badge?: string;
    /** Third-party text already in the reader's language; never translated as a panel key. */
    literal?: boolean;
    /** Sub-pages, shown under the item when it is opened in the menu. */
    items?: NavItem[];
};
