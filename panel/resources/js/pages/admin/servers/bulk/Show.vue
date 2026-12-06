<script setup lang="ts">
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, retry } from '@/routes/admin/server-batches';
import { index, show } from '@/routes/admin/servers';

type Status =
    | 'pending'
    | 'waiting_for_cluster'
    | 'queued'
    | 'running'
    | 'succeeded'
    | 'failed';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: 'Bulk create servers', href: create() },
            { title: 'Bulk installation' },
        ],
    },
});

const props = defineProps<{
    batch: { uuid: string; quantity: number; newBatchUrl: string };
    items: {
        position: number;
        status: Status;
        error: string | null;
        server: { uuid: string; hostname: string } | null;
        canRetry: boolean;
        configurationChanged: boolean;
    }[];
}>();

const labels: Record<Status, string> = {
    pending: 'Waiting for resources',
    waiting_for_cluster: 'Waiting for a cluster slot',
    queued: 'Queued',
    running: 'Installing',
    succeeded: 'Ready',
    failed: 'Failed',
};

const ready = computed(
    () => props.items.filter(({ status }) => status === 'succeeded').length,
);
const failed = computed(
    () => props.items.filter(({ status }) => status === 'failed').length,
);
// Polls until every item is ready or failed; a retry reloads the items, which
// starts it again. Finished batches with failures are not polled forever.
const active = computed(
    () => ready.value + failed.value < props.batch.quantity,
);

const { start, stop } = usePoll(
    3000,
    { only: ['items'] },
    { autoStart: false },
);
watch(active, (running) => (running ? start() : stop()), { immediate: true });

const retryForm = useForm({});
const retryItem = (position: number) =>
    retryForm.post(retry({ batch: props.batch.uuid, position }).url, {
        preserveScroll: true,
    });
</script>

<template>
    <Head :title="$t('Bulk installation')" />
    <div class="flex max-w-5xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading title="Bulk installation" />
            <Button variant="outline" as-child>
                <Link :href="create()">{{ $t('Bulk create servers') }}</Link>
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
                                    show(item.server.uuid, {
                                        query: { tab: 'tasks' },
                                    })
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
        </div>
    </div>
</template>
