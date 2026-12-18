<script setup lang="ts">
import { type TopItem } from '@proxmotion/theme-sdk';
import { computed } from 'vue';

/** The packages or OS templates with the most servers, with a bar each (docs/adr/0059 §4). */
const props = defineProps<{
    title: string;
    items: TopItem[];
    empty: string;
}>();

const most = computed(() =>
    Math.max(1, ...props.items.map((item) => item.count)),
);
</script>

<template>
    <section class="flex flex-col gap-3 rounded-xl border p-4">
        <h3 class="text-sm font-medium">{{ $t(title) }}</h3>
        <p v-if="items.length === 0" class="text-sm text-muted-foreground">
            {{ $t(empty) }}
        </p>
        <ol v-else class="flex flex-col gap-2.5">
            <li
                v-for="item in items"
                :key="item.uuid"
                class="flex flex-col gap-1 text-sm"
            >
                <div class="flex items-baseline justify-between gap-3">
                    <span class="truncate">{{ item.name }}</span>
                    <span class="font-medium tabular-nums">{{
                        item.count
                    }}</span>
                </div>
                <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full bg-series-1"
                        :style="{ width: `${(item.count / most) * 100}%` }"
                    />
                </div>
            </li>
        </ol>
    </section>
</template>
