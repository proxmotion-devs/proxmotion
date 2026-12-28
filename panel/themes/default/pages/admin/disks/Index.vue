<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { screenLinks, useDisks, type DisksProps } from '@proxmotion/theme-sdk';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** The physical disks of all nodes (docs/adr/0101). */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'Physical disks', href: screenLinks.disks() },
        ],
    },
});
const props = defineProps<DisksProps>();
const { form, apply, show, clearNode, stateLabels } = useDisks(props);
</script>

<template>
    <Head title="Physical disks" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Physical disks"
                description="The disks of the Proxmox nodes and what SMART says about them. The panel only reads them."
            />
            <Button variant="outline" as-child>
                <Link :href="screenLinks.networkStorages()">{{
                    $t('Network storage')
                }}</Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="screenLinks.nodePools(node?.uuid)">{{
                    $t('Storage pools')
                }}</Link>
            </Button>
        </div>

        <form class="flex flex-col gap-3" @submit.prevent="apply">
            <div
                class="flex flex-wrap gap-1"
                role="group"
                :aria-label="$t('State')"
            >
                <Button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    size="sm"
                    :variant="filters.state === state ? 'default' : 'outline'"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }} ({{ counts[state] }})
                </Button>
            </div>
            <div class="flex flex-wrap items-end gap-3">
                <div class="grid w-full gap-1.5 sm:w-72">
                    <Label for="disk-search">{{ $t('Disk') }}</Label>
                    <Input
                        id="disk-search"
                        v-model="form.search"
                        type="search"
                        :placeholder="$t('Model, serial number or path')"
                    />
                </div>
                <div
                    v-if="clusters.length > 1"
                    class="grid w-full gap-1.5 sm:w-52"
                >
                    <Label for="disk-cluster">{{ $t('Cluster') }}</Label>
                    <NativeSelect
                        id="disk-cluster"
                        v-model="form.cluster"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...clusters,
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <Button type="submit" variant="outline">{{
                    $t('Search')
                }}</Button>
                <Button
                    v-if="node"
                    type="button"
                    variant="ghost"
                    data-test="clear-node"
                    @click="clearNode"
                    >{{ $t('Only :name', { name: node.name }) }} ✕</Button
                >
            </div>
        </form>

        <p
            v-if="disks.data.length === 0"
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{ $t('No disk matches.') }}
        </p>
        <NodeDisksTable
            :disks="disks.data"
            :error="null"
            :temperature-warning="thresholds.temperature_warning"
            :temperature-critical="thresholds.temperature_critical"
        />
        <Pagination :paginator="disks" />
    </div>
</template>
