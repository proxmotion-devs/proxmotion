<script setup lang="ts">
import VmOverview from '../../../components/servers/VmOverview.vue';
import VmApps from '../../../components/servers/VmApps.vue';
import VmRecovery from '../../../components/servers/VmRecovery.vue';
import VmUsage from '../../../components/servers/VmUsage.vue';
import VmFirewall from '../../../components/servers/VmFirewall.vue';
import VmKeys from '../../../components/servers/VmKeys.vue';
import VmLimits from '../../../components/servers/VmLimits.vue';
import VmObserved from '../../../components/servers/VmObserved.vue';
import VmTaskDetails from '../../../components/servers/VmTaskDetails.vue';
import InternalNotes from '../../../components/InternalNotes.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import {
    useModuleLinks,
    useFormatters,
    useServerAccess,
    useServerTaskAnnouncements,
    useServerRetry,
    serverStatsChart,
    useServerTaskHistory,
    useServerFailure,
    useServerDetails,
    useServerPower,
    useServerStats,
    useServerUsage,
    useLocale,
    type ServerDetailsProps,
} from '@proxmotion/theme-sdk';
const props = withDefaults(defineProps<ServerDetailsProps>(), {
    agent: undefined,
});
const { t } = useLocale();
const overview = ref<InstanceType<typeof VmOverview>>();
const { formatPercent } = useFormatters();
const details = useServerDetails(props);
const { title, tab, tabs, busy, vmAway, vmBadge, modelLabel } = details;
const announcements = useServerTaskAnnouncements(props);
const {
    consoleUrl,
    revealedPassword,
    passwordFailed,
    revealPassword,
    hidePassword,
    revealing,
} = useServerAccess(props, tab);
const { retryServer, pending: retrying } = useServerRetry({
    get server() {
        return props.server.uuid;
    },
    get canRetry() {
        return props.server.can_retry && !busy.value;
    },
});
const quota = useServerUsage({
    get server() {
        return props.server.uuid;
    },
    get usage() {
        return props.usage;
    },
    get exempt() {
        return props.server.usage_exempt;
    },
});
const history = useServerTaskHistory(props);
const failure = useServerFailure(props);
const {
    stats,
    history: series,
    failed,
    loaded,
} = useServerStats(() =>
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
const cpuPath = computed(() => {
    const end = series.value.at(-1)?.time ?? 0;
    const start = end - serverStatsChart.HISTORY_MS;
    return serverStatsChart.linePath(
        series.value.filter((p) => p.time >= start),
        (p) => p.cpu_percent,
        (time) => (300 * (time - start)) / serverStatsChart.HISTORY_MS,
        (percent) => 50 - Math.min(100, Math.max(0, percent)) / 2,
        30000,
    );
});
const dialog = ref<HTMLDialogElement>();
watch(
    pending,
    (choice) => {
        if (choice) dialog.value?.showModal();
        else dialog.value?.close();
    },
    { flush: 'post' },
);
const moduleLinks = useModuleLinks();
</script>
<template>
    <Head :title="title" />
    <section class="compass-panel space-y-6" data-compass="server">
        <nav
            v-if="moduleLinks.length"
            :aria-label="$t('Modules')"
            class="flex flex-wrap gap-2"
        >
            <Link
                v-for="link in moduleLinks"
                :key="link.href"
                :href="link.href"
                class="rounded-md border px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted"
                >{{ link.title }}</Link
            >
        </nav>
        <div>
            <p class="text-muted-foreground">
                {{ server.hostname }} · {{ t(modelLabel) }}
            </p>
            <h1>{{ title }}</h1>
        </div>
        <p v-if="vmAway" role="alert">{{ t(vmBadge) }}</p>
        <nav class="flex gap-3" :aria-label="t('Server sections')">
            <button
                v-for="item in tabs"
                :key="item.value"
                @click="tab = item.value"
                :aria-pressed="tab === item.value"
            >
                {{ t(item.label) }}
            </button>
        </nav>
        <p role="status" aria-live="polite">{{ announcements }}</p>
        <button
            v-if="server.can_retry"
            :disabled="busy || !!retrying"
            @click="retryServer"
        >
            {{ t('Retry') }}
        </button>
        <p v-if="server.can_retry || server.can_rebuild" role="alert">
            {{ failure.headline.value }} {{ failure.failed.value?.error }}
        </p>
        <section v-if="tab === 'tasks'" class="grid gap-3">
            <article v-for="task in tasks" :key="task.uuid" class="border p-3">
                <h2>
                    {{ t(history.TASK_TYPE_LABELS[task.type]) }} ·
                    {{ t(history.TASK_STATUS_LABELS[task.status]) }}
                </h2>
                <p v-if="task.error">{{ task.error }}</p>
                <VmTaskDetails :task="task" />
                <p>{{ history.remaining(task) }}</p>
                <ol>
                    <li v-for="row in history.stepRows(task)" :key="row.key">
                        {{ history.stepLabel(row.key) }} ·
                        {{ t(history.stepState(task, row)) }} {{ row.duration }}
                        {{ row.step?.message }}
                    </li>
                </ol>
            </article>
        </section>
        <VmApps
            v-else-if="tab === 'apps'"
            :key="server.uuid + 'apps'"
            :page="props"
            :details="details"
        />
        <VmUsage v-else-if="tab === 'usage'" :page="props" :details="details" />
        <VmFirewall
            v-else-if="tab === 'firewall'"
            :key="server.uuid + 'fw'"
            :page="props"
            :details="details"
        />
        <VmKeys
            v-else-if="tab === 'ssh-keys'"
            :key="server.uuid + 'keys'"
            :page="props"
            :details="details"
        />
        <VmRecovery
            v-else-if="tab === 'snapshots'"
            :key="server.uuid + 'backups'"
            :page="props"
            :details="details"
        />
        <VmLimits
            v-else-if="tab === 'limits' && limits"
            :key="server.uuid + 'limits'"
            :server="server.uuid"
            :limits="limits"
            :disabled="details.vmBlocked.value || !details.active.value"
        />
        <InternalNotes
            v-else-if="tab === 'notes' && notes"
            :key="server.uuid + 'notes'"
            subject="server"
            :uuid="server.uuid"
            :notes="notes"
        />
        <template v-else>
            <p
                v-for="note in (notes ?? []).filter((n) => n.is_pinned)"
                :key="note.uuid"
                class="break-words whitespace-pre-wrap"
            >
                {{ note.body }} · {{ note.author }}
            </p>
            <div class="compass-metrics">
                <div>
                    {{ t('CPU')
                    }}<strong>{{
                        stats?.cpu_percent != null
                            ? formatPercent(stats.cpu_percent)
                            : '—'
                    }}</strong>
                </div>
                <div
                    v-if="
                        usage && ['active', 'suspended'].includes(server.status)
                    "
                >
                    {{ t('Traffic and usage limits') }}
                    <strong>{{
                        quota.formatTraffic(quota.traffic.value.counted_bytes)
                    }}</strong>
                    <progress
                        v-if="quota.percent.value !== null"
                        :aria-label="t('Traffic and usage limits')"
                        :value="quota.percent.value"
                        max="100"
                    />
                </div>
                <div>
                    {{ t('Tasks')
                    }}<strong aria-live="polite">{{
                        details.runningTasks.value.length
                    }}</strong>
                </div>
            </div>
            <svg
                v-if="cpuPath"
                viewBox="0 0 300 50"
                class="w-full max-w-lg"
                role="img"
                :aria-label="t('CPU')"
            >
                <path
                    :d="cpuPath"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.5"
                />
            </svg>
            <a
                v-if="consoleUrl"
                :href="consoleUrl"
                target="_blank"
                rel="noopener noreferrer"
                >{{ t('Console') }}</a
            >
            <div v-if="server.has_password && server.status !== 'terminated'">
                <template v-if="revealedPassword"
                    ><code>{{ revealedPassword }}</code
                    ><button @click="hidePassword">
                        {{ t('Hide password') }}
                    </button></template
                >
                <button v-else :disabled="revealing" @click="revealPassword">
                    {{ t('Show password') }}
                </button>
                <p v-if="server.password_unverified">
                    {{ t('Entered when the VM was adopted, not checked.') }}
                </p>
                <p v-if="passwordFailed">
                    {{ t('Could not read the root password.') }}
                </p>
            </div>
            <VmOverview
                ref="overview"
                :key="server.uuid"
                :page="props"
                :details="details"
            />
            <VmObserved
                v-if="details.active.value"
                :key="server.uuid + 'observed'"
                :observed="observed"
                :can-assign="!details.vmBlocked.value"
                @assign="overview?.assignAddress($event)"
            />
        </template>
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
