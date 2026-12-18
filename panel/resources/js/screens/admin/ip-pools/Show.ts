import { fields } from '../infrastructure';
import { router, setLayoutProps, useForm } from '@inertiajs/vue3';

import { computed, ref, watch } from 'vue';
import {
    bulk,
    destroy,
    keepOnly,
    store as storeAddresses,
    update as updateAddress,
} from '@/routes/admin/ip-addresses';
import {
    index,
    show,
    rdnsExport,
    rdnsMarkApplied,
} from '@/routes/admin/ip-pools';
import { NETWORK_MODELS } from '@/types/admin';
import type {
    IpAddress,
    IpPool,
    LocationOption,
    Option,
    Paginated,
} from '@/types/admin';

export type Address = IpAddress & {
    server: {
        uuid: string;
        hostname: string;
        mac_address: string | null;
    } | null;
    ptr: string | null;
    ptr_pending: boolean;
};
export type Props = {
    pool: IpPool;
    counts: { total: number; assigned: number; reserved: number };
    search: string;
    protected: Record<string, string>;
    addresses: Paginated<Address>;
    dnsProviders: Option[];
    rdns: { provider: string | null; record_only: boolean; pending: number };
};

export function useShow(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'IP pools', href: index() },
            { title: props.pool.name, href: show(props.pool.uuid) },
        ],
    });

    const locations = computed<LocationOption[]>(() => [props.pool.location]);
    const editOpen = ref(false);
    const modelLabel =
        NETWORK_MODELS.find((model) => model.value === props.pool.network_model)
            ?.label ?? props.pool.network_model;
    const free = computed(
        () =>
            props.counts.total - props.counts.assigned - props.counts.reserved,
    );

    // Search
    const searchText = ref(props.search);
    const runSearch = () => {
        router.visit(
            show(props.pool.uuid, {
                query: searchText.value ? { search: searchText.value } : {},
            }),
            {
                preserveState: true,
                preserveScroll: true,
            },
        );
    };

    // Selection for bulk actions (current page only)
    const bulkPending = ref(false);
    const selected = ref<number[]>([]);
    watch(
        () => props.addresses.data,
        () => (selected.value = []),
        { flush: 'sync' },
    );
    const allSelected = computed(
        () =>
            props.addresses.data.length > 0 &&
            selected.value.length === props.addresses.data.length,
    );
    const toggleAll = (value: boolean | 'indeterminate') => {
        selected.value =
            value === true
                ? props.addresses.data.map((address) => address.id)
                : [];
    };
    const toggleOne = (id: number, value: boolean | 'indeterminate') => {
        if (
            !props.addresses.data.some((a) => a.id === id) ||
            selected.value.includes(id) === (value === true)
        )
            return;
        selected.value =
            value === true
                ? [...selected.value, id]
                : selected.value.filter((existing) => existing !== id);
    };
    const runBulk = (action: 'delete' | 'reserve' | 'unreserve') => {
        if (bulkPending.value) return;
        const ids = props.addresses.data
            .filter((a) => selected.value.includes(a.id))
            .map((a) => a.id);
        if (!ids.length) return;
        router.visit(bulk(props.pool.uuid), {
            data: { action, ids },
            onStart: () => {
                bulkPending.value = true;
            },
            onFinish: () => {
                bulkPending.value = false;
            },
            preserveScroll: true,
        });
    };

    // Adding addresses
    const addOpen = ref(false);
    const addForm = useForm({ addresses: '' });
    const openAdd = () => {
        addForm.reset();
        addForm.clearErrors();
        addOpen.value = true;
    };
    const submitAdd = () => {
        if (!addOpen.value || addForm.processing) return;
        addForm.submit(storeAddresses(props.pool.uuid), {
            preserveScroll: true,
            onSuccess: () => (addOpen.value = false),
        });
    };

    // Keep only these
    const keepOpen = ref(false);
    const keepForm = useForm({ addresses: '' });
    const openKeep = () => {
        keepForm.reset();
        keepForm.clearErrors();
        keepOpen.value = true;
    };
    const submitKeep = () => {
        if (!keepOpen.value || keepForm.processing) return;
        keepForm.submit(keepOnly(props.pool.uuid), {
            preserveScroll: true,
            onSuccess: () => (keepOpen.value = false),
        });
    };

    // Editing one address
    const editAddressOpen = ref(false);
    const editingAddress = ref<Address | null>(null);
    const addressForm = useForm({
        is_reserved: false,
        mac_address: '',
        notes: '',
    });
    const editAddress = (address: Address) => {
        editingAddress.value = address;
        addressForm.clearErrors();
        addressForm.defaults({
            is_reserved: address.is_reserved,
            mac_address: address.mac_address ?? '',
            notes: address.notes ?? '',
        });
        addressForm.reset();
        editAddressOpen.value = true;
    };
    const submitAddress = () => {
        if (
            !editAddressOpen.value ||
            addressForm.processing ||
            !editingAddress.value ||
            !props.addresses.data.some((a) => a.id === editingAddress.value?.id)
        ) {
            return;
        }

        addressForm.submit(updateAddress(editingAddress.value.id), {
            preserveScroll: true,
            onSuccess: () => (editAddressOpen.value = false),
        });
    };
    function removeAddress(address: Address, finish: () => void) {
        const current = props.addresses.data.find((a) => a.id === address.id);
        if (!current || current.server) {
            finish();
            return;
        }
        router.visit(destroy(current.id), {
            preserveScroll: true,
            onFinish: finish,
        });
    }
    const exportHref = computed(() =>
        props.rdns.record_only ? rdnsExport(props.pool.uuid).url : null,
    );
    function markApplied() {
        if (props.rdns.record_only && props.rdns.pending > 0)
            router.visit(rdnsMarkApplied(props.pool.uuid), {
                preserveScroll: true,
            });
    }
    return {
        removeAddress,
        exportHref,
        markApplied,
        bulkPending,
        locations,
        editOpen,
        modelLabel,
        free,
        searchText,
        runSearch,
        selected,
        allSelected,
        toggleAll,
        toggleOne,
        runBulk,
        addOpen,
        addForm: fields(addForm, ['addresses']),
        openAdd,
        submitAdd,
        keepOpen,
        keepForm: fields(keepForm, ['addresses']),
        openKeep,
        submitKeep,
        editAddressOpen,
        editingAddress,
        addressForm: fields(addressForm, [
            'is_reserved',
            'mac_address',
            'notes',
        ]),
        editAddress,
        submitAddress,
    };
}
