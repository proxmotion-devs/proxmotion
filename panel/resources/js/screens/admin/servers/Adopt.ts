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
    /** Free addresses of the pools of the cluster's location. */
    addresses: (Option<number> & {
        pool?: string;
        network_model?: NetworkModel;
    })[];
    osTemplates?: (Option & {
        active: boolean;
        platform: 'linux' | 'windows';
    })[];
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

    // "" = not said: the panel only knows Windows or not, from the VM's OS type.
    const osTemplateOptions = computed(() => [
        { value: '', label: trans('Not in the list') },
        ...(props.osTemplates ?? []).map((template) => ({
            value: template.value,
            label: template.active
                ? template.label
                : trans(':name (inactive)', { name: template.label }),
        })),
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
        os_template: '' as string | null,
        root_password: '',
    });

    // Only addresses of the chosen network model's pools can be given to the VM.
    const usableAddresses = computed(() =>
        props.addresses.filter(
            (address) =>
                !address.network_model ||
                address.network_model === form.network_model,
        ),
    );

    const filteredAddresses = computed(() =>
        usableAddresses.value
            .filter(
                (address) =>
                    address.label.includes(addressFilter.value.trim()) ||
                    (address.pool ?? '')
                        .toLowerCase()
                        .includes(addressFilter.value.trim().toLowerCase()),
            )
            .slice(0, 50),
    );

    // In the order they were chosen: the first of each IP version is the primary one.
    const selectedAddresses = computed(() => {
        const seen = new Set<boolean>();
        return form.addresses.flatMap((id) => {
            const address = props.addresses.find((item) => item.value === id);
            if (!address) return [];
            const v6 = address.label.includes(':');
            const primary = !seen.has(v6);
            seen.add(v6);
            return [{ ...address, primary }];
        });
    });
    const makePrimary = (id: number) => {
        if (!form.addresses.includes(id)) return;
        form.addresses = [id, ...form.addresses.filter((item) => item !== id)];
    };
    watch(
        () => form.network_model,
        () => {
            const usable = new Set(
                usableAddresses.value.map((address) => address.value),
            );
            if (form.addresses.some((id) => !usable.has(id)))
                form.addresses = form.addresses.filter((id) => usable.has(id));
        },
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
                ? [...form.addresses.filter((item) => item !== id), id]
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
    // A typed password never outlives its dialog.
    watch(
        dialogOpen,
        (open) => {
            if (!open) form.root_password = '';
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
            'os_template',
            'root_password',
        ]),
        osTemplateOptions,
        filteredAddresses,
        selectedAddresses,
        makePrimary,
        openAdopt,
        toggleAddress,
        submit,
    };
}
