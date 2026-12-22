import { usePage } from '@inertiajs/vue3';
import { useMounted } from '@vueuse/core';
import { formatDateTime, knownTimeZone } from '@/lib/format';

export type UseDateTimeReturn = {
    formatDateTime: (iso: string | null | undefined) => string;
    /** A date or time written with these options, e.g. on the axis of a chart. */
    formatDate: (
        time: number | string | Date,
        options: Intl.DateTimeFormatOptions,
    ) => string;
};

/**
 * Formats dates in the page's locale and the time zone of Panel settings >
 * General (docs/adr/0077). Without one (an unknown zone, a theme older than
 * the panel) the browser's own takes over once the component has mounted: the
 * server-side render does not know it and uses UTC.
 */
export function useDateTime(): UseDateTimeReturn {
    const page = usePage();
    const mounted = useMounted();
    const zone = () =>
        knownTimeZone(page.props.timezone) ??
        (mounted.value ? undefined : 'UTC');

    return {
        formatDateTime: (iso) => formatDateTime(iso, page.props.locale, zone()),
        formatDate: (time, options) =>
            new Intl.DateTimeFormat(page.props.locale, {
                ...options,
                timeZone: zone(),
            }).format(new Date(time)),
    };
}
