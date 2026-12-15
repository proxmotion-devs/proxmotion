<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { usePagination, type ThemePaginator } from '@proxmotion/theme-sdk';

const props = defineProps<{ paginator: ThemePaginator }>();
const { previous, next, pages, visible } = usePagination(() => props.paginator);

const item =
    'inline-flex h-8 min-w-8 items-center justify-center gap-1 rounded-md px-2.5 text-sm tabular-nums outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50';
</script>

<template>
    <nav
        v-if="visible"
        class="flex flex-wrap items-center gap-1"
        :aria-label="$t('Pagination')"
        data-test="pagination"
    >
        <component
            :is="previous.url ? Link : 'span'"
            :href="previous.url ?? undefined"
            preserve-scroll
            :class="[
                item,
                previous.url
                    ? 'border hover:bg-accent'
                    : 'border text-muted-foreground opacity-50',
            ]"
            :aria-disabled="previous.url ? undefined : 'true'"
        >
            <ChevronLeft class="size-4" aria-hidden="true" />
            {{ $t(previous.label) }}
        </component>

        <template v-for="(link, index) in pages" :key="index">
            <Link
                v-if="link.url && !link.active"
                :href="link.url"
                preserve-scroll
                :class="[item, 'hover:bg-accent']"
                :aria-label="$t('Page :page', { page: link.label })"
            >
                {{ link.label }}
            </Link>
            <span
                v-else-if="link.active"
                :class="[
                    item,
                    'bg-primary font-medium text-primary-foreground',
                ]"
                aria-current="page"
            >
                {{ link.label }}
            </span>
            <span v-else :class="[item, 'text-muted-foreground']">
                {{ link.label }}
            </span>
        </template>

        <component
            :is="next.url ? Link : 'span'"
            :href="next.url ?? undefined"
            preserve-scroll
            :class="[
                item,
                next.url
                    ? 'border hover:bg-accent'
                    : 'border text-muted-foreground opacity-50',
            ]"
            :aria-disabled="next.url ? undefined : 'true'"
        >
            {{ $t(next.label) }}
            <ChevronRight class="size-4" aria-hidden="true" />
        </component>
    </nav>
</template>
