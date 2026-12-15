import { router } from '@inertiajs/vue3';
import { computed, readonly, ref, shallowRef, watch } from 'vue';
import { power } from '@/routes/admin/servers';
import type { PowerAction, ServerStatus } from '@/types/admin';
import { actionErrors } from '@/lib/actionErrors';
import type { RouteDefinition } from '@/wayfinder';

export type PowerOption = Readonly<{
    value: PowerAction;
    label: string;
    question: string;
    description: string;
    when: 'stopped' | 'running';
}>;
const actions = (
    [
        {
            value: 'start',
            label: 'Start',
            question: '',
            description: '',
            when: 'stopped',
        },
        {
            value: 'shutdown',
            label: 'Shut down',
            question: 'Shut down the server?',
            description:
                'The operating system is asked to shut down cleanly. If it is still running after the shutdown timeout of Panel settings, its power is cut.',
            when: 'running',
        },
        {
            value: 'reboot',
            label: 'Reboot',
            question: 'Reboot the server?',
            description:
                'The operating system is asked to restart. Running programs are stopped.',
            when: 'running',
        },
        {
            value: 'stop',
            label: 'Stop',
            question: 'Stop the server?',
            description:
                'The server is switched off immediately, like pulling the plug. Unsaved data may be lost.',
            when: 'running',
        },
    ] satisfies PowerOption[]
).map((item) => Object.freeze(item));

export type PowerTarget = {
    server: { uuid: string; hostname: string; status: ServerStatus };
    power: string | null | undefined;
    busy: boolean;
    vm?: 'present' | 'missing' | 'elsewhere' | 'moving';
};

export function useServerPower(source: () => PowerTarget) {
    return usePowerController(source, (server, action) =>
        power({ server, action }),
    );
}

// The original PowerControls contract supplies its own typed Wayfinder action.
export function usePowerController(
    source: () => PowerTarget,
    route: (uuid: string, action: PowerAction) => RouteDefinition<'post'>,
) {
    const target = computed(source);
    const uuid = computed(() => target.value.server.uuid);
    const hostname = computed(() => target.value.server.hostname);
    const blocked = computed(() => {
        const { server, vm, busy } = target.value;
        return (
            !server.uuid ||
            server.status !== 'active' ||
            busy ||
            (vm !== undefined && vm !== 'present')
        );
    });
    const options = computed<readonly PowerOption[]>(() => {
        const state = target.value.power;
        // Unreported and unfamiliar states preserve the existing four choices.
        return actions.filter(
            (item) =>
                (state !== 'running' && state !== 'stopped') ||
                item.when === state,
        );
    });

    const pending = shallowRef<Readonly<
        PowerOption & { uuid: string; hostname: string }
    > | null>(null);
    const submitting = ref<PowerAction | null>(null);
    const error = ref<string | null>(null);
    const processing = computed(() => submitting.value !== null);
    const available = computed(() =>
        blocked.value || processing.value ? [] : options.value,
    );
    let sequence = 0;
    function cancel() {
        pending.value = null;
    }
    watch(
        uuid,
        () => {
            sequence++;
            cancel();
            submitting.value = null;
            error.value = null;
        },
        { flush: 'sync' },
    );
    watch(hostname, cancel, { flush: 'sync' });
    watch(
        available,
        (options) => {
            if (!options.some((item) => item.value === pending.value?.value))
                cancel();
        },
        { flush: 'sync' },
    );

    function send(action: PowerAction) {
        const request = ++sequence;
        router.visit(route(uuid.value, action), {
            preserveScroll: true,
            onStart: () => {
                if (request !== sequence) return;
                submitting.value = action;
                error.value = null;
                cancel();
            },
            ...actionErrors((message) => {
                if (request === sequence) error.value = message;
            }),
            onFinish: () => {
                if (request === sequence) submitting.value = null;
            },
        });
    }
    function choose(action: PowerAction) {
        if (processing.value || pending.value) return;
        const option = available.value.find((item) => item.value === action);
        if (!option) return;
        if (action === 'start') send(action);
        else
            pending.value = Object.freeze({
                ...option,
                uuid: uuid.value,
                hostname: hostname.value,
            });
    }
    function confirm() {
        const item = pending.value;
        if (
            !item ||
            processing.value ||
            item.uuid !== uuid.value ||
            !available.value.some((option) => option.value === item.value)
        )
            return;
        send(item.value);
    }
    return {
        uuid,
        hostname,
        options,
        available,
        blocked,
        pending: readonly(pending),
        processing,
        submitting: readonly(submitting),
        error: readonly(error),
        choose,
        cancel,
        confirm,
    };
}

export type ServerPower = ReturnType<typeof useServerPower>;
