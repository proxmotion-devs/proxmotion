<script setup lang="ts">
import {
    screenLinks,
    useFormatters,
    useServerAdoption,
    type ServerAdoptionProps as Props,
} from '@proxmotion/theme-sdk';
import { Head } from '@inertiajs/vue3';
import FormDialog from '@/components/admin/FormDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import FormField from '@/components/admin/FormField.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Adopt existing VM', href: screenLinks.adopt() },
        ],
    },
});

const props = defineProps<Props>();
const {
    selectedCluster,
    pool,
    chooseCluster,
    billingSystemOptions,
    packageOptions,
    modelOptions,
    dialogOpen,
    candidate,
    addressFilter,
    form,
    osTemplateOptions,
    filteredAddresses,
    selectedAddresses,
    makePrimary,
    openAdopt,
    toggleAddress,
    submit,
} = useServerAdoption(props);
const { formatBytes } = useFormatters();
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
    </div>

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
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Operating system"
                for="adopt_os_template"
                :error="form.errors.os_template"
                hint="The OS template closest to what the VM runs. Scripts, apps and password resets follow it; nothing is installed."
            >
                <NativeSelect
                    id="adopt_os_template"
                    v-model="form.os_template"
                    :options="osTemplateOptions"
                />
            </FormField>
            <FormField
                label="Current password"
                for="adopt_root_password"
                :error="form.errors.root_password"
                hint="Optional: the root or Administrator password the VM has today. Stored encrypted; it is not checked or changed."
            >
                <PasswordInput
                    id="adopt_root_password"
                    v-model="form.root_password"
                    autocomplete="new-password"
                />
            </FormField>
        </div>
        <div class="grid gap-2">
            <Label>{{ $t('IP addresses the VM already uses') }}</Label>
            <ul
                v-if="selectedAddresses.length > 0"
                class="grid gap-1 rounded-md border p-2"
                data-test="adopt-selected-addresses"
            >
                <li
                    v-for="address in selectedAddresses"
                    :key="address.value"
                    class="flex flex-wrap items-center gap-2 text-xs"
                >
                    <span class="font-mono">{{ address.label }}</span>
                    <StatusBadge
                        v-if="address.primary"
                        tone="success"
                        label="Primary"
                    />
                    <Button
                        v-else
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="makePrimary(address.value)"
                        >{{ $t('Make primary') }}</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        class="ml-auto"
                        @click="toggleAddress(address.value, false)"
                        >{{ $t('Remove') }}</Button
                    >
                </li>
            </ul>
            <Input
                v-model="addressFilter"
                class="font-mono"
                :placeholder="$t('Search by address or pool')"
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
                    <span
                        v-if="address.pool"
                        class="ml-auto font-sans text-muted-foreground"
                        >{{ address.pool }}</span
                    >
                </Label>
                <p
                    v-if="filteredAddresses.length === 0"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        $t(
                            'No free addresses for this network model in this location.',
                        )
                    }}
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
