import { computed } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { formatTraffic, formatUsageValue, percentage } from '@/lib/format';
import { usePendingVisit } from '@/lib/pendingVisit';
import type { ServerUsage, UsageViolation } from '@/types/admin';
import { usageExempt as action } from '@/routes/admin/servers';

export type ServerUsageProps = {
    usage: ServerUsage;
    exempt: boolean;
    server: string;
};
/**
 * Traffic of the current period against the server's quota, and the latest
 * times it went over its quota or a usage limit (docs/adr/0039).
 */
export function useServerUsage(props: Readonly<ServerUsageProps>) {
    const server = props.server;

    const { formatDateTime } = useDateTime();

    const traffic = computed(() => props.usage.traffic);

    const percent = computed(() => {
        const used = percentage(
            traffic.value.counted_bytes,
            traffic.value.quota_bytes,
        );

        return used === null ? null : Math.min(100, used);
    });

    // English keys, translated in the template.
    const actions: Record<UsageViolation['action'], string> = {
        none: 'Recorded only',
        stop: 'Stopped',
        throttle: 'Slowed down',
        suspend: 'Suspended',
    };

    const amount = (violation: UsageViolation, value: number): string =>
        formatUsageValue(violation.unit, value);

    const { pending, visit } = usePendingVisit();
    const toggleExempt = () => {
        if (server !== props.server) return;
        visit('exempt', action(server), {
            data: { usage_exempt: !props.exempt },
        });
    };
    return {
        traffic,
        percent,
        actions,
        amount,
        toggleExempt,
        formatDateTime,
        formatTraffic,
        pending,
    };
}
