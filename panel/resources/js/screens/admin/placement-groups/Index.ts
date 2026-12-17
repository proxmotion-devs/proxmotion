import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { store, update } from '@/routes/admin/placement-groups';
import type { Option, PlacementGroup } from '@/types/admin';

export type GroupNode = {
    id: number;
    name: string;
    cluster: string;
    location: string;
    maintenance: boolean;
    storages: {
        id: number;
        name: string;
        type: string;
        use_for_servers: boolean;
        free_mib: number;
    }[];
};
export type Props = {
    groups: PlacementGroup[];
    locations: Option[];
    nodes: GroupNode[];
};

export function useIndex(props: Readonly<Props>) {
    const dialogOpen = ref(false);
    const editing = ref<PlacementGroup | null>(null);

    const form = useForm({
        name: '',
        description: '',
        location: props.locations[0]?.value ?? null,
        node_ids: [] as number[],
        storage_ids: [] as number[],
    });

    const locationNodes = computed(() =>
        props.nodes.filter((node) => node.location === form.location),
    );

    const chosenNodes = computed(() =>
        locationNodes.value.filter((node) => form.node_ids.includes(node.id)),
    );

    // Nodes and storages of another location (or of nodes no longer chosen) are dropped.
    watch(
        () => [form.location, form.node_ids, props.nodes],
        () => {
            const nodeIds = locationNodes.value.map((node) => node.id);
            const nodes = form.node_ids.filter((id) => nodeIds.includes(id));

            if (nodes.length !== form.node_ids.length) {
                form.node_ids = nodes;
            }

            const storageIds = chosenNodes.value.flatMap((node) =>
                node.storages.map((storage) => storage.id),
            );
            const storages = form.storage_ids.filter((id) =>
                storageIds.includes(id),
            );

            if (storages.length !== form.storage_ids.length) {
                form.storage_ids = storages;
            }
        },
    );

    const toggled = (
        ids: number[],
        id: number,
        value: boolean | 'indeterminate',
    ) =>
        value === true
            ? [...ids, id]
            : ids.filter((existing) => existing !== id);

    const nodeNames = (group: PlacementGroup) =>
        props.nodes
            .filter((node) => group.node_ids.includes(node.id))
            .map((node) => node.name)
            .join(', ');

    const storageNames = (group: PlacementGroup) =>
        group.storage_ids.length === 0
            ? trans('Storages marked “Use for servers”')
            : props.nodes
                  .flatMap((node) =>
                      node.storages
                          .filter((storage) =>
                              group.storage_ids.includes(storage.id),
                          )
                          .map((storage) => `${node.name}/${storage.name}`),
                  )
                  .join(', ');

    const openForm = (group: PlacementGroup | null) => {
        editing.value = group;
        form.clearErrors();
        form.defaults({
            name: group?.name ?? '',
            description: group?.description ?? '',
            location: group?.location.uuid ?? props.locations[0]?.value ?? null,
            node_ids: [...(group?.node_ids ?? [])],
            storage_ids: [...(group?.storage_ids ?? [])],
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
    return {
        dialogOpen,
        editing,
        form: fields(form, [
            'name',
            'description',
            'location',
            'node_ids',
            'storage_ids',
        ]),
        locationNodes,
        chosenNodes,
        toggled,
        nodeNames,
        storageNames,
        openForm,
        submit,
    };
}
