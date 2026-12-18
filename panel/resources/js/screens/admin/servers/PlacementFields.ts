import { trans } from 'laravel-vue-i18n';
import { type Ref, computed, watch } from 'vue';
import { formatMib } from '@/lib/format';
import type { Option, PlacementNode } from '@/types/admin';
export type PlacementFieldsProps = {
    nodes: PlacementNode[];
    groups: (Option & { location: string })[];
    location: string | null;
    errors: Record<string, string>;
    nodeOnly?: boolean;
};
export function useServerPlacement(
    props: Readonly<PlacementFieldsProps>,
    placement: Ref<'group' | 'node' | null>,
    group: Ref<string | null>,
    node: Ref<string | null>,
    storage: Ref<string>,
) {
    const placements = computed(() => [
        { value: 'group' as const, label: trans('Placement group') },
        { value: 'node' as const, label: trans('Single node') },
    ]);

    // Keep the chosen option while it is offered, else take the first one.
    const keepOffered = (
        model: { value: string | null },
        options: { value: string }[],
    ) => {
        if (!options.some((option) => option.value === model.value)) {
            model.value = options[0]?.value ?? null;
        }
    };

    const groupOptions = computed(() =>
        props.groups
            .filter((candidate) => candidate.location === props.location)
            .map((candidate) => ({
                value: candidate.value,
                label: candidate.label,
            })),
    );

    watch(groupOptions, (options) => keepOffered(group, options), {
        immediate: true,
    });

    // Without a group in the location, start with a single node.
    if (placement.value === 'group' && groupOptions.value.length === 0) {
        placement.value = 'node';
    }

    const nodeOptions = computed(() =>
        props.nodes
            .filter((candidate) => candidate.location === props.location)
            .map((candidate) => ({
                value: candidate.value,
                label: !candidate.online
                    ? trans(':node — offline', { node: candidate.label })
                    : candidate.maintenance
                      ? trans(':node — maintenance', { node: candidate.label })
                      : candidate.label,
            })),
    );

    watch(nodeOptions, (options) => keepOffered(node, options), {
        immediate: true,
    });

    // "" = the storage of the node with the most room among those used for servers.
    const storageOptions = computed(() => [
        { value: '', label: trans('Automatic (most free space)') },
        ...(
            props.nodes.find((candidate) => candidate.value === node.value)
                ?.storages ?? []
        ).map((option) => ({
            value: option.name,
            label: trans(':storage (:type) — :free free', {
                storage: option.name,
                type: option.shared
                    ? `${option.type}, ${trans('shared')}`
                    : option.type,
                free: formatMib(option.free_mib),
            }),
        })),
    ]);

    watch(node, () => {
        if (
            !storageOptions.value.some(
                (option) => option.value === storage.value,
            )
        ) {
            storage.value = '';
        }
    });

    return { placements, groupOptions, nodeOptions, storageOptions };
}
