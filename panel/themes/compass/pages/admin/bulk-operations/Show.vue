<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBulkOperationProgress,
    type BulkOperationProgressProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<BulkOperationProgressProps>();
const {
    title,
    statusLabels,
    itemLabels,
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
    <section class="grid gap-4">
        <h1>{{ $t(title) }}</h1>
        <p>
            {{ $t(statusLabels[operation.status]) }} {{ operation.source_node }}
            {{ operation.source_storage }}
        </p>
        <progress :max="counts.total" :value="done" :aria-label="$t(title)" />
        <p role="status">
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
        <p v-if="active && operation.status !== 'running'">
            {{
                $t(
                    'No further servers are started. Those already running finish first.',
                )
            }}
        </p>
        <div class="flex flex-wrap gap-2">
            <button v-if="canPause" :disabled="pending !== null" @click="pause">
                {{ $t('Pause') }}
            </button>
            <button
                v-if="canResume"
                :disabled="pending !== null"
                @click="resume"
            >
                {{ $t('Continue') }}
            </button>
            <button
                v-if="canCancel"
                :disabled="pending !== null"
                @click="cancel"
            >
                {{ $t('Cancel the rest') }}
            </button>
            <button
                v-if="canRetryAll"
                :disabled="pending !== null"
                @click="retryAll"
            >
                {{ $t('Try the rest again') }}
            </button>
        </div>
        <article
            v-for="item in items"
            :key="item.position"
            class="grid gap-1 border p-3"
        >
            <Link
                v-if="item.server"
                :href="screenLinks.serverTasks(item.server)"
                >{{ item.hostname }}</Link
            >
            <span v-else>{{ item.hostname }}</span>
            <span
                >{{ $t(itemLabels[item.status]) }}
                <template v-if="item.target || item.storage"
                    >→
                    {{
                        [item.target, item.storage].filter(Boolean).join(' / ')
                    }}</template
                ></span
            >
            <p v-if="item.error">
                {{ item.error }}
                <template v-if="item.waiting">{{
                    $t('It is tried again shortly.')
                }}</template>
            </p>
            <button
                v-if="item.can_retry && operation.can_manage"
                :disabled="pending !== null"
                @click="retryItem(item.position)"
            >
                {{ $t('Retry') }}
            </button>
        </article>
        <section v-if="remaining" class="grid gap-2">
            <h2>
                {{
                    remaining.total === 0
                        ? $t('No panel servers are left on it.')
                        : $t('Still on it: :count servers', {
                              count: String(remaining.total),
                          })
                }}
            </h2>
            <span v-for="server in remaining.servers" :key="server.uuid"
                ><Link :href="screenLinks.showServer(server.uuid)">{{
                    server.hostname
                }}</Link>
                <template v-if="!server.included">
                    · {{ $t('not part of this operation') }}</template
                ></span
            >
        </section>
    </section>
</template>
