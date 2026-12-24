import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { create, store } from '@/routes/admin/bulk-operations';
import { fields } from '../infrastructure';
import { bulkTitle } from './labels';
import type { BulkAction, BulkKind } from './labels';

export type PlannedServer = {
    uuid: string;
    hostname: string;
    vmid: number;
    power: string | null;
    cpu_cores: number;
    memory_mib: number;
    disk_mib: number;
    node: string;
    storage: string | null;
    /** Why it cannot be done now; null when it can. */
    refusal: string | null;
    target: string | null;
    target_storage: string | null;
    copies_disk: boolean;
    keeps_vmid: boolean;
};

export type Props = {
    requestUuid: string;
    spec: {
        kind: BulkKind;
        action: BulkAction | null;
        target: string | null;
        storage: string | null;
        node: string | null;
        source_storage: string | null;
        routed_confirmed: boolean;
    };
    source: {
        node: string;
        storage: string | null;
        is_maintenance: boolean;
        total: number;
    } | null;
    actions: BulkAction[];
    plan: PlannedServer[];
    targets: {
        value: string;
        label: string;
        cluster: string;
        online: boolean;
        maintenance: boolean;
    }[];
    storages: { name: string; type: string; shared: boolean }[];
    maxConcurrency: number;
    maxServers: number;
};

export function useCreate(props: Readonly<Props>) {
    const title = computed(() =>
        bulkTitle({
            ...props.spec,
            source_node: props.source?.node,
            source_storage: props.spec.source_storage,
        }),
    );
    const possible = computed(() =>
        props.plan.filter((server) => server.refusal === null),
    );
    const refused = computed(() =>
        props.plan.filter((server) => server.refusal !== null),
    );
    const phrase = computed(() => trans('I CONFIRM'));
    const needsPhrase = computed(() => props.spec.action !== 'start');

    const form = useForm({
        servers: possible.value.map((server) => server.uuid),
        // Copies are heavy on disks and networks, power actions are not.
        concurrency: { power: 5, move: 2, move_disk: 1 }[props.spec.kind],
        maintenance: true,
        confirmation: '',
    });

    // Another destination plans again: tick what it allows, less what was unticked.
    watch(
        () => props.plan,
        (now, before) => {
            const left = new Set(
                before
                    .filter(
                        (server) =>
                            server.refusal === null &&
                            !form.servers.includes(server.uuid),
                    )
                    .map((server) => server.uuid),
            );
            form.servers = now
                .filter(
                    (server) =>
                        server.refusal === null && !left.has(server.uuid),
                )
                .map((server) => server.uuid);
            form.confirmation = '';
        },
    );

    const planning = ref(false);
    function plan(change: Partial<Props['spec']>) {
        const spec = { ...props.spec, ...change };
        router.visit(
            create({
                query: {
                    kind: spec.kind,
                    ...(spec.action ? { action: spec.action } : {}),
                    ...(spec.target ? { target: spec.target } : {}),
                    ...(spec.storage ? { storage: spec.storage } : {}),
                    ...(spec.routed_confirmed ? { routed_confirmed: 1 } : {}),
                    ...(spec.node
                        ? {
                              node: spec.node,
                              ...(spec.source_storage
                                  ? { source_storage: spec.source_storage }
                                  : {}),
                          }
                        : {
                              servers: props.plan
                                  .map((server) => server.uuid)
                                  .join(','),
                          }),
                },
            }),
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => (planning.value = true),
                onFinish: () => (planning.value = false),
            },
        );
    }

    const target = computed({
        get: () => props.spec.target ?? '',
        // A storage belongs to its node.
        set: (value: string) => plan({ target: value || null, storage: null }),
    });
    const storage = computed({
        get: () => props.spec.storage ?? '',
        set: (value: string) => plan({ storage: value || null }),
    });
    const routedConfirmed = computed({
        get: () => props.spec.routed_confirmed,
        set: (value: boolean) => plan({ routed_confirmed: value }),
    });
    const targetOptions = computed(() => [
        { value: '', label: trans('Choose automatically') },
        ...props.targets.map((node) => ({
            value: node.value,
            label: !node.online
                ? `${node.label} (${trans('offline')})`
                : node.maintenance
                  ? `${node.label} (${trans('maintenance')})`
                  : node.label,
            disabled: !node.online,
            group: node.cluster,
        })),
    ]);
    const storageOptions = computed(() => [
        { value: '', label: trans('Choose automatically') },
        ...props.storages.map((item) => ({
            value: item.name,
            label: `${item.name} (${item.type}${item.shared ? `, ${trans('shared')}` : ''})`,
        })),
    ]);

    const chosen = computed(() =>
        possible.value.filter((server) => form.servers.includes(server.uuid)),
    );
    /** What the chosen servers bring to each node, to compare before starting. */
    const destinations = computed(() => {
        const rows = new Map<
            string,
            {
                node: string;
                servers: number;
                memory_mib: number;
                disk_mib: number;
            }
        >();
        for (const server of chosen.value) {
            if (server.target === null) continue;
            const row = rows.get(server.target) ?? {
                node: server.target,
                servers: 0,
                memory_mib: 0,
                disk_mib: 0,
            };
            row.servers++;
            row.memory_mib += server.memory_mib;
            row.disk_mib += server.copies_disk ? server.disk_mib : 0;
            rows.set(server.target, row);
        }
        return [...rows.values()];
    });

    const toggle = (uuid: string, on: boolean) => {
        form.servers = on
            ? [...new Set([...form.servers, uuid])]
            : form.servers.filter((server) => server !== uuid);
    };

    const canSubmit = computed(
        () =>
            !form.processing &&
            !planning.value &&
            chosen.value.length > 0 &&
            (!needsPhrase.value || form.confirmation.trim() === phrase.value),
    );
    const submit = () => {
        if (!canSubmit.value) return;
        form.transform((data) => ({
            ...props.spec,
            ...data,
            servers: chosen.value.map((server) => server.uuid),
            request_uuid: props.requestUuid,
            maintenance:
                props.spec.kind === 'move' &&
                props.source !== null &&
                data.maintenance,
        })).submit(store(), { preserveScroll: true });
    };

    return {
        title,
        form: fields(form, [
            'servers',
            'concurrency',
            'maintenance',
            'confirmation',
        ]),
        possible,
        refused,
        chosen,
        destinations,
        phrase,
        needsPhrase,
        planning,
        target,
        storage,
        routedConfirmed,
        targetOptions,
        storageOptions,
        toggle,
        canSubmit,
        submit,
    };
}
