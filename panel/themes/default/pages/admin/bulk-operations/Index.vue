<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBulkOperationList,
    type BulkOperationListProps,
} from '@proxmotion/theme-sdk';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Bulk operations' },
        ],
    },
});

const props = defineProps<BulkOperationListProps>();
const { formatDateTime, title, statusLabels } = useBulkOperationList(props);
</script>

<template>
    <Head title="Bulk operations" />
    <div class="flex max-w-5xl flex-col gap-6 p-4">
        <Heading
            title="Bulk operations"
            description="Power actions, moves and emptied nodes or storages. Start one by selecting servers in the server list, or from a node's page."
        />
        <ul class="divide-y rounded-xl border text-sm">
            <li
                v-for="operation in operations.data"
                :key="operation.uuid"
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3"
            >
                <div class="min-w-0">
                    <Link
                        :href="screenLinks.showBulkOperation(operation.uuid)"
                        class="font-medium hover:underline"
                        >{{ $t(title(operation)) }}</Link
                    >
                    <span
                        v-if="operation.source_node"
                        class="ml-2 font-mono text-xs"
                        >{{ operation.source_node
                        }}{{
                            operation.source_storage
                                ? ` / ${operation.source_storage}`
                                : ''
                        }}</span
                    >
                    <p class="text-xs text-muted-foreground">
                        {{ formatDateTime(operation.created_at) }}
                        <template v-if="operation.user"
                            >· {{ operation.user }}</template
                        >
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <span class="text-muted-foreground tabular-nums">{{
                        $t(':done of :total done · :failed failed', {
                            done: String(operation.succeeded),
                            total: String(operation.total),
                            failed: String(operation.failed),
                        })
                    }}</span>
                    <StatusBadge
                        :tone="
                            operation.status === 'running'
                                ? 'progress'
                                : operation.failed > 0
                                  ? 'warning'
                                  : operation.status === 'finished'
                                    ? 'success'
                                    : 'neutral'
                        "
                        :label="statusLabels[operation.status]"
                    />
                </div>
            </li>
            <li
                v-if="operations.data.length === 0"
                class="px-4 py-10 text-center text-muted-foreground"
            >
                {{ $t('No bulk operations yet.') }}
            </li>
        </ul>
        <Pagination :paginator="operations" />
    </div>
</template>
