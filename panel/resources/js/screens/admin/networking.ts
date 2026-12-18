import { router } from '@inertiajs/vue3';
import {
    index as dns,
    destroy as removeDns,
} from '@/routes/admin/dns-providers';
import {
    index as firewall,
    destroy as removeRuleset,
} from '@/routes/admin/firewall-rulesets';
import { show, destroy as removePool } from '@/routes/admin/ip-pools';

export const networkLinks = {
    dnsProviders: () => dns(),
    firewallRulesets: () => firewall(),
    ipPool: (uuid: string) => show(uuid),
} as const;

// Keep dependency checks and refusal messages on the server, including pending moves.
function remove(action: ReturnType<typeof removePool>, finish: () => void) {
    router.visit(action, { preserveScroll: true, onFinish: finish });
}
export const networkRemoval = {
    pool: (uuid: string, finish: () => void) =>
        remove(removePool(uuid), finish),
    provider: (uuid: string, finish: () => void) =>
        remove(removeDns(uuid), finish),
    ruleset: (uuid: string, finish: () => void) =>
        remove(removeRuleset(uuid), finish),
} as const;
