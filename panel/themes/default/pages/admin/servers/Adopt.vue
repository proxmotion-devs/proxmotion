<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatBytes } from '@/lib/format';
import { adopt, index } from '@/routes/admin/servers';
import {
    pool as addToPool,
    store as storeAdoption,
} from '@/routes/admin/servers/adopt';
import { NETWORK_MODELS } from '@/types/admin';
import type { NetworkModel, Option } from '@/types/admin';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: 'Adopt existing VM', href: adopt() },
        ],
    },
});

type Candidate = {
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

const props = defineProps<{
    clusters: (Option & { resource_pool: string | null })[];
    cluster: string | null;
    candidates: Candidate[];
    /** VMs and containers outside the resource pool: listed only. */
    outside: Candidate[];
    error: string | null;
    billingSystems: Option[];
    packages: Option[];
    addresses: Option<number>[];
}>();

const selectedCluster = ref<string | null>(props.cluster);
const pool = computed(
    () =>
        props.clusters.find((c) => c.value === props.cluster)?.resource_pool ??
        null,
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
        .filter((address) => address.label.includes(addressFilter.value.trim()))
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
</script>

<template>
    <Head title="Adopt existing VM" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Adopt existing VM"
            description="Let the panel manage a VM that already runs on Proxmox. Nothing is changed on Proxmox: the VM is not restarted or reconfigured."
        />

        <div class="max-w-sm">
            <FormField label="Cluster" for="cluster">
                <NativeSelect
                    id="cluster"
                    v-model="selectedCluster"
                    :options="clusters"
                    placeholder="Choose a cluster"
                    @update:model-value="chooseCluster"
                />
            </FormField>
        </div>

        <p v-if="pool" class="text-sm text-muted-foreground">
            {{
                $t(
                    'Only VMs in the resource pool ":pool" are shown. Move a VM into this pool on Proxmox to adopt it.',
                    { pool },
                )
            }}
        </p>

        <Notice tone="danger" v-if="error">
            {{ error }}
        </Notice>

        <div v-if="cluster && !error" class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">VMID</th>
                        <th class="px-4 py-3 font-medium">{{ $t('Name') }}</th>
                        <th class="px-4 py-3 font-medium">{{ $t('Node') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Resources') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Status') }}
                        </th>
                        <th class="px-4 py-3">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="vm in candidates"
                        :key="vm.vmid"
                        class="border-t"
                    >
                        <td class="px-4 py-3 font-mono">{{ vm.vmid }}</td>
                        <td class="px-4 py-3">{{ vm.name ?? '—' }}</td>
                        <td class="px-4 py-3 font-mono text-xs">
                            {{ vm.node }}
                        </td>
                        <td class="px-4 py-3 text-xs">
                            {{ vm.cpus ?? '?' }} vCPU ·
                            {{ formatBytes(vm.memory_bytes) }} ·
                            {{ formatBytes(vm.disk_bytes) }}
                        </td>
                        <td class="px-4 py-3">
                            {{ vm.status ?? '—' }}
                            <StatusBadge
                                v-if="vm.lock"
                                tone="warning"
                                :label="$t('Locked (:lock)', { lock: vm.lock })"
                                :data-test="`vm-lock-${vm.vmid}`"
                            />
                        </td>
                        <td class="px-4 py-3 text-right">
                            <Button
                                size="sm"
                                variant="outline"
                                :disabled="!!vm.lock"
                                :title="
                                    vm.lock
                                        ? $t(
                                              'Proxmox has locked this VM, e.g. during an unfinished clone. Unlock it on the node (qm unlock) if nothing is running.',
                                          )
                                        : undefined
                                "
                                @click="openAdopt(vm)"
                                >{{ $t('Adopt') }}</Button
                            >
                        </td>
                    </tr>
                    <tr v-if="candidates.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ $t('No unmanaged VMs found.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section
            v-if="cluster && !error && pool && outside.length > 0"
            class="flex flex-col gap-3"
            data-test="outside-pool"
        >
            <Heading
                variant="small"
                title="Outside the resource pool"
                :description="
                    $t(
                        'The panel cannot adopt these until they are in the pool :pool. Add a VM with *Add to pool*, or in Proxmox (Datacenter → Pools); it is listed above after that.',
                        { pool: pool ?? '' },
                    )
                "
            />
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 font-medium">VMID</th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Name') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Type') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Node') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Pool') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Resources') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Status') }}
                            </th>
                            <th class="px-4 py-3">
                                <span class="sr-only">{{ $t('Actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="vm in outside"
                            :key="vm.vmid"
                            class="border-t text-muted-foreground"
                        >
                            <td class="px-4 py-3 font-mono">{{ vm.vmid }}</td>
                            <td class="px-4 py-3">{{ vm.name ?? '—' }}</td>
                            <td class="px-4 py-3 text-xs">
                                {{ vm.type === 'lxc' ? 'LXC' : 'VM' }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">
                                {{ vm.node }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">
                                {{ vm.pool ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ vm.cpus ?? '?' }} vCPU ·
                                {{ formatBytes(vm.memory_bytes) }} ·
                                {{ formatBytes(vm.disk_bytes) }}
                            </td>
                            <td class="px-4 py-3">
                                {{ vm.status ?? '—' }}
                                <StatusBadge
                                    v-if="vm.lock"
                                    tone="warning"
                                    :label="
                                        $t('Locked (:lock)', { lock: vm.lock })
                                    "
                                />
                            </td>
                            <td class="px-4 py-3 text-right">
                                <span
                                    v-if="vm.pool_move?.state === 'pending'"
                                    class="text-xs"
                                    :data-test="`pool-move-pending-${vm.vmid}`"
                                    >{{ $t('Adding to the pool…') }}</span
                                >
                                <Button
                                    v-else-if="vm.type === 'qemu'"
                                    size="sm"
                                    variant="outline"
                                    :data-test="`pool-move-${vm.vmid}`"
                                    @click="openPoolMove(vm)"
                                    >{{ $t('Add to pool') }}</Button
                                >
                                <p
                                    v-if="vm.pool_move?.state === 'failed'"
                                    class="mt-1 max-w-72 text-left text-xs text-status-danger-text"
                                    :data-test="`pool-move-error-${vm.vmid}`"
                                >
                                    {{
                                        $t(
                                            "Proxmox refused: :error The panel's token needs VM.Allocate on the VM; otherwise add it to the pool in Proxmox.",
                                            { error: vm.pool_move.error ?? '' },
                                        )
                                    }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <FormDialog
        v-model:open="poolDialogOpen"
        :title="
            poolCandidate
                ? `VM ${poolCandidate.vmid} · ${poolCandidate.name ?? ''}`
                : 'Add to pool'
        "
        submit-label="Add to pool"
        :processing="poolForm.processing"
        @submit="submitPoolMove"
    >
        <p class="text-sm">
            {{
                $t(
                    'The VM is added to the resource pool :pool on Proxmox. Nothing else changes: it keeps running, and it is not managed until you adopt it.',
                    { pool: pool ?? '' },
                )
            }}
        </p>
        <p v-if="poolForm.errors.vmid" class="text-sm text-status-danger-text">
            {{ poolForm.errors.vmid }}
        </p>
    </FormDialog>

    <FormDialog
        v-model:open="dialogOpen"
        :title="
            candidate
                ? `VM ${candidate.vmid} · ${candidate.name ?? ''}`
                : 'Adopt'
        "
        submit-label="Adopt"
        :processing="form.processing"
        @submit="submit"
    >
        <p v-if="form.errors.vmid" class="text-sm text-status-danger-text">
            {{ form.errors.vmid }}
        </p>
        <FormField
            label="Billing system"
            for="adopt_billing_system"
            :error="form.errors.billing_system"
            hint="Needed for billing IDs. Only this billing system's API tokens can manage the server."
        >
            <NativeSelect
                id="adopt_billing_system"
                v-model="form.billing_system"
                :options="billingSystemOptions"
            />
        </FormField>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Billing service ID"
                for="adopt_external_id"
                :error="form.errors.external_id"
            >
                <Input
                    id="adopt_external_id"
                    v-model="form.external_id"
                    autocomplete="off"
                />
            </FormField>
            <FormField
                label="Billing client ID"
                for="adopt_external_client_id"
                :error="form.errors.external_client_id"
            >
                <Input
                    id="adopt_external_client_id"
                    v-model="form.external_client_id"
                    autocomplete="off"
                />
            </FormField>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Package"
                for="adopt_package"
                :error="form.errors.package"
            >
                <NativeSelect
                    id="adopt_package"
                    v-model="form.package"
                    :options="packageOptions"
                />
            </FormField>
            <FormField
                label="Network model"
                for="adopt_model"
                :error="form.errors.network_model"
            >
                <NativeSelect
                    id="adopt_model"
                    v-model="form.network_model"
                    :options="modelOptions"
                />
            </FormField>
        </div>
        <div class="grid gap-2">
            <Label>{{ $t('IP addresses the VM already uses') }}</Label>
            <Input
                v-model="addressFilter"
                class="font-mono"
                :placeholder="$t('Filter')"
            />
            <div class="max-h-48 overflow-y-auto rounded-md border p-2">
                <Label
                    v-for="address in filteredAddresses"
                    :key="address.value"
                    class="flex items-center gap-2 py-1 font-mono text-xs font-normal"
                >
                    <Checkbox
                        :model-value="form.addresses.includes(address.value)"
                        @update:model-value="
                            (value) => toggleAddress(address.value, value)
                        "
                    />
                    {{ address.label }}
                </Label>
                <p
                    v-if="filteredAddresses.length === 0"
                    class="text-xs text-muted-foreground"
                >
                    {{ $t('No free addresses in this location.') }}
                </p>
            </div>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(':count selected', {
                        count: String(form.addresses.length),
                    })
                }}
            </p>
        </div>
    </FormDialog>
</template>
