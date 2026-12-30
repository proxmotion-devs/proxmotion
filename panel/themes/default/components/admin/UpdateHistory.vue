<script setup lang="ts">
import StatusBadge from '@/components/admin/StatusBadge.vue';
import {
    useFormatters,
    type UpdatesProps,
    type useUpdates,
} from '@proxmotion/theme-sdk';

type Updates = ReturnType<typeof useUpdates>;
defineProps<{
    upgrades: UpdatesProps['upgrades'];
    history: UpdatesProps['history'];
    operation: UpdatesProps['hostUpgrade'];
    status: string;
    upgradeTones: Updates['upgradeTones'];
    upgradeLabels: Updates['upgradeLabels'];
}>();
const { formatDateTime: date } = useFormatters();
</script>

<template>
    <details v-if="operation" class="rounded-xl border p-4 text-sm">
        <summary class="cursor-pointer font-medium">
            <span class="font-mono">{{ operation.target }}</span> ·
            {{ $t(status) }}
        </summary>
        <pre
            class="mt-3 max-h-64 overflow-auto rounded-md bg-muted p-3 text-xs"
            >{{ operation.observation?.logs?.join('\n') }}</pre>
    </details>
    <section
        v-if="upgrades?.length"
        class="space-y-3 rounded-xl border p-4"
        data-test="update-history"
    >
        <h2 class="flex items-center gap-2 font-semibold">
            {{ $t('Upgrade history') }}
        </h2>
        <div
            v-for="row in upgrades"
            :key="row.id"
            class="flex flex-col gap-1 border-t pt-3 text-sm"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-mono"
                    >{{ row.from ?? '—' }} → {{ row.to }}</span
                >
                <StatusBadge
                    :tone="upgradeTones[row.status]"
                    :label="upgradeLabels[row.status]"
                />
            </div>
            <p class="text-xs text-muted-foreground">
                <time :datetime="row.started_at">{{
                    date(row.started_at)
                }}</time>
                ·
                {{
                    $t(':count migrations', {
                        count: String(row.migrations),
                    })
                }}
                <template v-if="row.backup">
                    · {{ $t('Backed up first') }}</template
                >
            </p>
            <p v-if="row.error" class="text-xs text-destructive">
                {{ row.error }}
            </p>
        </div>
        <p class="text-xs text-muted-foreground">
            {{ $t('After a failed upgrade, see the recovery guide.') }}
        </p>
    </section>
    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="flex items-center gap-2 font-semibold">
            {{ $t('Version history') }}
        </h2>
        <p class="text-xs text-muted-foreground">
            {{
                $t(
                    'Dates show when a check first detected each installed version.',
                )
            }}
        </p>
        <div
            v-for="row in history"
            :key="row.seen + row.version"
            class="flex flex-wrap justify-between gap-2 border-t pt-3 text-sm"
        >
            <span class="font-mono">{{ row.version }}</span
            ><time class="text-muted-foreground" :datetime="row.seen">{{
                date(row.seen)
            }}</time>
        </div>
        <p v-if="!history.length" class="text-sm text-muted-foreground">
            {{ $t('No versions recorded yet.') }}
        </p>
    </section>
</template>
