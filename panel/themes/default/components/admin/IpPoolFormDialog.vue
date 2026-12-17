<script setup lang="ts">
import FormDialog from '@/components/admin/FormDialog.vue';
import AddressesField from '@/components/admin/AddressesField.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useIpPoolEditor, type IpPoolEditorProps } from '@proxmotion/theme-sdk';
const props = defineProps<IpPoolEditorProps>();
const open = defineModel<boolean>('open', { required: true });
const {
    form,
    locationOptions,
    modelOptions,
    versionOptions,
    addModeOptions,
    nameserverErrors,
    submit,
} = useIpPoolEditor(props, open);
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="pool ? 'Edit IP pool' : 'Add IP pool'"
        :description="
            pool
                ? 'Network, IP version and location cannot be changed after creation.'
                : 'The network is the subnet your addresses belong to. Only add the addresses that are yours.'
        "
        :processing="form.processing"
        @submit="submit"
    >
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Location"
                for="location"
                :error="form.errors.location"
            >
                <NativeSelect
                    id="location"
                    v-model="form.location"
                    :options="locationOptions"
                    :disabled="!!pool"
                    placeholder="Choose a location"
                />
            </FormField>
            <FormField label="Name" for="name" :error="form.errors.name">
                <Input
                    id="name"
                    v-model="form.name"
                    required
                    placeholder="fra1-public-v4"
                />
            </FormField>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="IP version"
                for="version"
                :error="form.errors.version"
            >
                <NativeSelect
                    id="version"
                    v-model="form.version"
                    :options="versionOptions"
                    :disabled="!!pool"
                />
            </FormField>
            <FormField
                label="Network model"
                for="network_model"
                :error="form.errors.network_model"
            >
                <NativeSelect
                    id="network_model"
                    v-model="form.network_model"
                    :options="modelOptions"
                />
            </FormField>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Network (CIDR)"
                for="network"
                :error="form.errors.network"
            >
                <Input
                    id="network"
                    v-model="form.network"
                    :disabled="!!pool"
                    required
                    class="font-mono"
                    :placeholder="
                        form.version === 4
                            ? '203.0.113.0/24'
                            : '2001:db8:100::/48'
                    "
                />
            </FormField>
            <FormField
                label="Gateway"
                for="gateway"
                :error="form.errors.gateway"
                :hint="
                    form.network_model === 'routed'
                        ? 'For routed IPs this is usually the host\'s gateway, outside the routed block.'
                        : undefined
                "
            >
                <Input
                    id="gateway"
                    v-model="form.gateway"
                    class="font-mono"
                    :placeholder="
                        form.version === 4 ? '203.0.113.1' : '2001:db8:100::1'
                    "
                />
            </FormField>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Bridge"
                for="bridge"
                :error="form.errors.bridge"
                hint="Bridge on the nodes that servers are attached to."
            >
                <Input
                    id="bridge"
                    v-model="form.bridge"
                    required
                    class="font-mono"
                />
            </FormField>
            <FormField
                label="VLAN tag"
                for="vlan_tag"
                :error="form.errors.vlan_tag"
                hint="Optional."
            >
                <Input
                    id="vlan_tag"
                    v-model.number="form.vlan_tag"
                    type="number"
                    min="1"
                    max="4094"
                />
            </FormField>
        </div>
        <FormField
            label="Nameservers"
            for="nameservers"
            :error="nameserverErrors"
            hint="Up to four, one per line."
        >
            <textarea
                id="nameservers"
                v-model="form.nameservers"
                rows="2"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
            />
        </FormField>
        <Label class="flex items-center gap-3 font-normal">
            <Checkbox v-model="form.is_active" />
            {{ $t('Active (used for new servers)') }}
        </Label>
        <div class="flex flex-col gap-1">
            <Label class="flex items-center gap-3 font-normal">
                <Checkbox v-model="form.isolate_guests" />
                {{ $t('Isolate servers from each other') }}
            </Label>
            <p class="pl-7 text-xs text-muted-foreground">
                {{
                    $t(
                        'Servers with addresses of this pool cannot reach each other in it; the gateway stays reachable. Existing servers change when you enable anti-spoofing on them.',
                    )
                }}
            </p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Reverse DNS provider"
                for="dns_provider"
                :error="form.errors.dns_provider"
                hint="Empty: PTRs are kept in the panel for export."
            >
                <NativeSelect
                    id="dns_provider"
                    v-model="form.dns_provider"
                    :options="[
                        { value: '', label: $t('Record only') },
                        ...dnsProviders,
                    ]"
                />
            </FormField>
            <FormField
                label="Reverse zone"
                for="reverse_zone"
                :error="form.errors.reverse_zone"
                hint="Required with a provider."
            >
                <Input
                    id="reverse_zone"
                    v-model="form.reverse_zone"
                    class="font-mono"
                    :placeholder="
                        form.version === 4
                            ? '113.0.203.in-addr.arpa'
                            : '0.0.1.0.8.b.d.0.1.0.0.2.ip6.arpa'
                    "
                />
            </FormField>
        </div>
        <Label class="flex items-center gap-3 font-normal">
            <Checkbox v-model="form.rdns_require_forward" />
            {{
                $t(
                    'Only allow names that resolve to the address (forward-confirmed)',
                )
            }}
        </Label>

        <template v-if="!pool">
            <FormField
                label="Which addresses should be added?"
                for="add_mode"
                :error="form.errors.add_mode"
            >
                <NativeSelect
                    id="add_mode"
                    v-model="form.add_mode"
                    :options="addModeOptions"
                />
            </FormField>
            <p
                v-if="form.add_mode === 'network'"
                class="text-xs text-status-warning-text"
            >
                {{
                    $t(
                        'Only choose this when the whole block is yours. Shared data-centre subnets contain other customers’ addresses.',
                    )
                }}
            </p>
            <AddressesField
                v-if="form.add_mode === 'list'"
                v-model="form.addresses"
                :error="form.errors.addresses"
                :ipv6="form.version === 6"
            />
        </template>
    </FormDialog>
</template>
