<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { usePagination, type ThemePaginator } from '@proxmotion/theme-sdk';
const props = defineProps<{ paginator: ThemePaginator }>();
const { visible, current, previous, next } = usePagination(
    () => props.paginator,
);
</script>
<template>
    <nav
        v-if="visible"
        class="compass-pager"
        data-test="pagination"
        data-compass="pager"
        :aria-label="$t('Pagination')"
    >
        <template v-for="link in [previous, next]" :key="link.label">
            <span v-if="link === next" aria-current="page">{{
                $t('Page :page', { page: String(current) })
            }}</span>
            <Link v-if="link.url" :href="link.url" preserve-scroll>{{
                $t(link.label)
            }}</Link>
            <span v-else aria-disabled="true" class="text-muted-foreground">{{
                $t(link.label)
            }}</span>
        </template>
    </nav>
</template>
