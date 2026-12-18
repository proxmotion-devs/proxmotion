<script setup lang="ts">
import { ListChecks, RotateCcw } from '@lucide/vue';
import Notice from '@/components/admin/Notice.vue';
import RebuildDialog from '@/components/servers/RebuildDialog.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useServerRetry } from '@proxmotion/theme-sdk';
import { useServerFailure, type TaskProgress } from '@proxmotion/theme-sdk';

/**
 * Why a server is in error (or stuck in a busy status with no task running),
 * with what can be done about it, at the top of its page: the failed task's
 * error and Retry / Rebuild from scratch, so nobody has to find the cause on
 * the Tasks tab first.
 */
const props = defineProps<{
    /** The server's tasks, newest first. */
    tasks: TaskProgress[];
    hostname: string;
    canRetry: boolean;
    server: string;
    /** Set when a failed creation may be started over (docs/adr/0032 §7). */
    rebuild: boolean;
}>();

defineEmits<{ showTasks: [] }>();

const { formatDateTime, headline, retryHint, failed } = useServerFailure(props);
const { busy, pending, retryServer } = useServerRetry(props);
</script>

<template>
    <Notice tone="danger" data-test="server-failure">
        <div class="flex flex-col gap-2">
            <p class="flex flex-wrap items-baseline gap-x-2">
                <span class="font-medium">{{ headline }}</span>
                <span
                    v-if="failed?.finished_at"
                    class="text-xs tabular-nums"
                    data-test="server-failure-time"
                    >{{ formatDateTime(failed.finished_at) }}</span
                >
            </p>
            <p
                v-if="failed?.error"
                class="font-medium"
                data-test="server-failure-error"
            >
                {{ failed.error }}
            </p>
            <p>
                <template v-if="canRetry">{{ retryHint }}</template>
                <template v-if="rebuild">
                    {{
                        $t(
                            'If Retry keeps failing on a broken VM, Rebuild from scratch deletes that VM and creates the server again.',
                        )
                    }}
                </template>
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="canRetry"
                    variant="outline"
                    size="sm"
                    class="bg-background"
                    :disabled="pending !== null"
                    data-test="server-retry"
                    @click="retryServer"
                >
                    <Spinner v-if="busy('retry')" />
                    <RotateCcw v-else class="h-4 w-4" />
                    {{ $t('Retry') }}
                </Button>
                <RebuildDialog
                    v-if="rebuild"
                    class="bg-background"
                    :server="server"
                    :hostname="hostname"
                    :disabled="pending !== null"
                />
                <Button
                    v-if="failed"
                    variant="outline"
                    size="sm"
                    class="bg-background"
                    data-test="server-failure-tasks"
                    @click="$emit('showTasks')"
                >
                    <ListChecks class="h-4 w-4" />
                    {{ $t('Show the task') }}
                </Button>
            </div>
        </div>
    </Notice>
</template>
