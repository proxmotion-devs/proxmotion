import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { computed, onScopeDispose, watch, type Ref } from 'vue';
import { store, update } from '@/routes/admin/clusters';
import type { Cluster, LocationOption } from '@/types/admin';

export type ClusterEditorProps = {
    cluster: Cluster | null;
    locations: LocationOption[];
};
export function useClusterEditor(
    props: Readonly<ClusterEditorProps>,
    open: Ref<boolean>,
) {
    const form = useForm({
        location: null as string | null,
        name: '',
        hosts: '',
        port: 8006,
        token_id: '',
        token_secret: '',
        verify_tls: true,
        resource_pool: 'proxmotion',
        is_active: true,
    });

    onScopeDispose(() => {
        form.token_secret = '';
    });

    const locationOptions = computed(() =>
        props.locations.map((location) => ({
            value: location.uuid,
            label: location.name,
        })),
    );

    watch(
        [open, () => props.cluster?.uuid],
        ([isOpen]) => {
            if (!isOpen) {
                form.token_secret = '';
                return;
            }

            const cluster = props.cluster;

            form.clearErrors();
            form.defaults({
                location:
                    cluster?.location.uuid ?? props.locations[0]?.uuid ?? null,
                name: cluster?.name ?? '',
                hosts: cluster?.hosts.join('\n') ?? '',
                port: cluster?.port ?? 8006,
                token_id: cluster?.token_id ?? '',
                token_secret: '',
                verify_tls: cluster?.verify_tls ?? true,
                resource_pool: cluster
                    ? (cluster.resource_pool ?? '')
                    : 'proxmotion',
                is_active: cluster?.is_active ?? true,
            });
            form.reset();
        },
        { immediate: true, flush: 'sync' },
    );

    const hostErrors = computed(() =>
        Object.entries(form.errors)
            .filter(([key]) => key === 'hosts' || key.startsWith('hosts.'))
            .map(([, message]) => message)
            .join(' '),
    );

    const submit = () => {
        if (!open.value || form.processing) return;
        form.transform((data) => ({
            ...data,
            hosts: data.hosts
                .split(/[\s,]+/)
                .map((host) => host.trim())
                .filter(Boolean),
        })).submit(props.cluster ? update(props.cluster.uuid) : store(), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    return {
        form: fields(form, [
            'location',
            'name',
            'hosts',
            'port',
            'token_id',
            'token_secret',
            'verify_tls',
            'resource_pool',
            'is_active',
        ]),
        locationOptions,
        hostErrors,
        submit,
    };
}
