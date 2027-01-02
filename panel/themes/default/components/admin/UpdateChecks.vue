<script setup lang="ts">
import { Deferred, Link } from '@inertiajs/vue3';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import {
    screenLinks,
    type UpdatesProps,
    type useUpdates,
} from '@proxmotion/theme-sdk';
type Updates = ReturnType<typeof useUpdates>;
defineProps<{
    preflight: UpdatesProps['preflight'];
    preflightTones: Updates['preflightTones'];
    can: UpdatesProps['can'];
    expanded: boolean;
}>();
</script>
<template>
    <details
        class="space-y-3 rounded-xl border p-4"
        data-test="update-preflight"
        :open="expanded"
    >
        <summary class="cursor-pointer font-medium">
            {{ $t('All checks before the upgrade') }}
        </summary>
        <Deferred data="preflight">
            <template #fallback>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Checking…') }}
                </p>
            </template>
            <div
                v-for="item in preflight"
                :key="item.key"
                class="flex flex-col gap-1 border-t pt-3 text-sm"
                :data-test="'preflight-' + item.key"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ $t(item.label) }}</span>
                    <StatusBadge
                        :tone="preflightTones[item.status]"
                        :label="
                            item.status === 'ok'
                                ? 'OK'
                                : item.status === 'warning'
                                  ? 'Warning'
                                  : 'Failed'
                        "
                    />
                </div>
                <p class="text-muted-foreground">
                    {{ $t(item.message, item.replace) }}
                </p>
                <Link
                    v-if="
                        item.key === 'backup' &&
                        item.status !== 'ok' &&
                        can?.backup
                    "
                    :href="screenLinks.panelBackups()"
                    class="text-sm underline underline-offset-4"
                    >{{ $t('Open panel backups') }}</Link
                >
            </div>
        </Deferred>
        <p class="text-xs text-muted-foreground">
            {{
                $t(
                    'These checks describe the panel. The host upgrade checks the archive or images and the host itself, and stops on its own.',
                )
            }}
        </p>
    </details>
</template>
