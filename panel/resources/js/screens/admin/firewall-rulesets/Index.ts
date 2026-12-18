import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { store, update } from '@/routes/admin/firewall-rulesets';
import type { FirewallRuleValues, FirewallRuleset } from '@/types/admin';

export type Props = { rulesets: FirewallRuleset[] };

export function useIndex() {
    const dialogOpen = ref(false);
    const editing = ref<FirewallRuleset | null>(null);

    const starter: FirewallRuleValues[] = [
        {
            action: 'accept',
            protocol: 'tcp',
            port: '22',
            source: null,
            comment: 'SSH',
        },
    ];

    const form = useForm({
        name: '',
        description: '',
        default_policy: 'drop' as 'accept' | 'drop',
        is_active: true,
        rules: starter,
    });

    const policies = computed(() => [
        {
            value: 'drop' as const,
            label: trans('Block it: only what the rules allow comes in'),
        },
        { value: 'accept' as const, label: trans('Allow it') },
    ]);

    /** Whether the rules let SSH (22) or RDP (3389) in, like FirewallRule::opens(). */
    const opensRemoteAccess = computed(
        () =>
            form.default_policy === 'accept' ||
            form.rules.some((rule) => {
                if (
                    rule.action !== 'accept' ||
                    !['tcp', 'any'].includes(rule.protocol)
                ) {
                    return false;
                }

                if (!rule.port) {
                    return true;
                }

                const [from, to = from] = rule.port.split('-').map(Number);

                return [22, 3389].some((port) => port >= from && port <= to);
            }),
    );

    const openForm = (ruleset: FirewallRuleset | null) => {
        editing.value = ruleset;
        form.clearErrors();
        form.defaults({
            name: ruleset?.name ?? '',
            description: ruleset?.description ?? '',
            default_policy: ruleset?.default_policy ?? 'drop',
            is_active: ruleset?.is_active ?? true,
            rules: (ruleset?.rules ?? starter).map((rule) => ({ ...rule })),
        });
        form.reset();
        dialogOpen.value = true;
    };

    const submit = () => {
        if (!dialogOpen.value || form.processing) return;
        const action = editing.value ? update(editing.value.uuid) : store();

        form.submit(action, {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };

    const summary = (rules: FirewallRuleValues[]) =>
        rules
            .map((rule) =>
                [
                    rule.action === 'accept' ? '✓' : '✗',
                    rule.port ? `${rule.port}/${rule.protocol}` : rule.protocol,
                ].join(' '),
            )
            .join(', ');
    return {
        dialogOpen,
        editing,
        form: fields(form, [
            'name',
            'description',
            'default_policy',
            'is_active',
            'rules',
        ]),
        policies,
        opensRemoteAccess,
        openForm,
        submit,
        summary,
    };
}
