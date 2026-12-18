<script setup lang="ts">
import { RotateCcw } from '@lucide/vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    useServerMoveHistory,
    type ServerMoveHistoryProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerMoveHistoryProps>();
const {
    kindLabels,
    statusLabels,
    statusTone,
    finishMove,
    formatDateTime,
    pending,
    busy,
} = useServerMoveHistory(props);
</script>

<template>
    <ul class="flex flex-col gap-2 text-sm" data-test="move-history">
        <li
            v-for="move in moves"
            :key="move.uuid"
            class="grid gap-1 rounded-md border p-2"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-medium">{{ $t(kindLabels[move.kind]) }}</span>
                <StatusBadge
                    :tone="statusTone[move.status]"
                    :label="statusLabels[move.status]"
                />
            </div>
            <p class="text-xs text-muted-foreground">
                {{ move.from }} → {{ move.to }}
            </p>
            <p v-if="move.created_at" class="text-xs text-muted-foreground">
                {{ formatDateTime(move.created_at) }}
            </p>
            <p v-if="move.error" class="text-xs text-destructive">
                {{ move.error }}
            </p>
            <div v-if="move.can_finish">
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="disabled || pending !== null"
                    data-test="move-finish"
                    @click="finishMove(move)"
                >
                    <Spinner v-if="busy(move.uuid)" />
                    <RotateCcw v-else class="h-4 w-4" />
                    {{ $t('Finish the move') }}
                </Button>
            </div>
        </li>
    </ul>
</template>
