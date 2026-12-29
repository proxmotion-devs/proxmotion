import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';

/**
 * The value of a setting the theme declares in its theme.json (docs/adr/0113):
 * the administrator's own, else the theme's default. `fallback` counts where
 * the setting does not exist, e.g. in a child theme that removed it.
 */
export function useThemeSetting<T extends string | number | boolean>(
    key: string,
    fallback: T,
): ComputedRef<T> {
    const page = usePage();
    return computed(() => {
        const value = page.props?.themeSettings?.values?.[key];
        return typeof value === typeof fallback ? (value as T) : fallback;
    });
}
