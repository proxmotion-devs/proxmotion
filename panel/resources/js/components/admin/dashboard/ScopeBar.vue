<script setup lang="ts">
import { NODE_STATUS_LABELS, RANGE_LABELS } from '@/lib/dashboard';
import type { NodeStatus } from '@/types/admin';
import type { DashboardRange } from '@/types/dashboard';

/**
 * What the dashboard shows: all nodes or one, and over which range
 * (docs/adr/0059 §4). The node list scrolls sideways on narrow screens.
 */
defineProps<{
    /** The nodes to choose from; without them only the range is offered. */
    nodes?: {
        uuid: string;
        name: string;
        cluster: string;
        status: NodeStatus;
    }[];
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

const selected =
    'bg-primary font-medium text-primary-foreground shadow-xs';
const idle = 'text-muted-foreground hover:bg-muted hover:text-foreground';

const STATUS_DOTS: Record<NodeStatus, string> = {
    online: 'bg-status-success-fill',
    offline: 'bg-destructive',
    unknown: 'bg-status-warning-fill',
};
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
                    scope === null ? selected : idle,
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
                    scope === node.uuid ? selected : idle,
                    'inline-flex items-center gap-1.5',
                ]"
                :title="node.cluster"
                :aria-pressed="scope === node.uuid"
                :data-test="`scope-${node.name}`"
                @click="$emit('update:scope', node.uuid)"
            >
                <span
                    class="size-2 shrink-0 rounded-full"
                    :class="STATUS_DOTS[node.status]"
                    :data-test="`scope-status-${node.name}`"
                    aria-hidden="true"
                />
                {{ node.name }}
                <span class="sr-only">({{ $t(NODE_STATUS_LABELS[node.status]) }})</span>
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
                    range === item ? selected : idle,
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
