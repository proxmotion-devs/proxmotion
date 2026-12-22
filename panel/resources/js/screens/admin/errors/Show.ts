import { computed } from 'vue';
import {
    errorReplacements,
    errorSourceLabels,
    errorState,
    severityLabels,
    severityTones,
    type ErrorParameters,
    type ErrorRow,
} from '@/lib/errors';
import { usePendingVisit } from '@/lib/pendingVisit';
import { help } from '@/routes/admin';
import { reopen, resolve } from '@/routes/admin/errors';

export type ErrorSample = {
    uuid: string;
    occurred_at: string | null;
    sample: string | null;
    parameters: ErrorParameters;
    stage: string | null;
    release: string | null;
    reference: string | null;
};
export type Props = {
    error: ErrorRow & {
        explanation: string;
        steps: string[];
        /** A document of the repository. */
        guide: string | null;
        /** A section of the Help page. */
        help: string | null;
        /** The record's page, while it exists. */
        href: string | null;
    };
    samples: ErrorSample[];
    canResolve: boolean;
};

/** What the parameters are called (English keys). */
const parameterLabels: Record<string, string> = {
    operation: 'Operation',
    step: 'Step',
    gateway: 'Gateway',
    bridge: 'Bridge',
    vlan: 'VLAN tag',
    vlan_aware: 'Bridge is VLAN aware',
    script: 'Script',
    check: 'Check',
    app: 'App',
    event: 'Event',
    attempt: 'Attempt',
    status: 'Status',
    pool: 'IP pool',
    address: 'Address',
    job: 'Job',
    exception: 'Exception',
    command: 'Command',
    component: 'Component',
    route: 'Route',
    asset: 'File',
    line: 'Line and column',
    unit: 'Service',
    state: 'State',
    target: 'Target',
    version: 'Version',
    count: 'Count',
};

/** One error of the error center: what it means and how to fix it. */
export function useErrorDetails(props: Props) {
    const { pending, visit } = usePendingVisit();

    return {
        pending,
        /** Hides what was seen; if it happens again, it is back. */
        resolve: () =>
            visit('resolve', resolve(props.error.uuid), {
                data: { generation: props.error.generation },
            }),
        reopen: () => visit('reopen', reopen(props.error.uuid)),
        replacements: computed(() => errorReplacements(props.error.parameters)),
        parameters: computed(() =>
            Object.entries(errorReplacements(props.error.parameters)).filter(
                ([, value]) => value !== '—',
            ),
        ),
        guideUrl: computed(() =>
            props.error.guide === null
                ? null
                : `https://github.com/proxmotion-devs/proxmotion/blob/main/${props.error.guide}`,
        ),
        helpUrl: computed(() =>
            props.error.help === null
                ? null
                : `${help().url}#${props.error.help}`,
        ),
        state: computed(() => errorState(props.error)),
        parameterLabels,
        severityLabels,
        severityTones,
        sourceLabels: errorSourceLabels,
    };
}
