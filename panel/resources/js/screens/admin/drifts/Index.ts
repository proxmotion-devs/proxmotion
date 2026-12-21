import type { Drift, Paginated } from '@/types/admin';

export type Props = {
    drifts: Paginated<Drift>;
    /** Ignored drifts that still last, newest first. */
    ignored: Drift[];
};

import { trans } from 'laravel-vue-i18n';
import { useDateTime } from '@/composables/useDateTime';
import { formatMib } from '@/lib/format';
import { usePendingVisit } from '@/lib/pendingVisit';
import {
    accept,
    applyPower,
    dismiss,
    markError,
    restore,
} from '@/routes/admin/drifts';
import { enableAntiSpoofing } from '@/routes/admin/servers';
import type { DriftType } from '@/types/admin';
const actions = {
    accept,
    power: applyPower,
    dismiss,
    error: markError,
    restore,
};
export type DriftAction = keyof typeof actions | 'firewall';
export function useDriftActions(props: {
    readonly drifts: Drift[];
    readonly ignored?: boolean;
}) {
    const { formatDateTime } = useDateTime();

    // English keys, translated in the template.
    const typeLabels: Record<DriftType, string> = {
        missing_vm: 'VM missing on Proxmox',
        node_mismatch: 'Moved to another node',
        resource_mismatch: 'Different resources',
        power_mismatch: 'Power state differs',
        unmanaged_vm: 'VM not managed by the panel',
        firewall_mismatch: 'Anti-spoofing is not working',
    };

    // What FirewallChecker found (docs/adr/0033), English keys.
    const firewallProblems: Record<string, string> = {
        firewall_off: 'the VM firewall is off',
        ipfilter_off: 'the IP filter is off',
        macfilter_off: 'the MAC filter is off',
        radv_on: 'router advertisements are allowed',
        interface_firewall_off: 'a network card has no firewall flag',
        dhcp_server_allowed: 'the DHCP server rules are missing',
        network_cards_differ: 'a network card differs from the panel',
        addresses_differ: 'the IP set differs from the panel',
        isolation_rules_missing:
            'the isolation rules are missing or out of order',
        isolation_sets_differ: 'the isolation IP sets differ from the panel',
        firewall_rules_differ: 'the firewall rules differ from the panel',
        firewall_policy_open:
            'the firewall lets everything in although it is on',
        firewall_policy_differs: 'the firewall policy differs from the panel',
    };

    const list = (value: unknown): string[] =>
        Array.isArray(value) ? value.map(String) : [];

    /** Translated problems as one sentence: "The VM firewall is off, net0 has no firewall flag." */
    const problemSentence = (problems: unknown): string => {
        const text = list(problems)
            .map((problem) => trans(firewallProblems[problem] ?? problem))
            .join(', ');

        return text === ''
            ? ''
            : `${text.charAt(0).toUpperCase()}${text.slice(1)}.`;
    };

    const resources = (values: Drift['expected']) =>
        values
            ? `${String(values.cpu_cores)} vCPU · ${formatMib(Number(values.memory_mib))} · ${formatMib(Number(values.disk_mib))}`
            : '—';

    const { pending, busy, visit } = usePendingVisit();

    function choices(drift: Drift): DriftAction[] {
        if (props.ignored) return ['restore'];
        const result: DriftAction[] = [];
        switch (drift.type) {
            case 'node_mismatch':
            case 'resource_mismatch':
                result.push('accept');
                break;
            case 'missing_vm':
                result.push('error');
                break;
            case 'power_mismatch':
                result.push('power');
                break;
            case 'firewall_mismatch':
                if (drift.server) result.push('firewall');
                break;
        }
        return [...result, 'dismiss'];
    }
    function resolve(drift: Drift, action: DriftAction, finish?: () => void) {
        const current = props.drifts.find((item) => item.uuid === drift.uuid);
        if (
            !current ||
            pending.value !== null ||
            !choices(current).includes(action)
        ) {
            finish?.();
            return;
        }
        const route =
            action === 'firewall'
                ? enableAntiSpoofing(current.server!.uuid)
                : actions[action](current.uuid);
        visit(action + ':' + current.uuid, route, {
            onFinish: () => finish?.(),
        });
    }
    return {
        pending,
        busy,
        choices,
        resolve,
        typeLabels,
        problemSentence,
        resources,
        list,
        formatDateTime,
    };
}
