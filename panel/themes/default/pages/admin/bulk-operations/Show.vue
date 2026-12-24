<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBulkOperationProgress,
    type BulkOperationProgressProps,
} from '@proxmotion/theme-sdk';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Bulk operations', href: screenLinks.bulkOperations() },
            { title: 'Progress' },
        ],
    },
});

const props = defineProps<BulkOperationProgressProps>();
const {
    title,
    statusLabels,
    itemLabels,
    itemTones,
    counts,
    done,
    active,
    pending,
    canPause,
    canResume,
    canCancel,
    canRetryAll,
    pause,
    resume,
    cancel,
    retryAll,
    retryItem,
} = useBulkOperationProgress(props);
</script>

<template>
    <Head :title="$t(title)" />
    <div class="flex max-w-5xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <Heading :title="title" />
                <p class="flex flex-wrap items-center gap-2 text-sm">
                    <StatusBadge
                        :tone="
                            operation.status === 'running'
                                ? 'progress'
                                : 'neutral'
                        "
                        :label="statusLabels[operation.status]"
                    />
                    <span v-if="operation.source_node" class="font-mono"
                        >{{ operation.source_node
                        }}{{
                            operation.source_storage
                                ? ` / ${operation.source_storage}`
                                : ''
                        }}</span
                    >
                    <span class="text-muted-foreground">{{
                        $t('At most :count at the same time', {
                            count: String(operation.concurrency),
                        })
                    }}</span>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="canPause"
                    variant="outline"
                    :disabled="pending !== null"
                    @click="pause"
                    >{{ $t('Pause') }}</Button
                >
                <Button
                    v-if="canResume"
                    :disabled="pending !== null"
                    @click="resume"
                    >{{ $t('Continue') }}</Button
                >
                <Button
                    v-if="canCancel"
                    variant="outline"
                    :disabled="pending !== null"
                    @click="cancel"
                    >{{ $t('Cancel the rest') }}</Button
                >
                <Button
                    v-if="canRetryAll"
                    variant="outline"
                    :disabled="pending !== null"
                    @click="retryAll"
                    >{{ $t('Try the rest again') }}</Button
                >
            </div>
        </div>

        <div class="grid gap-2">
            <progress
                class="h-2 w-full overflow-hidden rounded-full accent-primary"
                :max="counts.total"
                :value="done"
                :aria-label="$t(title)"
            />
            <p class="text-sm text-muted-foreground" aria-live="polite">
                {{
                    $t(
                        ':succeeded done · :running running · :waiting waiting · :failed failed · :cancelled not started',
                        {
                            succeeded: String(counts.succeeded),
                            running: String(counts.running),
                            waiting: String(counts.waiting),
                            failed: String(counts.failed),
                            cancelled: String(counts.cancelled),
                        },
                    )
                }}
            </p>
        </div>

        <Notice v-if="active && operation.status !== 'running'">
            {{
                $t(
                    'No further servers are started. Those already running finish first.',
                )
            }}
        </Notice>

        <ul class="divide-y rounded-xl border text-sm" data-test="bulk-items">
            <li
                v-for="item in items"
                :key="item.position"
                class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 px-4 py-3"
            >
                <div class="min-w-0 space-y-1">
                    <p class="flex flex-wrap items-center gap-x-3">
                        <Link
                            v-if="item.server"
                            :href="screenLinks.serverTasks(item.server)"
                            class="font-medium break-all hover:underline"
                            >{{ item.hostname }}</Link
                        >
                        <span v-else class="font-medium break-all">{{
                            item.hostname
                        }}</span>
                        <span
                            v-if="item.target || item.storage"
                            class="font-mono text-xs text-muted-foreground"
                            >→
                            {{
                                [item.target, item.storage]
                                    .filter(Boolean)
                                    .join(' / ')
                            }}</span
                        >
                    </p>
                    <p
                        v-if="item.error"
                        :class="
                            item.status === 'failed'
                                ? 'text-status-danger-text'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ item.error }}
                        <template v-if="item.waiting">{{
                            $t('It is tried again shortly.')
                        }}</template>
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <StatusBadge
                        :tone="itemTones[item.status]"
                        :label="itemLabels[item.status]"
                    />
                    <Button
                        v-if="item.can_retry && operation.can_manage"
                        variant="outline"
                        size="sm"
                        :disabled="pending !== null"
                        @click="retryItem(item.position)"
                        >{{ $t('Retry') }}</Button
                    >
                </div>
            </li>
        </ul>

        <section v-if="remaining" class="flex flex-col gap-2">
            <Notice v-if="remaining.total === 0" tone="success">{{
                $t('No panel servers are left on it.')
            }}</Notice>
            <template v-else>
                <h2 class="font-medium">
                    {{
                        $t('Still on it: :count servers', {
                            count: String(remaining.total),
                        })
                    }}
                </h2>
                <ul class="space-y-1 text-sm">
                    <li v-for="server in remaining.servers" :key="server.uuid">
                        <Link
                            :href="screenLinks.showServer(server.uuid)"
                            class="hover:underline"
                            >{{ server.hostname }}</Link
                        >
                        <span class="ml-2 font-mono text-xs"
                            >VMID {{ server.vmid }}</span
                        >
                        <span
                            v-if="!server.included"
                            class="ml-2 text-muted-foreground"
                            >{{ $t('not part of this operation') }}</span
                        >
                    </li>
                </ul>
            </template>
        </section>
    </div>
</template>
