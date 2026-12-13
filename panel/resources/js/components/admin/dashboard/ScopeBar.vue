<script setup lang="ts">
import { RANGE_LABELS } from '@/lib/dashboard';
import type { DashboardRange } from '@/types/dashboard';

/**
 * What the dashboard shows: all nodes or one, and over which range
 * (docs/adr/0059 §4). The node list scrolls sideways on narrow screens.
 */
defineProps<{
    /** The nodes to choose from; without them only the range is offered. */
    nodes?: { uuid: string; name: string; cluster: string }[];
    /** The node shown, or null for all. */
    scope?: string | null;
    range: DashboardRange;
}>();

defineEmits<{
    'update:scope': [scope: string | null];
    'update:range': [range: DashboardRange];
}>();

const ranges = Object.keys(RANGE_LABELS) as DashboardRange[];

const chip =
    'shrink-0 rounded-md px-3 py-1.5 text-sm whitespace-nowrap transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';
</script>

<template>
    <div
        class="flex flex-col gap-2 md:flex-row md:items-center md:justify-between"
        data-test="scope-bar"
    >
        <div
            v-if="nodes"
            class="-mx-4 flex gap-1 overflow-x-auto px-4 pb-1 md:mx-0 md:px-0 md:pb-0"
            role="group"
            :aria-label="$t('Scope')"
        >
            <button
                type="button"
                :class="[
                    chip,
                    scope === null
                        ? 'bg-muted font-medium text-foreground'
                        : 'text-muted-foreground hover:text-foreground',
                ]"
                :aria-pressed="scope === null"
                data-test="scope-all"
                @click="$emit('update:scope', null)"
            >
                {{ $t('All infrastructure') }}
            </button>
            <button
                v-for="node in nodes"
                :key="node.uuid"
                type="button"
                :class="[
                    chip,
                    scope === node.uuid
                        ? 'bg-muted font-medium text-foreground'
                        : 'text-muted-foreground hover:text-foreground',
                ]"
                :title="node.cluster"
                :aria-pressed="scope === node.uuid"
                :data-test="`scope-${node.name}`"
                @click="$emit('update:scope', node.uuid)"
            >
                {{ node.name }}
            </button>
        </div>

        <div
            class="flex shrink-0 gap-1 self-start rounded-lg border p-0.5 md:ml-auto md:self-auto"
            role="group"
            :aria-label="$t('Range')"
        >
            <button
                v-for="item in ranges"
                :key="item"
                type="button"
                :class="[
                    chip,
                    'py-1',
                    range === item
                        ? 'bg-muted font-medium text-foreground'
                        : 'text-muted-foreground hover:text-foreground',
                ]"
                :aria-pressed="range === item"
                :data-test="`range-${item}`"
                @click="$emit('update:range', item)"
            >
                {{ $t(RANGE_LABELS[item]) }}
            </button>
        </div>
    </div>
</template>
