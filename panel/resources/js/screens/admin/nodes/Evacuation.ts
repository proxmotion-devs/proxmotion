import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { evacuate } from '@/routes/admin/nodes';
export type EvacuationServer = {
    uuid: string;
    hostname: string;
    vmid: number;
    status: string;
    power: string | null;
    routed: boolean;
    refusal: string | null;
};

export type EvacuationTarget = {
    value: string;
    label: string;
    online: boolean;
    maintenance: boolean;
    storages: { name: string; type: string; shared: boolean }[];
};

type EvacuationResult = {
    uuid: string;
    hostname: string | null;
    move: string | null;
    reason: string | null;
};

export type NodeEvacuationProps = {
    node: { uuid: string; name: string; is_maintenance: boolean };
    servers: EvacuationServer[];
    targets: EvacuationTarget[];
};
export function useNodeEvacuation(props: Readonly<NodeEvacuationProps>) {
    const open = ref(false);
    const results = ref<EvacuationResult[]>([]);

    const movable = computed(() =>
        props.servers.filter((server) => server.refusal === null),
    );

    const form = useForm({
        target_node: null as string | null,
        storage: '' as string,
        servers: [] as string[],
        routed_confirmed: false,
        maintenance: true,
    });

    const targetOptions = computed(() =>
        props.targets.map((target) => ({
            value: target.value,
            label: !target.online
                ? `${target.label} (${trans('offline')})`
                : target.maintenance
                  ? `${target.label} (${trans('maintenance')})`
                  : target.label,
            disabled: !target.online,
        })),
    );

    const storageOptions = computed(() => [
        { value: '', label: trans('Choose automatically') },
        ...(props.targets
            .find((target) => target.value === form.target_node)
            ?.storages.map((storage) => ({
                value: storage.name,
                label: `${storage.name} (${storage.type}${storage.shared ? `, ${trans('shared')}` : ''})`,
            })) ?? []),
    ]);

    watch(
        () => form.target_node,
        () => {
            form.storage = '';
            form.routed_confirmed = false;
        },
        { flush: 'sync' },
    );

    const routedChosen = computed(() =>
        props.servers.some(
            (server) => server.routed && form.servers.includes(server.uuid),
        ),
    );

    const toggle = (uuid: string, on: boolean) => {
        if (
            on &&
            (!movable.value.some((server) => server.uuid === uuid) ||
                form.servers.includes(uuid))
        )
            return;
        form.routed_confirmed = false;
        form.servers = on
            ? [...form.servers, uuid]
            : form.servers.filter((chosen) => chosen !== uuid);
    };

    const start = () => {
        form.clearErrors();
        form.target_node =
            props.targets.find((target) => target.online && !target.maintenance)
                ?.value ?? null;
        form.storage = '';
        form.servers = movable.value.map((server) => server.uuid);
        form.routed_confirmed = false;
        form.maintenance = !props.node.is_maintenance;
        results.value = [];
        open.value = true;
    };

    const canSubmit = computed(
        () =>
            open.value &&
            !form.processing &&
            form.servers.length > 0 &&
            form.servers.every((id) =>
                movable.value.some((server) => server.uuid === id),
            ) &&
            targetOptions.value.some(
                (target) =>
                    target.value === form.target_node && !target.disabled,
            ) &&
            storageOptions.value.some(
                (option) => option.value === form.storage,
            ) &&
            (!routedChosen.value || form.routed_confirmed),
    );
    const submit = () =>
        canSubmit.value &&
        form.submit(evacuate(props.node.uuid), {
            preserveScroll: true,
            onSuccess: (page) => {
                results.value = (page.flash.evacuation ??
                    []) as EvacuationResult[];
                open.value = false;
            },
        });

    return {
        form: fields(form, [
            'target_node',
            'storage',
            'servers',
            'routed_confirmed',
            'maintenance',
        ]),
        open,
        results,
        movable,
        targetOptions,
        storageOptions,
        routedChosen,
        toggle,
        start,
        submit,
        canSubmit,
    };
}
