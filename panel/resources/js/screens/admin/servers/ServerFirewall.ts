import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, watch } from 'vue';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { firewall as firewallRoute } from '@/routes/admin/servers';
import { ruleset as rulesetRoute } from '@/routes/admin/servers/firewall';
import type { ServerFirewall } from '@/types/admin';
export type ServerFirewallProps = {
    server: string;
    firewall: ServerFirewall;
    disabled?: boolean;
};
/**
 * A server's firewall (docs/adr/0035): what happens to traffic no rule
 * matches, its inbound rules (always applied), a rule set to apply and the
 * ports its apps open. Saving queues an apply_firewall
 * task, like the customer's changes through the billing API.
 */
export function useServerFirewall(props: Readonly<ServerFirewallProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    const form = useForm({
        default_policy: props.firewall.default_policy,
        rules: props.firewall.rules,
    });
    useUnsavedChanges(() => form.isDirty);

    const rulesetForm = useForm({
        ruleset: (props.firewall.rulesets[0]?.value ?? null) as string | null,
        mode: 'replace' as 'replace' | 'append',
    });

    // After a save the page reloads the firewall as stored (a default rule may have been added).
    watch(
        () => props.firewall,
        (firewall) => {
            form.defaults({
                default_policy: firewall.default_policy,
                rules: firewall.rules,
            });
            form.reset();
        },
    );

    const policies = computed(() => [
        { value: 'accept' as const, label: trans('Allow it') },
        {
            value: 'drop' as const,
            label: trans('Block it: only what the rules allow comes in'),
        },
    ]);

    const modes = computed(() => [
        { value: 'replace' as const, label: trans('Replace the rules') },
        { value: 'append' as const, label: trans('Add to the rules') },
    ]);

    const pending = () =>
        blocked() || form.processing || rulesetForm.processing;
    const save = () => {
        if (pending() || !form.isDirty) return;
        form.submit(firewallRoute(props.server), { preserveScroll: true });
    };
    const applyRuleset = () => {
        if (pending() || !rulesetForm.ruleset) return;
        rulesetForm.submit(rulesetRoute(props.server), {
            preserveScroll: true,
        });
    };
    return { form, rulesetForm, policies, modes, save, applyRuleset };
}
