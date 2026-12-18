<script setup lang="ts">
import {
    screenLinks,
    useServerBatchProgress,
    type ServerBatchProgressProps as Props,
} from '@proxmotion/theme-sdk';
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Bulk create servers', href: screenLinks.createBatch() },
            { title: 'Bulk installation' },
        ],
    },
});

const props = defineProps<Props>();
const { labels, ready, failed, retryForm, retryItem } =
    useServerBatchProgress(props);
</script>

<template>
    <Head :title="$t('Bulk installation')" />
    <div class="flex max-w-5xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading title="Bulk installation" />
            <Button variant="outline" as-child>
                <Link :href="screenLinks.createBatch()">{{
                    $t('Bulk create servers')
                }}</Link>
            </Button>
        </div>
        <p class="text-sm text-muted-foreground" aria-live="polite">
            {{
                $t(':requested requested · :ready ready · :failed failed', {
                    requested: String(batch.quantity),
                    ready: String(ready),
                    failed: String(failed),
                })
            }}
        </p>

        <div class="overflow-x-auto rounded-md border">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-muted/50">
                    <tr>
                        <th scope="col" class="p-3">#</th>
                        <th scope="col" class="p-3">{{ $t('Server') }}</th>
                        <th scope="col" class="p-3">{{ $t('Status') }}</th>
                        <th scope="col" class="p-3">{{ $t('Details') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="item in items" :key="item.position">
                        <td class="p-3">{{ item.position }}</td>
                        <td class="p-3">
                            <Link
                                v-if="item.server"
                                :href="
                                    screenLinks.serverTasks(item.server.uuid)
                                "
                                class="font-medium hover:underline"
                            >
                                {{ item.server.hostname }}
                            </Link>
                            <span v-else>—</span>
                        </td>
                        <td
                            class="p-3"
                            :class="{
                                'text-destructive': item.status === 'failed',
                            }"
                        >
                            {{ $t(labels[item.status]) }}
                        </td>
                        <td class="p-3">
                            <p v-if="item.error">{{ item.error }}</p>
                            <Link
                                v-if="item.configurationChanged"
                                :href="batch.newBatchUrl"
                                class="mt-2 inline-block underline"
                            >
                                {{
                                    $t(
                                        'Start a new batch with current package settings',
                                    )
                                }}
                            </Link>
                            <Button
                                v-if="item.canRetry"
                                type="button"
                                variant="outline"
                                size="sm"
                                class="mt-2"
                                :disabled="retryForm.processing"
                                @click="retryItem(item.position)"
                            >
                                {{ $t('Retry') }}
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p
                v-for="(message, key) in retryForm.errors"
                :key="key"
                role="alert"
            >
                {{ message }}
            </p>
        </div>
    </div>
</template>
