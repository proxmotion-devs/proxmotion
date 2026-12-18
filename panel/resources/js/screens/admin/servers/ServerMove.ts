import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import { formatMib } from '@/lib/format';
import type { MoveOptions, ServerMoveKind } from '@/types/admin';
import { move as send } from '@/routes/admin/servers';
import { confirmsHostname } from '@/lib/hostname';
export type ServerMoveProps = {
    server: string;
    options: MoveOptions;
    hostname: string;
    disabled?: boolean;
};
export function useServerMove(props: Readonly<ServerMoveProps>) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const open = ref(false);

    const form = useForm({
        target: 'node' as 'node' | 'group',
        node: null as string | null,
        placement_group: null as string | null,
        storage: '' as string | null,
        ipv4_pool: '' as string | null,
        routed_confirmed: false,
        confirm_hostname: '',
    });

    const targetOptions = computed(() => [
        { value: 'node', label: trans('A node') },
        { value: 'group', label: trans('A placement group (least used node)') },
    ]);

    const nodeOptions = computed(() =>
        props.options.nodes.map((node) => ({
            value: node.value,
            label:
                node.refusal !== null
                    ? `${node.label} — ${node.refusal}`
                    : node.maintenance
                      ? `${node.label} (${trans('maintenance')})`
                      : node.label,
            disabled: node.refusal !== null,
            group: node.location_name,
        })),
    );

    const groupOptions = computed(() =>
        props.options.placementGroups.map((group) => ({
            value: group.value,
            label: group.label,
            group: group.location_name,
        })),
    );

    const selectedNode = computed(
        () =>
            props.options.nodes.find((node) => node.value === form.node) ??
            null,
    );

    const targetLocation = computed(() =>
        form.target === 'node'
            ? (selectedNode.value?.location ?? null)
            : (props.options.placementGroups.find(
                  (group) => group.value === form.placement_group,
              )?.location ?? null),
    );

    // A placement group may hold nodes of another cluster: the server then asks for the hostname.
    const kind = computed<ServerMoveKind | null>(() => {
        if (targetLocation.value === null) {
            return null;
        }

        if (targetLocation.value !== props.options.location) {
            return 'location';
        }

        if (form.target === 'group') {
            return null;
        }

        return selectedNode.value?.cluster === props.options.cluster
            ? 'node'
            : 'cluster';
    });

    const needsHostname = computed(
        () =>
            kind.value === 'cluster' ||
            kind.value === 'location' ||
            (form.target === 'group' && form.placement_group !== null),
    );

    const kindNotes: Record<ServerMoveKind, string> = {
        node: 'To another node of the same cluster: live while the server runs. Its IP addresses and VMID stay.',
        cluster:
            'To another cluster of this location: the VM and its disks are copied, live while the server runs, and the old VM is deleted. Its IP addresses stay; its VMID stays when it is free there. Proxmox calls this experimental.',
        location:
            'To another location: the server is shut down, copied and started there with new IP addresses from that location. Its old addresses and the old VM are deleted. Its hostname stays.',
    };

    // Only a move inside the cluster can leave a disk on shared storage; other moves copy every disk.
    const storageHint = computed(() =>
        kind.value === 'node'
            ? 'A disk on shared storage the node has too stays where it is.'
            : 'Every disk is copied to this storage of the target node.',
    );

    const storageOptions = computed(() => [
        { value: '', label: trans('Automatic') },
        ...(selectedNode.value?.storages ?? []).map((storage) => ({
            value: storage.name,
            label: `${storage.name} (${trans(':size free', { size: formatMib(storage.free_mib) })}${storage.shared ? `, ${trans('shared')}` : ''})`,
        })),
    ]);

    const poolOptions = computed(() => [
        { value: '', label: trans('Automatic') },
        ...props.options.ipv4Pools
            .filter((pool) => pool.location === targetLocation.value)
            .map((pool) => ({
                value: pool.value,
                label: `${pool.label} · ${trans(':count free', { count: String(pool.free) })}`,
            })),
    ]);

    const openDialog = () => {
        form.clearErrors();
        form.reset();
        open.value = true;
    };

    const submit = () => {
        if (
            !open.value ||
            blocked() ||
            form.processing ||
            props.options.refusal !== null ||
            (props.options.routed && !form.routed_confirmed) ||
            (form.target === 'node'
                ? !selectedNode.value || selectedNode.value.refusal !== null
                : !props.options.placementGroups.some(
                      (group) => group.value === form.placement_group,
                  )) ||
            (needsHostname.value &&
                !confirmsHostname(form.confirm_hostname, props.hostname))
        )
            return;
        form.transform((data) => ({
            ...data,
            storage: data.target === 'node' ? data.storage || null : null,
            ipv4_pool:
                kind.value === 'location' ? data.ipv4_pool || null : null,
        })).submit(send(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    // Why a move is not possible, read out with the button.
    const refusalId = `move-refusal-${useId()}`;

    const errors = computed(
        () => form.errors as Record<string, string | undefined>,
    );

    return {
        open,
        form,
        targetOptions,
        nodeOptions,
        groupOptions,
        selectedNode,
        kind,
        needsHostname,
        kindNotes,
        storageHint,
        storageOptions,
        poolOptions,
        openDialog,
        submit,
        refusalId,
        errors,
    };
}
