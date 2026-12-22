import { usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import {
    errorEnd,
    errorReplacements,
    errorSourceLabels,
    errorState,
    severityLabels,
    severityTones,
    type ErrorEnd,
    type ErrorParameters,
    type ErrorRow,
} from '@/lib/errors';
import { usePendingVisit } from '@/lib/pendingVisit';
import { help } from '@/routes/admin';
import { check, reopen, resolve } from '@/routes/admin/errors';

export type ErrorSample = {
    uuid: string;
    occurred_at: string | null;
    sample: string | null;
    parameters: ErrorParameters;
    stage: string | null;
    release: string | null;
    reference: string | null;
};
/** An earlier time the error was there. */
export type ErrorEpisode = {
    id: number;
    opened_at: string | null;
    ended_at: string | null;
    ended_by: ErrorEnd | null;
    lasted: string | null;
    occurrences: number;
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
        /** Location, cluster and node. */
        place?: string | null;
        /** Since when it is there this time. */
        opened_at?: string | null;
        /** What closes it while it is open (English key). */
        closes?: string | null;
        /** Whether the panel can look now if it is still there. */
        can_check?: boolean;
    };
    episodes?: ErrorEpisode[];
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
    // Checks of servers and clusters run in the queue: their result shows here.
    const { start, stop } = usePoll(
        10000,
        { only: ['error', 'episodes', 'samples'] },
        { autoStart: false },
    );
    watch(
        () => props.error.recovered_at === null,
        (open) => (open ? start() : stop()),
        { immediate: true },
    );

    return {
        pending,
        /** Hides what was seen; if it happens again, it is back. */
        resolve: () =>
            visit('resolve', resolve(props.error.uuid), {
                data: { generation: props.error.generation },
            }),
        /** Looks now whether it is still there. */
        check: () => visit('check', check(props.error.uuid)),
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
        /** Whether it is solved and how that is known (English key). */
        verdict: computed(() =>
            props.error.recovered_at === null
                ? (props.error.closes ?? null)
                : errorEnd(props.error.recovered_by).text,
        ),
        end: errorEnd,
        parameterLabels,
        severityLabels,
        severityTones,
        sourceLabels: errorSourceLabels,
    };
}
