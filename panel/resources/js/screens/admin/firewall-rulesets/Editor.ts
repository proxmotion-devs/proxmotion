import { computed, type Ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import type { FirewallRuleValues } from '@/types/admin';
export function useFirewallRuleEditor(
    rules: Ref<FirewallRuleValues[]>,
    props: {
        errors?: Partial<Record<string, string>>;
        errorKey?: string;
        max?: number;
    } = {},
) {
    const actions = computed(() => [
        { value: 'accept' as const, label: trans('Allow') },
        { value: 'drop' as const, label: trans('Block') },
    ]);

    const protocols = computed(() => [
        { value: 'tcp' as const, label: 'TCP' },
        { value: 'udp' as const, label: 'UDP' },
        { value: 'icmp' as const, label: 'ICMP' },
        { value: 'any' as const, label: trans('Any') },
    ]);

    // "Any" with a port is TCP and UDP to it; without one, all traffic.
    const withPort = (rule: FirewallRuleValues) => rule.protocol !== 'icmp';

    const update = (index: number, changes: Partial<FirewallRuleValues>) => {
        rules.value = rules.value.map((rule, i) => {
            if (i !== index) {
                return rule;
            }

            const changed = { ...rule, ...changes };

            // ICMP has no ports.
            return withPort(changed) ? changed : { ...changed, port: null };
        });
    };

    const text = (value: string | number): string | null =>
        String(value).trim() === '' ? null : String(value);

    const add = () => {
        if (rules.value.length >= Math.min(props.max ?? 50, 50)) return;
        rules.value = [
            ...rules.value,
            {
                action: 'accept',
                protocol: 'tcp',
                port: null,
                source: null,
                comment: null,
            },
        ];
    };

    const remove = (index: number) => {
        rules.value = rules.value.filter((_, i) => i !== index);
    };

    const move = (index: number, by: -1 | 1) => {
        const target = index + by;

        if (
            index < 0 ||
            index >= rules.value.length ||
            target < 0 ||
            target >= rules.value.length
        ) {
            return;
        }

        const list = [...rules.value];
        [list[index], list[target]] = [list[target], list[index]];
        rules.value = list;
    };

    const error = (index: number, field: string) =>
        props.errors?.[`${props.errorKey ?? 'rules'}.${index}.${field}`];

    const rowErrors = (index: number) =>
        ['action', 'protocol', 'port', 'source', 'comment']
            .map((field) => error(index, field))
            .filter((message): message is string => !!message);

    return {
        actions,
        protocols,
        withPort,
        update,
        text,
        add,
        remove,
        move,
        rowErrors,
    };
}
