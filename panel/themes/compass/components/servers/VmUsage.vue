<script setup lang="ts">
import {
    useFormatters,
    useLocale,
    type ServerDetailsProps,
    type useServerDetails,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    page: ServerDetailsProps;
    details: ReturnType<typeof useServerDetails>;
}>();
const { t } = useLocale();
const { formatDate } = useFormatters();

import { useUsageHistory } from '@proxmotion/theme-sdk';
const {
    range,
    RANGES,
    loading,
    failed,
    history,
    trafficBars,
    totals,
    traffic,
    load,
} = useUsageHistory({
    get serverUuid() {
        return props.page.server.uuid;
    },
});
</script>
<template>
    <section class="space-y-3">
        <h2>{{ t('Traffic and usage limits') }}</h2>
        <select v-model="range" :aria-label="t('Usage')">
            <option
                v-for="item in RANGES"
                :key="item.value"
                :value="item.value"
            >
                {{ t(item.label) }}
            </option>
        </select>
        <p v-if="loading">{{ t('Loading…') }}</p>
        <button v-else-if="failed" @click="load">{{ t('Retry') }}</button>
        <template v-else-if="history"
            ><p>↓ {{ traffic(totals.in) }} · ↑ {{ traffic(totals.out) }}</p>
            <div v-for="point in trafficBars" :key="point.time">
                {{ formatDate(point.time, { dateStyle: 'short' }) }} · ↓
                {{ traffic(point.values.in) }} ↑ {{ traffic(point.values.out) }}
            </div></template
        >
    </section>
</template>
