import type { Drift, Paginated } from '@/types/admin';

export type Props = {
    drifts: Paginated<Drift>;
    /** Ignored drifts that still last, newest first. */
    ignored: Drift[];
};

import { trans } from 'laravel-vue-i18n';
import { useDateTime } from '@/composables/useDateTime';
import { hasCardProblem, hasFirewallProblem } from '@/lib/driftProblems';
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

    /** The title of one drift: a differing network card is not a spoofing gap. */
    const driftLabel = (drift: Drift): string =>
        hasCardProblem(drift) && !hasFirewallProblem(drift)
            ? 'Network card differs from the panel'
            : typeLabels[drift.type];

    // What FirewallChecker found (docs/adr/0033), English keys.
    const firewallProblems: Record<string, string> = {
        firewall_off: 'the VM firewall is off',
        ipfilter_off: 'the IP filter is off',
        macfilter_off: 'the MAC filter is off',
        radv_on: 'router advertisements are allowed',
        interface_firewall_off: 'a network card has no firewall flag',
        dhcp_server_allowed: 'the DHCP server rules are missing',
        // Found before 1.0.8-beta.3, which tells the differences apart.
        network_cards_differ: 'a network card differs from the panel',
        network_card_missing: 'a network card is missing',
        network_card_bridge_mismatch: 'a network card is on another bridge',
        network_card_vlan_mismatch: 'a network card has another VLAN tag',
        network_card_mac_mismatch: 'a network card has another MAC address',
        network_card_trunk_open: 'a network card can reach other VLANs',
        network_cards_invalid:
            'the addresses do not fit the network cards of the server',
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

    // One line per card setting that differs, with both values.
    const cardTexts: Record<string, string> = {
        network_card_bridge_mismatch:
            ':card is on bridge :actual instead of :expected.',
        network_card_vlan_mismatch:
            ':card has VLAN tag :actual instead of :expected.',
        network_card_mac_mismatch:
            ':card has MAC address :actual instead of :expected.',
        network_card_trunk_open:
            ':card carries every VLAN of its bridge: the server can add VLAN tags of its own and reach other networks.',
        network_card_missing:
            ':card is missing; its recorded MAC address is :expected.',
    };

    // How to put a card right, from FirewallChecker::repair(); drifts found before have none.
    const repairTexts: Record<string, string> = {
        apply_again:
            'To write bridge, VLAN tag and MAC address back, open the server and choose Edit IP addresses, then Apply again.',
        container:
            'The panel cannot change the network card of a container: correct it in Proxmox, or reinstall the server.',
        mac: 'The panel changes nothing on this VM while net0 does not have its recorded MAC address: set it in Proxmox first, then open the server and choose Edit IP addresses, then Apply again.',
    };

    /** What differs on each network card, and how the panel writes it back. */
    const cardDifferences = (actual: Drift['actual']): string[] => {
        const problems = list(actual?.problems);
        const differences = Array.isArray(actual?.differences)
            ? (actual.differences as unknown as {
                  card: string;
                  problem: string;
                  expected: string | null;
                  actual: string | null;
              }[])
            : [];
        const lines = differences
            .filter((item) => cardTexts[item.problem])
            .map((item) =>
                trans(cardTexts[item.problem], {
                    card: item.card,
                    expected: item.expected ?? trans('none'),
                    actual: item.actual ?? trans('none'),
                }),
            );

        return problems.some((problem) => problem.startsWith('network_card_'))
            ? [
                  ...lines,
                  trans(
                      repairTexts[String(actual?.repair)] ??
                          repairTexts.apply_again,
                  ),
              ]
            : lines;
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
                if (drift.server && hasFirewallProblem(drift))
                    result.push('firewall');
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
        driftLabel,
        problemSentence,
        cardDifferences,
        resources,
        list,
        formatDateTime,
    };
}
