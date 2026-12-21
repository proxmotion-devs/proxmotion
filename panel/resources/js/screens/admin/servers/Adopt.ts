import { fields } from '../infrastructure';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { adopt } from '@/routes/admin/servers';
import { store as storeAdoption } from '@/routes/admin/servers/adopt';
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
    status: string | null;
    cpus: number | null;
    memory_bytes: number | null;
    disk_bytes: number | null;
};
export type Props = {
    clusters: (Option & { resource_pool: string | null })[];
    cluster: string | null;
    /** The resource pool's VMs only: the panel sees nothing outside it. */
    candidates: Candidate[];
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

    const canAdopt = (vm: Candidate) =>
        !!props.cluster &&
        props.candidates.some(
            (item) =>
                item.vmid === vm.vmid && !item.lock && item.type === 'qemu',
        );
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
        if (!canAdopt(vm) || form.processing) return;
        form.reset();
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

    watch(
        () => props.cluster,
        (cluster) => {
            selectedCluster.value = cluster;
            dialogOpen.value = false;
            candidate.value = null;
            form.reset();
        },
        { flush: 'sync' },
    );
    watch(
        () => props.candidates,
        () => {
            if (candidate.value && !canAdopt(candidate.value))
                dialogOpen.value = false;
        },
    );
    const submit = () => {
        if (
            !dialogOpen.value ||
            form.processing ||
            !candidate.value ||
            !canAdopt(candidate.value) ||
            props.cluster !== form.cluster
        )
            return;
        form.submit(storeAdoption(), {
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return {
        selectedCluster,
        pool,
        canAdopt,
        chooseCluster,
        billingSystemOptions,
        packageOptions,
        modelOptions,
        dialogOpen,
        candidate,
        addressFilter,
        form: fields(form, [
            'billing_system',
            'external_id',
            'external_client_id',
            'package',
            'network_model',
            'addresses',
        ]),
        filteredAddresses,
        openAdopt,
        toggleAddress,
        submit,
    };
}
