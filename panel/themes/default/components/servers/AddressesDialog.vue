<script setup lang="ts">
import { ListPlus, Network, X } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    useServerAddresses,
    type ServerAddressesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerAddressesProps>();
const {
    open,
    removed,
    primary,
    rows,
    form,
    currentPrimary,
    versionOptions,
    poolOptions,
    freeAddresses,
    primaryOptions,
    versionsShown,
    missingPrimary,
    toggleRemove,
    addRow,
    removeRow,
    setVersion,
    openDialog,
    changed,
    exhausted,
    canAdd,
    preview,
    submit,
    errors,
    rowError,
} = useServerAddresses(props);
defineExpose({ openDialog });
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled || (addresses.length === 0 && !canAdd)"
        @click="openDialog()"
    >
        <Network class="h-4 w-4" />
        {{
            addresses.length === 0
                ? $t('Add an IP address')
                : $t('Edit IP addresses')
        }}
    </Button>

    <FormDialog
        v-model:open="open"
        title="Edit IP addresses"
        description="Each bridge and VLAN uses its own network card, up to four. Changes use network hotplug when available; pending changes need a restart."
        submit-label="Update"
        :processing="form.processing"
        @submit="submit"
    >
        <Notice v-if="firewallNote" tone="warning">
            {{ firewallNote }}
        </Notice>
        <div
            v-if="addresses.length > 0"
            class="grid gap-2"
            data-test="current-addresses"
        >
            <p class="text-sm font-medium">{{ $t('Current addresses') }}</p>
            <ul class="flex flex-col gap-1">
                <li
                    v-for="address in addresses"
                    :key="address.address"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm"
                    :class="{
                        'opacity-60': removed.includes(address.address),
                    }"
                >
                    <span class="flex items-center gap-2">
                        <span
                            class="font-mono"
                            :class="{
                                'line-through': removed.includes(
                                    address.address,
                                ),
                            }"
                            >{{ address.address }}</span
                        >
                        <span class="text-xs text-muted-foreground">{{
                            address.pool.name
                        }}</span>
                        <Badge
                            v-if="typeof address.card === 'number'"
                            variant="outline"
                            class="font-mono"
                            :title="$t('Network card')"
                            :data-test="`card-${address.address}`"
                            >net{{ address.card }}</Badge
                        >
                    </span>
                    <label class="flex items-center gap-2 text-xs">
                        <input
                            type="checkbox"
                            class="h-4 w-4 accent-destructive"
                            :checked="removed.includes(address.address)"
                            :data-test="`remove-${address.address}`"
                            @change="toggleRemove(address.address)"
                        />
                        {{ $t('Remove') }}
                    </label>
                </li>
            </ul>
        </div>

        <div class="grid gap-2">
            <div class="flex items-center justify-between gap-2">
                <p class="text-sm font-medium">{{ $t('Add addresses') }}</p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="!canAdd"
                    data-test="add-row"
                    @click="addRow()"
                >
                    <ListPlus class="h-4 w-4" />
                    {{ $t('Add address') }}
                </Button>
            </div>
            <p v-if="pools.length === 0" class="text-sm text-muted-foreground">
                {{ $t('No active pool of this location and network model.') }}
            </p>
            <p
                v-if="exhausted.length > 0"
                class="text-sm text-muted-foreground"
                data-test="exhausted-pools"
            >
                {{
                    $t('No free address left in: :pools', {
                        pools: exhausted.map((pool) => pool.label).join(', '),
                    })
                }}
            </p>
            <details
                v-if="refused?.length"
                class="text-sm text-muted-foreground"
                data-test="refused-pools"
            >
                <summary class="cursor-pointer">
                    {{
                        $t('Other pools of the location (:count)', {
                            count: String(refused.length),
                        })
                    }}
                </summary>
                <ul class="mt-1 flex flex-col gap-1">
                    <li v-for="pool in refused" :key="pool.label">
                        <span class="font-medium">{{ pool.label }}</span>:
                        {{ pool.reason }}
                    </li>
                </ul>
            </details>
            <div
                v-for="(row, index) in rows"
                :key="row.id"
                class="grid gap-2 rounded-md border p-3"
                :data-test="`add-row-${index}`"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <NativeSelect
                        v-if="versionOptions.length > 1"
                        :model-value="String(row.ip_version)"
                        :options="versionOptions"
                        class="w-24"
                        :aria-label="$t('IP version')"
                        @update:model-value="setVersion(row, $event)"
                    />
                    <NativeSelect
                        v-model="row.pool"
                        :options="poolOptions(row.ip_version)"
                        class="min-w-0 flex-1"
                        :aria-label="$t('Pool')"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="$t('Remove row')"
                        :title="$t('Remove row')"
                        @click="removeRow(row)"
                    >
                        <X class="h-4 w-4" />
                    </Button>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <NativeSelect
                        :model-value="row.specific ? 'specific' : 'next'"
                        :options="[
                            {
                                value: 'next',
                                label: $t('Next free address'),
                            },
                            {
                                value: 'specific',
                                label: $t('A specific free address…'),
                            },
                        ]"
                        class="w-56"
                        :aria-label="$t('Address')"
                        @update:model-value="
                            row.specific = $event === 'specific'
                        "
                    />
                    <template v-if="row.specific">
                        <Input
                            v-model="row.address"
                            class="min-w-0 flex-1 font-mono"
                            autocomplete="off"
                            :list="`free-addresses-${index}`"
                            :placeholder="
                                row.ip_version === 4
                                    ? '203.0.113.10'
                                    : '2001:db8::10'
                            "
                            required
                        />
                        <datalist :id="`free-addresses-${index}`">
                            <option
                                v-for="free in freeAddresses(row)"
                                :key="free"
                                :value="free"
                            />
                        </datalist>
                    </template>
                </div>
                <p v-if="rowError(index)" class="text-sm text-destructive">
                    {{ rowError(index) }}
                </p>
            </div>
        </div>

        <div v-if="versionsShown.length > 0" class="grid gap-2">
            <p class="text-sm font-medium">{{ $t('Primary address') }}</p>
            <div
                v-for="version in versionsShown"
                :key="version"
                class="flex flex-wrap items-center gap-2"
            >
                <label
                    :for="`primary_ipv${version}`"
                    class="w-12 text-sm text-muted-foreground"
                    >IPv{{ version }}</label
                >
                <NativeSelect
                    :id="`primary_ipv${version}`"
                    v-model="primary[version]"
                    :options="primaryOptions(version)"
                    :placeholder="
                        version === 6 && currentPrimary(6) === null
                            ? $t('The first added address')
                            : $t('Choose…')
                    "
                    class="min-w-0 flex-1"
                />
                <p
                    v-if="
                        currentPrimary(version) !== null &&
                        missingPrimary(version)
                    "
                    class="w-full text-sm text-destructive"
                >
                    {{
                        $t(
                            'Choose a new primary address before removing :address.',
                            { address: currentPrimary(version) ?? '' },
                        )
                    }}
                </p>
            </div>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(
                        'An added address that becomes the primary replaces the old one when you remove it; otherwise the old one stays as an additional address.',
                    )
                }}
            </p>
        </div>

        <div v-if="changed" class="grid gap-2" data-test="address-preview">
            <p class="text-sm font-medium">{{ $t('After this change') }}</p>
            <ul class="flex flex-col gap-1 text-sm">
                <li
                    v-for="item in preview"
                    :key="item.key"
                    class="flex flex-wrap items-center gap-2"
                >
                    <span
                        class="font-mono break-all"
                        :class="{
                            'text-muted-foreground line-through':
                                item.state === 'removed',
                        }"
                        >{{ item.label }}</span
                    >
                    <StatusBadge
                        v-if="item.primary"
                        tone="neutral"
                        label="Primary"
                    />
                    <StatusBadge
                        v-if="item.state === 'added'"
                        tone="success"
                        label="Added"
                    />
                    <StatusBadge
                        v-if="item.state === 'removed'"
                        tone="danger"
                        label="Removed"
                    />
                </li>
            </ul>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(
                        'Update applies this at once: first the firewall of the VM, then the network inside the server. The task list shows each step.',
                    )
                }}
            </p>
            <Notice v-if="guest" tone="warning" data-test="guest-note">
                {{
                    guest === 'stopped'
                        ? $t(
                              'The server is off. The panel and the firewall change now; after its next start, use Apply again to set the address inside the server.',
                          )
                        : $t(
                              'The guest agent does not answer. The panel and the firewall change now; inside the server, set the address by hand or use Apply again once the agent answers.',
                          )
                }}
            </Notice>
        </div>

        <Notice v-if="removed.length > 0" data-test="release-warning">
            {{
                $t(
                    'Released back to their pools, with their reverse DNS records removed: :addresses',
                    { addresses: removed.join(', ') },
                )
            }}
        </Notice>

        <p v-if="errors.addresses" class="text-sm text-destructive">
            {{ errors.addresses }}
        </p>
    </FormDialog>
</template>
