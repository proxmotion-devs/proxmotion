<script setup lang="ts">
import { ListPlus, Network, X } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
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
    submit,
    errors,
    rowError,
} = useServerAddresses(props);
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled || addresses.length === 0"
        @click="openDialog"
    >
        <Network class="h-4 w-4" />
        {{ $t('Edit IP addresses') }}
    </Button>

    <FormDialog
        v-model:open="open"
        title="Edit IP addresses"
        description="Each bridge and VLAN uses its own network card, up to four. Changes use network hotplug when available; pending changes need a restart."
        submit-label="Update"
        :processing="form.processing"
        @submit="submit"
    >
        <div class="grid gap-2" data-test="current-addresses">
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
                        <span class="text-xs text-muted-foreground"
                            >({{ address.pool.name
                            }}<template v-if="typeof address.card === 'number'">
                                ? net{{ address.card }}</template
                            >)</span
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
                    :disabled="pools.length === 0"
                    data-test="add-row"
                    @click="addRow"
                >
                    <ListPlus class="h-4 w-4" />
                    {{ $t('Add address') }}
                </Button>
            </div>
            <p v-if="pools.length === 0" class="text-sm text-muted-foreground">
                {{ $t('No active pool of this location and network model.') }}
            </p>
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
