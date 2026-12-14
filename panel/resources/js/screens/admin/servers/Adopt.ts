import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { adopt } from '@/routes/admin/servers';
import {
    pool as addToPool,
    store as storeAdoption,
} from '@/routes/admin/servers/adopt';
import { NETWORK_MODELS } from '@/types/admin';
import type { NetworkModel, Option } from '@/types/admin';

export type Candidate = {
    vmid: number;
    name: string | null;
    type: string;
    node: string;
    pool: string | null;
    /** A config lock on Proxmox (clone, migrate, backup…). */
    lock?: string | null;
    /** A move into the pool under way, or why it failed. */
    pool_move?: { state: 'pending' | 'failed'; error: string | null } | null;
    status: string | null;
    cpus: number | null;
    memory_bytes: number | null;
    disk_bytes: number | null;
};
export type Props = {
    clusters: (Option & { resource_pool: string | null })[];
    cluster: string | null;
    candidates: Candidate[];
    /** VMs and containers outside the resource pool: listed only. */
    outside: Candidate[];
    error: string | null;
    billingSystems: Option[];
    packages: Option[];
    addresses: Option<number>[];
};

export function useAdopt(props: Readonly<Props>) {
    const selectedCluster = ref<string | null>(props.cluster);
    const pool = computed(
        () =>
            props.clusters.find((c) => c.value === props.cluster)
                ?.resource_pool ?? null,
    );

    // Moving a VM outside the resource pool into it (AddVmToPool).
    const poolCandidate = ref<Candidate | null>(null);
    const poolDialogOpen = ref(false);
    const poolForm = useForm({ cluster: '', vmid: 0 });

    const openPoolMove = (vm: Candidate) => {
        poolCandidate.value = vm;
        poolForm.clearErrors();
        poolDialogOpen.value = true;
    };

    const submitPoolMove = () => {
        if (!poolCandidate.value || !props.cluster) {
            return;
        }

        poolForm.cluster = props.cluster;
        poolForm.vmid = poolCandidate.value.vmid;
        poolForm.submit(addToPool(), {
            preserveScroll: true,
            onSuccess: () => {
                poolDialogOpen.value = false;
            },
        });
    };

    // While a move runs, the lists are read again every 3 s until it is done.
    let pollTimer: ReturnType<typeof setTimeout> | null = null;
    const stopPolling = () => {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    };
    watch(
        () => props.outside,
        (outside) => {
            stopPolling();

            if (outside.some((vm) => vm.pool_move?.state === 'pending')) {
                pollTimer = setTimeout(
                    () =>
                        router.reload({
                            only: ['candidates', 'outside'],
                            // Never cancels an adoption submitted meanwhile.
                            async: true,
                            showProgress: false,
                        }),
                    3000,
                );
            }
        },
        { immediate: true },
    );
    onBeforeUnmount(stopPolling);

    const chooseCluster = (uuid: string | null) => {
        router.visit(adopt({ query: uuid ? { cluster: uuid } : {} }));
    };

    // "" = none: the server belongs to no billing system and has no billing ids.
    const billingSystemOptions = computed(() => [
        { value: '', label: trans('None') },
        ...props.billingSystems,
    ]);

    // "" = no package: the server keeps the VM's own resources.
    const packageOptions = computed(() => [
        { value: '', label: trans('No package (custom)') },
        ...props.packages,
    ]);

    const modelOptions = NETWORK_MODELS.map((model) => ({
        value: model.value,
        label: trans(model.label),
    }));

    const dialogOpen = ref(false);
    const candidate = ref<Candidate | null>(null);
    const addressFilter = ref('');
    const form = useForm({
        cluster: props.cluster,
        vmid: 0,
        billing_system: '' as string | null,
        external_id: '',
        external_client_id: '',
        package: '' as string | null,
        network_model: 'bridged' as NetworkModel | null,
        addresses: [] as number[],
    });

    const filteredAddresses = computed(() =>
        props.addresses
            .filter((address) =>
                address.label.includes(addressFilter.value.trim()),
            )
            .slice(0, 50),
    );

    const openAdopt = (vm: Candidate) => {
        candidate.value = vm;
        form.clearErrors();
        form.cluster = props.cluster;
        form.vmid = vm.vmid;
        form.addresses = [];
        addressFilter.value = '';
        dialogOpen.value = true;
    };

    const toggleAddress = (id: number, value: boolean | 'indeterminate') => {
        form.addresses =
            value === true
                ? [...form.addresses, id]
                : form.addresses.filter((existing) => existing !== id);
    };

    const submit = () => {
        form.submit(storeAdoption(), {
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return {
        selectedCluster,
        pool,
        poolCandidate,
        poolDialogOpen,
        poolForm,
        openPoolMove,
        submitPoolMove,
        chooseCluster,
        billingSystemOptions,
        packageOptions,
        modelOptions,
        dialogOpen,
        candidate,
        addressFilter,
        form,
        filteredAddresses,
        openAdopt,
        toggleAddress,
        submit,
    };
}
