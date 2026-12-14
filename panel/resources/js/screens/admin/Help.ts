import type { SetupProgress } from '@/types/admin';

export type Props = {
    setup: SetupProgress;
    docsUrl: string | null;
};

export function useHelp() {
    const topics = [
        ['getting-started', 'Getting started'],
        ['os-templates', 'OS templates'],
        ['apps', 'Apps'],
        ['billing', 'Billing systems'],
        ['troubleshooting', 'Troubleshooting'],
    ] as const;
    return { topics };
}
