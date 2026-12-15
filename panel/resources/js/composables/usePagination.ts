import { computed } from 'vue';
import type { ThemePaginator } from '@/types/theme';

export function usePagination(source: () => ThemePaginator) {
    const current = computed(() => source().current_page);
    const visible = computed(() => source().last_page > 1);
    const previous = computed(
        () =>
            ({
                label: 'Previous',
                url: source().links[0]?.url ?? null,
            }) as const,
    );
    const next = computed(
        () =>
            ({
                label: 'Next',
                url: source().links.at(-1)?.url ?? null,
            }) as const,
    );
    const pages = computed(() =>
        source()
            .links.slice(1, -1)
            .map(({ label, url }) => {
                if (!/^[1-9]\d*$/.test(label)) {
                    return {
                        kind: 'gap',
                        label: '...',
                        url: null,
                        active: false,
                    } as const;
                }
                const active = Number(label) === current.value;
                return {
                    kind: 'page',
                    label,
                    url: active ? null : url,
                    active,
                } as const;
            }),
    );
    return { previous, pages, next, current, visible };
}

export type ThemePagination = ReturnType<typeof usePagination>;
