<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useServerBatchProgress,
    type ServerBatchProgressProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerBatchProgressProps>();
const { ready, failed, labels, retryForm, retryItem } =
    useServerBatchProgress(props);
</script>
<template>
    <Head :title="$t('Bulk installation')" />
    <section class="grid gap-4">
        <h1>{{ $t('Bulk installation') }}</h1>
        <Link :href="screenLinks.createBatch()">{{
            $t('Bulk create servers')
        }}</Link>
        <p role="status">
            {{
                $t(':requested requested · :ready ready · :failed failed', {
                    requested: String(batch.quantity),
                    ready: String(ready),
                    failed: String(failed),
                })
            }}
        </p>
        <progress
            :max="batch.quantity"
            :value="ready + failed"
            :aria-label="$t('Bulk installation')"
        />
        <article
            v-for="item in items"
            :key="item.position"
            class="grid gap-2 border p-3"
        >
            <h2>#{{ item.position }} · {{ $t(labels[item.status]) }}</h2>
            <Link
                v-if="item.server"
                :href="screenLinks.serverTasks(item.server.uuid)"
                >{{ item.server.hostname }}</Link
            >
            <p v-if="item.error">{{ item.error }}</p>
            <Link v-if="item.configurationChanged" :href="batch.newBatchUrl">{{
                $t('Start a new batch with current package settings')
            }}</Link>
            <button
                v-else-if="item.canRetry"
                :disabled="retryForm.processing"
                @click="retryItem(item.position)"
            >
                {{ $t('Retry') }}
            </button>
        </article>
        <p v-for="(error, key) in retryForm.errors" :key="key" role="alert">
            {{ error }}
        </p>
    </section>
</template>
