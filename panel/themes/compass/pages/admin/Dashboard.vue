<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    deviceStatus,
    screenLinks,
    useRecentTasks,
    useSetupSteps,
    dismissDashboardAlerts,
    forgetMissingDisk,
    ALERT_LABELS,
    type NodeDisk,
    useAppearance,
    useAuth,
    useBranding,
    useDashboard,
    useFormatters,
    useLocale,
    useNavigation,
    usePermissions,
    type DashboardProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import StatusBadge from '../../components/admin/StatusBadge.vue';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin', href: screenLinks.dashboard() }],
    },
});
const props = defineProps<DashboardProps>();
const { healthTone, healthLabel } = overview;
const { alerts, toggleTasks, tasksOpen, serverStats, reload, reloading, show } =
    useDashboard(props);
const branding = useBranding();
const { formatNumber } = useFormatters();
const { user } = useAuth();
const { manageThemes } = usePermissions();
const menu = useNavigation();
const { locale, availableLocales, pending, error, updateLocale, t } =
    useLocale();
const { appearance, updateAppearance } = useAppearance();
const modes = ['light', 'dark', 'system'] as const;
const labels = { light: 'Light', dark: 'Dark', system: 'System' };
const steps = useSetupSteps(props);
const { loading, load, STEP, MAX_TASKS } = useRecentTasks({
    get query() {
        return props.tasksQuery;
    },
});
const pendingDisk = ref<NodeDisk | null>(null);
const deleting = ref(false);
function removeDisk() {
    if (deleting.value || !pendingDisk.value) return;
    const current = props.disks.find((d) => d.id === pendingDisk.value?.id);
    if (!current) {
        pendingDisk.value = null;
        return;
    }
    deleting.value = true;
    forgetMissingDisk(current, () => {
        pendingDisk.value = null;
        deleting.value = false;
    });
}
</script>
<template>
    <Head :title="t('Dashboard')" />
    <section class="compass-panel space-y-6" data-compass="dashboard">
        <div
            v-if="!scope && moduleWidgets?.length"
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
            data-test="module-widgets"
        >
            <Link
                v-for="item in moduleWidgets"
                :key="item.href"
                :href="item.href"
                class="min-w-0 rounded-xl border p-4 hover:bg-muted/50"
            >
                <span class="block text-sm font-medium">{{ item.name }}</span>
                <span
                    class="mt-1 block text-sm break-words text-muted-foreground"
                    >{{ item.text }}</span
                >
            </Link>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ branding.name
                    }}<span v-if="user"> · {{ user.name }}</span>
                </p>
                <h1>{{ t('Dashboard') }}</h1>
            </div>
            <button type="button" :disabled="reloading" @click="reload">
                {{ t('Refresh') }}
            </button>
        </div>
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                :aria-pressed="scope === null"
                @click="show(null, range)"
            >
                {{ t('All') }}
            </button>
            <button
                v-for="node in nodeOptions"
                :key="node.uuid"
                type="button"
                :aria-pressed="scope === node.uuid"
                @click="show(node.uuid, range)"
            >
                {{ node.name }}
            </button>
        </div>
        <div class="flex gap-2">
            <button
                v-for="(label, key) in overview.RANGE_LABELS"
                :key="key"
                :aria-pressed="range === key"
                @click="show(scope, key)"
            >
                {{ t(label) }}
            </button>
        </div>
        <aside v-if="alerts.length">
            <div v-for="a in alerts" :key="a.key">
                <component
                    :is="a.href ? Link : 'span'"
                    :href="a.href ?? undefined"
                    >{{
                        t(ALERT_LABELS[a.key] ?? a.key, {
                            percent: String(a.value ?? ''),
                        })
                    }}
                    {{ a.count }}</component
                >
                <button @click="dismissDashboardAlerts([a])">
                    {{ t('Ignore') }}
                </button>
            </div>
            <button @click="dismissDashboardAlerts(alerts)">
                {{ t('Ignore all') }}
            </button>
        </aside>
        <ol>
            <li v-for="step in steps" :key="step.title">
                <Link :href="step.href"
                    >{{ step.done ? '✓' : '○' }} {{ t(step.title) }}</Link
                >
            </li>
        </ol>
        <div class="flex flex-wrap gap-3">
            <Link :href="screenLinks.adopt()">{{ t('Adopt') }}</Link
            ><Link :href="screenLinks.servers()">{{ t('Servers') }}</Link
            ><Link :href="screenLinks.drifts()">{{ t('Drift') }}</Link>
            <Link
                v-for="node in live.nodes"
                :key="node.uuid"
                :href="screenLinks.showNode(node.uuid)"
                >{{ node.name }}</Link
            >
        </div>
        <button
            v-for="disk in disks.filter((d) => !d.is_present)"
            :key="disk.id"
            @click="pendingDisk = disk"
        >
            {{ t('Delete :name', { name: disk.devpath }) }}
        </button>
        <div v-if="pendingDisk" role="alert">
            {{ t('Delete :name?', { name: pendingDisk.devpath }) }}
            {{
                t(
                    'Only the panel forgets this disk, e.g. after it was replaced. Nothing is changed on Proxmox.',
                )
            }}
            <button :disabled="deleting" @click="removeDisk">
                {{ t('Delete') }}</button
            ><button :disabled="deleting" @click="pendingDisk = null">
                {{ t('Cancel') }}
            </button>
        </div>
        <button :aria-expanded="tasksOpen" @click="toggleTasks">
            {{ t('Recent tasks') }}
        </button>
        <section v-if="tasksOpen" :aria-busy="loading">
            <button
                v-for="src in [null, 'panel', 'proxmox'] as const"
                :key="src ?? 'all'"
                :aria-pressed="tasksQuery.source === src"
                @click="load({ source: src, limit: STEP })"
            >
                {{ src ?? t('All') }}
            </button>
            <button
                v-for="status in [
                    null,
                    'running',
                    'succeeded',
                    'failed',
                ] as const"
                :key="status ?? 'any'"
                :aria-pressed="tasksQuery.status === status"
                @click="load({ status, limit: STEP })"
            >
                {{ status ?? t('Any status') }}
            </button>
            <details v-for="task in recentTasks" :key="task.id">
                <summary>{{ task.type }} · {{ task.status }}</summary>
                <Link
                    v-if="task.server && !task.server.terminated"
                    :href="screenLinks.showServer(task.server.uuid)"
                    >{{ task.server.hostname }}</Link>{{ task.error }}
            </details>
            <button
                v-if="
                    recentTasks.length >= tasksQuery.limit &&
                    tasksQuery.limit < MAX_TASKS
                "
                :disabled="loading"
                @click="
                    load({
                        limit: Math.min(MAX_TASKS, tasksQuery.limit + STEP),
                    })
                "
            >
                {{ t('Show more') }}
            </button>
        </section>
        <div class="compass-metrics">
            <Link
                v-for="item in serverStats"
                :key="item.label"
                :href="item.href"
                >{{ t(item.label)
                }}<strong>{{ formatNumber(item.value) }}</strong></Link
            >
        </div>
        <section
            v-if="devices"
            class="grid gap-2 border-t pt-4"
            data-test="device-summary"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-base font-medium">
                    <Link
                        :href="screenLinks.devices(scope)"
                        class="underline-offset-4 hover:underline"
                    >
                        {{ $t('Devices') }}
                    </Link>
                </h2>
                <dl class="flex flex-wrap gap-3 tabular-nums">
                    <div
                        v-for="(count, health) in devices.counts"
                        :key="health"
                        class="flex items-center gap-1"
                    >
                        <dt>{{ $t(healthLabel[health]) }}</dt>
                        <dd class="font-medium">{{ formatNumber(count) }}</dd>
                    </div>
                </dl>
            </div>
            <ul v-if="devices.attention.length" class="divide-y">
                <li v-for="device in devices.attention" :key="device.uuid">
                    <Link
                        :href="
                            screenLinks.extensionDevice(
                                device.extension_key,
                                device.uuid,
                            )
                        "
                        class="flex flex-wrap items-center gap-2 py-2 hover:underline"
                    >
                        <span class="mr-auto wrap-anywhere">{{
                            device.name
                        }}</span>
                        <StatusBadge
                            :tone="healthTone[device.health]"
                            :label="healthLabel[device.health]"
                        />
                        <StatusBadge v-bind="deviceStatus(device)" />
                        <span
                            v-if="device.lost_storages.length"
                            class="basis-full text-sm wrap-anywhere text-status-danger-text"
                        >
                            {{
                                $t('Storages out of reach on it: :names', {
                                    names: device.lost_storages.join(', '),
                                })
                            }}
                        </span>
                    </Link>
                </li>
            </ul>
        </section>

        <nav class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="group in menu" :key="group.title">
                <h2 class="mb-1 font-semibold">{{ t(group.title) }}</h2>
                <Link
                    v-for="item in group.items"
                    :key="item.href.url"
                    class="block py-1 text-muted-foreground"
                    :href="item.href"
                    >{{ t(item.title) }}
                    <span v-if="item.badge">{{ t(item.badge) }}</span></Link
                >
            </div>
        </nav>
        <footer class="flex flex-wrap items-center gap-2 border-t pt-4">
            <button
                v-for="lang in availableLocales"
                :key="lang"
                type="button"
                :lang="lang"
                :aria-pressed="lang === locale"
                :disabled="pending"
                @click="updateLocale(lang)"
            >
                {{ lang === 'tr' ? 'Türkçe' : 'English' }}
            </button>
            <button
                v-for="mode in modes"
                :key="mode"
                type="button"
                :aria-pressed="appearance === mode"
                @click="updateAppearance(mode)"
            >
                {{ t(labels[mode]) }}
            </button>
            <span
                v-if="manageThemes"
                class="ml-auto text-xs text-muted-foreground"
                >{{ t('Themes') }} / Compass</span
            >
            <p v-if="error" role="alert">{{ error }}</p>
        </footer>
    </section>
</template>
