import type { Drift } from '@/types/admin';

type Problems = Pick<Drift, 'type' | 'actual'>;

const problemsOf = (drift: Problems): string[] => {
    const problems = drift.actual?.problems;

    return Array.isArray(problems) ? problems.map(String) : [];
};

// Like ServerDrift::isCardProblem(): bridge, VLAN tag and MAC address of a card (docs/adr/0076).
const isCardProblem = (problem: string) => problem.startsWith('network_card');

/** Whether the VM firewall itself is wrong, which *Enable anti-spoofing* restores. */
export const hasFirewallProblem = (drift: Problems): boolean => {
    const problems = problemsOf(drift);

    return (
        drift.type === 'firewall_mismatch' &&
        (problems.length === 0 ||
            problems.some((problem) => !isCardProblem(problem)))
    );
};

/** Whether a network card differs from the panel, which *Enable anti-spoofing* never writes. */
export const hasCardProblem = (drift: Problems): boolean =>
    drift.type === 'firewall_mismatch' && problemsOf(drift).some(isCardProblem);
