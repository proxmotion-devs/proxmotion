import { usePage } from '@inertiajs/vue3';
import { useDateTime } from '@/composables/useDateTime';
import { createNumberFormatters, percentage } from '@/lib/format';

export function useFormatters() {
    const page = usePage();
    return {
        ...createNumberFormatters(() => page.props.locale),
        ...useDateTime(),
        percentage,
    };
}

export type ThemeFormatters = ReturnType<typeof useFormatters>;
