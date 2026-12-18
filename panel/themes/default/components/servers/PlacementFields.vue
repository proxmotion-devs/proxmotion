<script setup lang="ts">
import {
    type PlacementFieldsProps,
    useServerPlacement,
} from '@proxmotion/theme-sdk';

import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';

/**
 * Where a custom server goes: the best node of a placement group
 * (docs/adr/0020) or a single node (and optionally a storage) chosen by the
 * administrator. The panel checks the rest (capacity, bridge, template) when
 * the server is created. Package servers are placed automatically.
 */
const props = defineProps<PlacementFieldsProps>();

const placement = defineModel<'group' | 'node' | null>('placement', {
    required: true,
});
const group = defineModel<string | null>('group', { required: true });
const node = defineModel<string | null>('node', { required: true });
const storage = defineModel<string>('storage', { required: true });

const { placements, groupOptions, nodeOptions, storageOptions } =
    useServerPlacement(props, placement, group, node, storage);
</script>

<template>
    <FormField
        v-if="!nodeOnly"
        label="Placement"
        for="placement"
        :error="errors.placement"
        hint="A placement group picks its best node and uses its own storages (or those marked “Use for servers”). A single node may also be in maintenance."
    >
        <NativeSelect
            id="placement"
            v-model="placement"
            :options="placements"
        />
    </FormField>

    <FormField
        v-if="placement === 'group'"
        label="Placement group"
        for="placement_group"
        :error="errors.placement_group"
    >
        <NativeSelect
            id="placement_group"
            v-model="group"
            :options="groupOptions"
            placeholder="No placement group in this location"
        />
    </FormField>

    <div v-if="placement === 'node'" class="grid gap-4 sm:grid-cols-2">
        <FormField label="Node" for="node" :error="errors.node">
            <NativeSelect
                id="node"
                v-model="node"
                :options="nodeOptions"
                placeholder="No node in this location"
            />
        </FormField>
        <FormField
            label="Storage"
            for="storage"
            :error="errors.storage"
            hint="Free space after over-commit and the disks already booked."
        >
            <NativeSelect
                id="storage"
                v-model="storage"
                :options="storageOptions"
            />
        </FormField>
    </div>
</template>
