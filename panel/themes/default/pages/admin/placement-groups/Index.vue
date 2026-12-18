<script setup lang="ts">
import { useFormatters } from '@proxmotion/theme-sdk';
import {
    screenLinks,
    type PlacementGroupsProps,
    usePlacementGroups,
    infrastructureRemoval,
} from '@proxmotion/theme-sdk';

import { Head } from '@inertiajs/vue3';
import { Pencil, Plus } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Placement groups', href: screenLinks.placementGroups() },
        ],
    },
});

const props = defineProps<PlacementGroupsProps>();
const {
    dialogOpen,
    editing,
    form,
    locationNodes,
    chosenNodes,
    toggled,
    nodeNames,
    storageNames,
    openForm,
    submit,
} = usePlacementGroups(props);
const { formatMib } = useFormatters();
const removeGroup = infrastructureRemoval.group;
</script>

<template>
    <Head title="Placement groups" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Placement groups"
                description="Named sets of nodes and storages, e.g. “NVMe EPYC”. Packages and new servers can target a group; placement still picks the best node inside it. Nothing changes on Proxmox."
            />
            <Button :disabled="locations.length === 0" @click="openForm(null)">
                <Plus class="h-4 w-4" />
                {{ $t('Add placement group') }}
            </Button>
        </div>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ $t('Name') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Location') }}
                        </th>
                        <th class="px-4 py-3 font-medium">{{ $t('Nodes') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Storages') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Packages') }}
                        </th>
                        <th class="px-4 py-3">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="group in groups"
                        :key="group.uuid"
                        class="border-t"
                    >
                        <td class="px-4 py-3">
                            <div class="font-medium">{{ group.name }}</div>
                            <div
                                v-if="group.description"
                                class="text-xs text-muted-foreground"
                            >
                                {{ group.description }}
                            </div>
                        </td>
                        <td class="px-4 py-3">{{ group.location.name }}</td>
                        <td class="px-4 py-3 text-xs">
                            {{ nodeNames(group) || '—' }}
                        </td>
                        <td class="px-4 py-3 text-xs">
                            {{ storageNames(group) }}
                        </td>
                        <td class="px-4 py-3">{{ group.packages_count }}</td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Edit :name', { name: group.name })
                                    "
                                    @click="openForm(group)"
                                >
                                    <Pencil class="h-4 w-4" />
                                </Button>
                                <DeletePrompt
                                    :submit="
                                        (finish) =>
                                            removeGroup(group.uuid, finish)
                                    "
                                    :name="group.name"
                                />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="groups.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{
                                $t(
                                    'No placement groups yet. Without them, servers go to the best node of the location.',
                                )
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="dialogOpen"
        :title="editing ? 'Edit placement group' : 'Add placement group'"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField label="Name" for="name" :error="form.errors.name">
            <Input
                id="name"
                v-model="form.name"
                required
                placeholder="NVMe EPYC"
            />
        </FormField>
        <FormField
            label="Description"
            for="description"
            :error="form.errors.description"
        >
            <Input id="description" v-model="form.description" />
        </FormField>
        <FormField
            label="Location"
            for="location"
            :error="form.errors.location"
        >
            <NativeSelect
                id="location"
                v-model="form.location"
                :options="locations"
            />
        </FormField>

        <div class="grid gap-2">
            <Label>{{ $t('Nodes') }}</Label>
            <div class="flex flex-wrap gap-x-4 gap-y-1 rounded-lg border p-3">
                <Label
                    v-for="node in locationNodes"
                    :key="node.id"
                    class="flex items-center gap-2 font-normal"
                >
                    <Checkbox
                        :model-value="form.node_ids.includes(node.id)"
                        @update:model-value="
                            (value) =>
                                (form.node_ids = toggled(
                                    form.node_ids,
                                    node.id,
                                    value,
                                ))
                        "
                    />
                    {{ node.name }}
                    <span class="text-xs text-muted-foreground"
                        >({{ node.cluster
                        }}<template v-if="node.maintenance"
                            >, {{ $t('maintenance') }}</template
                        >)</span
                    >
                </Label>
                <span
                    v-if="locationNodes.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('This location has no nodes yet.') }}
                </span>
            </div>
            <p
                v-if="form.errors.node_ids"
                class="text-sm text-status-danger-text"
            >
                {{ form.errors.node_ids }}
            </p>
        </div>

        <div v-if="chosenNodes.length" class="grid gap-2">
            <Label>{{ $t('Storages') }}</Label>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(
                        'Tick the storages disks may go to; they need not be marked “Use for servers”. Tick none to use each node’s storages marked “Use for servers”.',
                    )
                }}
            </p>
            <div
                v-for="node in chosenNodes"
                :key="node.id"
                class="rounded-lg border p-3"
            >
                <div class="mb-2 text-sm font-medium">{{ node.name }}</div>
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    <Label
                        v-for="storage in node.storages"
                        :key="storage.id"
                        class="flex items-center gap-2 font-normal"
                    >
                        <Checkbox
                            :model-value="form.storage_ids.includes(storage.id)"
                            @update:model-value="
                                (value) =>
                                    (form.storage_ids = toggled(
                                        form.storage_ids,
                                        storage.id,
                                        value,
                                    ))
                            "
                        />
                        {{ storage.name }}
                        <span class="text-xs text-muted-foreground">
                            {{
                                $t(':type, :free free', {
                                    type: storage.type,
                                    free: formatMib(storage.free_mib),
                                })
                            }}
                        </span>
                    </Label>
                </div>
            </div>
            <p
                v-if="form.errors.storage_ids"
                class="text-sm text-status-danger-text"
            >
                {{ form.errors.storage_ids }}
            </p>
        </div>
    </FormDialog>
</template>
