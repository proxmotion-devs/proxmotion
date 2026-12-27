<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBulkOperationList,
    type BulkOperationListProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<BulkOperationListProps>();
const { formatDateTime, title, statusLabels, pagination } =
    useBulkOperationList(props);
const { visible, current, previous, next } = pagination;
</script>
<template>
    <Head :title="$t('Bulk operations')" />
    <section class="grid gap-4">
        <h1>{{ $t('Bulk operations') }}</h1>
        <p v-if="!operations.data.length">
            {{ $t('No bulk operations yet.') }}
        </p>
        <article
            v-for="operation in operations.data"
            :key="operation.uuid"
            class="grid gap-1 border p-3"
        >
            <Link :href="screenLinks.showBulkOperation(operation.uuid)"
                >{{ $t(title(operation)) }} {{ operation.source_node }}
                {{ operation.source_storage }}</Link
            >
            <span
                >{{ $t(statusLabels[operation.status]) }} ·
                {{
                    $t(':done of :total done · :failed failed', {
                        done: String(operation.succeeded),
                        total: String(operation.total),
                        failed: String(operation.failed),
                    })
                }}</span
            >
            <span
                >{{ formatDateTime(operation.created_at) }}
                {{ operation.user }}</span
            >
        </article>
        <nav
            v-if="visible"
            class="compass-pager"
            data-compass="pager"
            :aria-label="$t('Pagination')"
        >
            <template v-for="link in [previous, next]" :key="link.label">
                <span v-if="link === next" aria-current="page">{{
                    $t('Page :page', { page: String(current) })
                }}</span>
                <Link v-if="link.url" :href="link.url">{{
                    $t(link.label)
                }}</Link>
                <span v-else aria-disabled="true">{{ $t(link.label) }}</span>
            </template>
        </nav>
    </section>
</template>
