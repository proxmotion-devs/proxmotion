import { usePage } from '@inertiajs/vue3';
import { useDateTime } from '@/composables/useDateTime';
import type { AppText, RevealedAppOutputs } from '@/types/admin';

export type AppOutputsProps = { revealed: RevealedAppOutputs };
/**
 * What an installed app reported (docs/adr/0015): text values to copy and
 * files to download, then the outputs of its latest actions (e.g. a new VPN
 * client). Shown once after Show details; nothing is kept in the browser.
 */
export function useAppOutputs() {
    const page = usePage<{ locale: string }>();
    const { formatDateTime } = useDateTime();

    const text = (value: AppText | null, fallback: string) =>
        value
            ? ((page.props.locale === 'tr' ? value.tr : null) ?? value.en)
            : fallback;

    const fileHref = (contentBase64: string) =>
        `data:application/octet-stream;base64,${contentBase64}`;

    return { text, fileHref, formatDateTime };
}
