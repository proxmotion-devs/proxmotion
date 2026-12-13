<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { formatBytes, formatPercent, percentage } from '@/lib/format';
import { backingLabel } from '@/lib/storageDisks';
import {
    healthLabel,
    healthTone,
    problemText,
    SPACE_USED,
    usageProblems,
} from '@/lib/storageHealth';
import { show as showNode } from '@/routes/admin/nodes';
import { show as showServer } from '@/routes/admin/servers';
import type { HealthProblem } from '@/types/admin';
import type { NodeStorage } from '@/types/dashboard';

/**
 * A node's storages with how full and how healthy they are (docs/adr/0047,
 * 0059 §6); the usage turns amber and red at the storage thresholds.
 */
const props = defineProps<{
    storages: NodeStorage[];
    thresholds: { warning: number; critical: number };
}>();

const used = (storage: NodeStorage) =>
    usageProblems(storage, props.thresholds).find(
        (problem) => problem.message === SPACE_USED,
    ) ?? null;

const percent = (storage: NodeStorage) =>
    percentage(storage.used_bytes ?? 0, storage.total_bytes) ?? 0;

const others = (storage: NodeStorage) =>
    storage.health_problems.filter((problem) => problem.message !== SPACE_USED);

const tone = (problem: HealthProblem | null) =>
    problem === null
        ? ''
        : problem.severity === 'critical'
          ? 'text-status-danger-text'
          : 'text-status-warning-text';

const bar = (problem: HealthProblem | null) =>
    problem === null
        ? 'bg-series-1'
        : problem.severity === 'critical'
          ? 'bg-destructive'
          : 'bg-status-warning-fill';
</script>

<template>
    <p
        v-if="storages.length === 0"
        class="rounded-xl border p-4 text-sm text-muted-foreground"
    >
        {{ $t('No storages were read on this node yet.') }}
    </p>
    <ul v-else class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <li
            v-for="storage in storages"
            :key="storage.id"
            class="flex flex-col gap-2 rounded-xl border p-4"
            :data-test="`storage-${storage.name}`"
        >
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="truncate font-medium">{{ storage.name }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ storage.type
                        }}{{ storage.is_shared ? ` · ${$t('Shared')}` : '' }}
                        <template v-if="storage.node">
                            ·
                            <Link
                                :href="showNode(storage.node.uuid)"
                                class="hover:text-foreground hover:underline"
                                >{{ storage.node.name }}</Link
                            >
                        </template>
                        <template v-else-if="storage.cluster">
                            · {{ storage.cluster }}
                        </template>
                    </p>
                </div>
                <StatusBadge
                    v-if="!storage.is_available"
                    tone="danger"
                    label="Unavailable"
                />
                <StatusBadge
                    v-else
                    :tone="healthTone[storage.health]"
                    :label="healthLabel[storage.health]"
                />
            </div>
            <template v-if="storage.total_bytes">
                <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full"
                        :class="bar(used(storage))"
                        :style="{
                            width: `${Math.min(100, percent(storage))}%`,
                        }"
                    />
                </div>
                <p
                    class="text-xs tabular-nums"
                    :class="tone(used(storage)) || 'text-muted-foreground'"
                    data-test="storage-usage"
                >
                    {{ formatBytes(storage.used_bytes ?? 0) }} /
                    {{ formatBytes(storage.total_bytes) }} ({{
                        formatPercent(percent(storage))
                    }})
                </p>
                <p
                    v-if="used(storage)"
                    class="text-xs"
                    :class="tone(used(storage))"
                >
                    {{ problemText(used(storage)!) }}
                </p>
            </template>
            <p
                v-for="(problem, index) in others(storage)"
                :key="index"
                class="text-xs"
                :class="tone(problem)"
            >
                {{ problemText(problem) }}
            </p>
            <p
                v-if="backingLabel(storage)"
                class="text-xs text-muted-foreground"
                data-test="storage-disks"
            >
                {{ backingLabel(storage) }}
                <template v-if="(storage.disk_devpaths ?? []).length > 0">
                    ·
                    <span class="font-mono">{{
                        storage.disk_devpaths!.join(', ')
                    }}</span>
                </template>
                <template v-if="storage.disk_guessed">
                    ({{ $t('estimated') }})
                </template>
            </p>
            <p
                v-if="storage.same_as"
                class="text-xs text-muted-foreground"
                data-test="storage-same-as"
            >
                {{
                    $t('Same file system as :storage; counted once.', {
                        storage: storage.same_as,
                    })
                }}
            </p>
            <p
                v-if="storage.server_count !== undefined"
                class="text-xs text-muted-foreground"
                data-test="storage-servers"
            >
                {{
                    storage.server_count === 0
                        ? $t('No servers of the panel')
                        : $t(':count servers · :size allocated', {
                              count: String(storage.server_count),
                              size: formatBytes(storage.allocated_bytes ?? 0),
                          })
                }}
            </p>
            <details
                v-if="storage.servers !== undefined"
                class="text-xs"
                data-test="storage-servers"
            >
                <summary
                    class="cursor-pointer text-muted-foreground hover:text-foreground"
                >
                    {{
                        $t(':count servers · :size allocated', {
                            count: String(storage.servers.length),
                            size: formatBytes(
                                storage.servers.reduce(
                                    (sum, server) => sum + server.disk_bytes,
                                    0,
                                ),
                            ),
                        })
                    }}
                </summary>
                <ul
                    v-if="storage.servers.length > 0"
                    class="mt-2 flex flex-col gap-1"
                >
                    <li
                        v-for="server in storage.servers"
                        :key="server.uuid"
                        class="flex justify-between gap-2"
                    >
                        <Link
                            :href="showServer(server.uuid)"
                            class="truncate hover:underline"
                            >{{ server.hostname }}</Link
                        >
                        <span class="text-muted-foreground tabular-nums">{{
                            formatBytes(server.disk_bytes)
                        }}</span>
                    </li>
                </ul>
                <p v-else class="mt-2 text-muted-foreground">
                    {{ $t('No servers of the panel') }}
                </p>
            </details>
        </li>
    </ul>
</template>
