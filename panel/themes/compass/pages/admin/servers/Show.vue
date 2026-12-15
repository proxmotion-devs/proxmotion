<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import {
    useFormatters,
    useServerDetails,
    useServerPower,
    useServerStats,
    useLocale,
    type ServerDetailsProps,
} from '@proxmotion/theme-sdk';
const props = withDefaults(defineProps<ServerDetailsProps>(), {
    agent: undefined,
});
const { t } = useLocale();
const { formatPercent } = useFormatters();
const { title, busy, vmAway, vmBadge, runningTasks, modelLabel } =
    useServerDetails(props);
const { stats, failed, loaded } = useServerStats(() =>
    !vmAway.value && ['active', 'suspended'].includes(props.server.status)
        ? props.server.uuid
        : null,
);
const {
    options,
    blocked,
    pending,
    processing,
    error,
    choose,
    confirm,
    cancel,
} = useServerPower(() => ({
    server: props.server,
    busy: busy.value,
    power: props.power,
    vm: props.vm?.state,
}));
const dialog = ref<HTMLDialogElement>();
watch(
    pending,
    (choice) => {
        if (choice) dialog.value?.showModal();
        else dialog.value?.close();
    },
    { flush: 'post' },
);
</script>
<template>
    <Head :title="title" />
    <section class="compass-panel space-y-6" data-compass="server">
        <div>
            <p class="text-muted-foreground">
                {{ server.hostname }} · {{ t(modelLabel) }}
            </p>
            <h1>{{ title }}</h1>
        </div>
        <p v-if="vmAway" role="alert">{{ t(vmBadge) }}</p>
        <div class="compass-metrics">
            <div>
                {{ t('CPU')
                }}<strong>{{
                    stats?.cpu_percent != null
                        ? formatPercent(stats.cpu_percent)
                        : '—'
                }}</strong>
            </div>
            <div>
                {{ t('Tasks')
                }}<strong aria-live="polite">{{ runningTasks.length }}</strong>
            </div>
        </div>
        <p v-if="failed" role="alert">{{ t('Something went wrong.') }}</p>
        <p
            v-else-if="!loaded && !vmAway && server.status === 'active'"
            role="status"
        >
            {{ t('Loading…') }}
        </p>
        <div class="flex flex-wrap gap-2">
            <button
                v-for="item in options"
                :key="item.value"
                type="button"
                :disabled="blocked || processing || !!pending"
                @click="choose(item.value)"
            >
                {{ t(item.label) }}
            </button>
        </div>
        <p v-if="error" role="alert">{{ error }}</p>
        <dialog
            ref="dialog"
            aria-labelledby="question"
            aria-describedby="warning"
            @cancel.prevent="cancel"
        >
            <template v-if="pending">
                <h2 id="question" class="font-semibold">
                    {{ t(pending.question) }}
                    <span class="break-all">{{ pending.hostname }}</span>
                </h2>
                <p id="warning" class="my-4">{{ t(pending.description) }}</p>
                <div class="flex justify-end gap-2">
                    <button autofocus type="button" @click="cancel">
                        {{ t('Cancel') }}
                    </button>
                    <button
                        type="button"
                        :disabled="processing"
                        @click="confirm"
                    >
                        {{ t(pending.label) }}
                    </button>
                </div>
            </template>
        </dialog>
    </section>
</template>
