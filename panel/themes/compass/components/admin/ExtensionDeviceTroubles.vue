<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useFormatters,
    type ExtensionDeviceProps,
} from '@proxmotion/theme-sdk';
import StatusBadge from './StatusBadge.vue';

/** The latest notifications of the device and what belonged to the same outage (docs/adr/0112). */
defineProps<{ troubles: ExtensionDeviceProps['troubles'] }>();
const { formatDateTime } = useFormatters();
</script>

<template>
    <section class="grid gap-3">
        <h2>{{ $t('Troubles of this device') }}</h2>
        <ul class="grid gap-3">
            <li
                v-for="trouble in troubles"
                :key="trouble.uuid"
                class="grid gap-1 border-t pt-3"
            >
                <p class="flex flex-wrap items-center gap-2">
                    <span class="mr-auto min-w-0 font-medium wrap-anywhere">{{
                        trouble.subject
                    }}</span>
                    <StatusBadge
                        :tone="trouble.resolved_at ? 'success' : 'warning'"
                        :label="trouble.resolved_at ? 'Ended' : 'Still open'"
                    />
                </p>
                <p class="text-muted-foreground">
                    {{ formatDateTime(trouble.first_at) }}
                    <template v-if="trouble.resolved_at">
                        – {{ formatDateTime(trouble.resolved_at) }}
                    </template>
                </p>
                <template v-if="trouble.related.length">
                    <p class="mt-1">{{ $t('Of the same outage:') }}</p>
                    <ul class="grid gap-1 pl-4">
                        <li
                            v-for="item in trouble.related"
                            :key="item.uuid"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span class="min-w-0 wrap-anywhere">{{
                                item.subject
                            }}</span>
                            <StatusBadge
                                :tone="item.resolved_at ? 'success' : 'warning'"
                                :label="
                                    item.resolved_at ? 'Ended' : 'Still open'
                                "
                            />
                        </li>
                    </ul>
                </template>
            </li>
        </ul>
        <Link :href="screenLinks.notices()" class="text-sm underline">{{
            $t('All notifications')
        }}</Link>
    </section>
</template>
