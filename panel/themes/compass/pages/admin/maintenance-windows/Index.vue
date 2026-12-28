<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    MAINTENANCE_STATUS,
    screenLinks,
    useFormatters,
    useMaintenanceWindows,
    type MaintenanceWindowsProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Node updates', href: screenLinks.nodeUpdates() },
            {
                title: 'Maintenance windows',
                href: screenLinks.maintenanceWindows(),
            },
        ],
    },
});
const props = defineProps<MaintenanceWindowsProps>();
const {
    form,
    planning,
    ending,
    pending,
    canManage,
    canEvacuate,
    zone,
    refusal,
    pagination,
    selectNode,
    text,
    checkText,
    plan,
    finishWindow,
    finishAnyway,
    cancel,
} = useMaintenanceWindows(props);
const { visible, current, previous, next } = pagination;
const { formatDateTime } = useFormatters();
const marks = { ok: '✓', warning: '!', failed: '✗' };
</script>
<template>
    <Head :title="$t('Maintenance windows')" />
    <section
        data-compass="maintenance-windows/Index"
        class="compass-panel grid gap-4"
    >
        <h1>{{ $t('Maintenance windows') }}</h1>
        <p>
            {{
                $t(
                    'Plan when a node is worked on. No new server is placed on it meanwhile, and the panel checks the node before it takes servers again.',
                )
            }}
        </p>
        <p v-if="refusal" role="alert">{{ refusal }}</p>
        <label v-if="nodes.length > 1"
            >{{ $t('Node') }}
            <select
                :value="node?.uuid ?? ''"
                @change="selectNode(($event.target as HTMLSelectElement).value)"
            >
                <option value="">{{ $t('All nodes') }}</option>
                <option v-for="n in nodes" :key="n.uuid" :value="n.uuid">
                    {{ n.name }} ({{ n.cluster }})
                </option>
            </select>
        </label>
        <button
            v-if="canManage && !planning"
            type="button"
            data-test="plan"
            @click="planning = true"
        >
            {{ $t('Plan maintenance') }}
        </button>
        <form v-if="planning" class="grid gap-3" @submit.prevent="plan">
            <label
                >{{ $t('Node') }}
                <select v-model="form.node" required>
                    <option value="">{{ $t('Choose a node.') }}</option>
                    <option v-for="n in nodes" :key="n.uuid" :value="n.uuid">
                        {{ n.name }} ({{ n.cluster }})
                    </option>
                </select>
            </label>
            <p v-if="form.errors.node" role="alert">{{ form.errors.node }}</p>
            <label
                >{{ $t('Beginning') }}
                <input v-model="form.starts_at" type="datetime-local" />
            </label>
            <small>{{ $t('Leave blank to begin now.') }}</small>
            <p v-if="form.errors.starts_at" role="alert">
                {{ form.errors.starts_at }}
            </p>
            <label
                >{{ $t('Planned end') }}
                <input v-model="form.ends_at" type="datetime-local" required />
            </label>
            <small>{{ $t('Panel time zone is :zone.', { zone }) }}</small>
            <p v-if="form.errors.ends_at" role="alert">
                {{ form.errors.ends_at }}
            </p>
            <label
                >{{ $t('Reason (optional)') }}
                <input v-model="form.reason" maxlength="500" />
            </label>
            <label v-if="canEvacuate">
                <input v-model="form.evacuate" type="checkbox" />
                {{
                    $t(
                        'Move its servers to other nodes of the cluster at the beginning. Running servers keep running.',
                    )
                }}
            </label>
            <label v-if="form.evacuate"
                >{{ $t('Servers at once') }}
                <input
                    v-model.number="form.concurrency"
                    type="number"
                    min="1"
                    :max="maxConcurrency"
                />
            </label>
            <p v-if="form.errors.concurrency" role="alert">
                {{ form.errors.concurrency }}
            </p>
            <label>
                <input v-model="form.auto_finish" type="checkbox" />
                {{
                    $t(
                        'End by itself at the planned time when every check passes. Otherwise the node waits until somebody ends it.',
                    )
                }}
            </label>
            <div class="flex gap-2">
                <button type="submit" :disabled="form.processing">
                    {{ $t('Plan maintenance') }}
                </button>
                <button type="button" @click="planning = false">
                    {{ $t('Cancel') }}
                </button>
            </div>
        </form>
        <p v-if="open.length === 0">
            {{ $t('No maintenance is planned or in progress.') }}
        </p>
        <article
            v-for="w in open"
            :key="w.uuid"
            class="compass-panel grid gap-2"
            data-test="window"
        >
            <h2>
                <Link
                    v-if="w.node.uuid"
                    :href="screenLinks.showNode(w.node.uuid)"
                    >{{ w.node.name }}</Link
                >
                <template v-else>{{ w.node.name }}</template>
                · {{ $t(MAINTENANCE_STATUS[w.status].label) }}
                <template v-if="w.overdue">
                    · {{ $t('Past its planned end') }}</template
                >
            </h2>
            <p>
                {{ formatDateTime(w.started_at ?? w.starts_at) }} –
                {{ formatDateTime(w.ends_at) }}
                <template v-if="w.by"> · {{ w.by }}</template>
            </p>
            <p v-if="w.reason">{{ w.reason }}</p>
            <p>
                {{
                    $t('Servers on this node: :count', {
                        count: String(w.servers),
                    })
                }}
                <Link
                    v-if="w.operation"
                    :href="screenLinks.showBulkOperation(w.operation)"
                    >{{
                        w.evacuating
                            ? $t('Moving servers…')
                            : $t('Moved servers')
                    }}</Link
                >
                <template v-else-if="w.evacuate && !w.note">
                    · {{ $t('The servers are moved at the beginning.') }}
                </template>
                <template v-if="w.auto_finish">
                    · {{ $t('Ends by itself when every check passes.') }}
                </template>
            </p>
            <p v-if="w.note">{{ text(w.note) }}</p>
            <ul v-if="w.checks.length > 0">
                <li
                    v-for="check in w.checks"
                    :key="check.key"
                    :data-state="check.state"
                >
                    {{ marks[check.state] }} {{ checkText(check) }}
                </li>
            </ul>
            <template v-if="canManage">
                <div
                    v-if="ending?.uuid === w.uuid"
                    role="alert"
                    class="grid gap-2"
                >
                    <p>
                        {{ $t('End the maintenance although a check failed?') }}
                    </p>
                    <div class="flex gap-2">
                        <button
                            type="button"
                            data-test="finish-anyway"
                            @click="finishAnyway"
                        >
                            {{ $t('End maintenance') }}
                        </button>
                        <button type="button" @click="ending = null">
                            {{ $t('Cancel') }}
                        </button>
                    </div>
                </div>
                <button
                    v-else-if="w.status === 'active'"
                    type="button"
                    data-test="finish"
                    :disabled="pending !== null || w.evacuating"
                    @click="finishWindow(w)"
                >
                    {{ $t('End maintenance') }}
                </button>
                <button
                    v-else
                    type="button"
                    data-test="cancel"
                    :disabled="pending !== null"
                    @click="cancel(w)"
                >
                    {{ $t('Cancel the plan') }}
                </button>
            </template>
        </article>
        <section v-if="history.data.length > 0" data-test="history">
            <h2>{{ $t('Earlier maintenance') }}</h2>
            <ul>
                <li v-for="w in history.data" :key="w.uuid">
                    <p>
                        {{ w.node.name }} ·
                        {{ $t(MAINTENANCE_STATUS[w.status].label) }} ·
                        {{ formatDateTime(w.started_at ?? w.starts_at) }} –
                        {{ formatDateTime(w.finished_at ?? w.ends_at) }}
                        <template v-if="w.by"> · {{ w.by }}</template>
                        <Link
                            v-if="w.operation"
                            :href="screenLinks.showBulkOperation(w.operation)"
                            >{{ $t('Moved servers') }}</Link
                        >
                    </p>
                    <p v-if="w.reason">{{ w.reason }}</p>
                    <p v-if="w.note">{{ text(w.note) }}</p>
                    <p
                        v-for="check in w.checks.filter(
                            (c) => c.state !== 'ok',
                        )"
                        :key="check.key"
                    >
                        {{ marks[check.state] }} {{ checkText(check) }}
                    </p>
                </li>
            </ul>
            <nav
                v-if="visible"
                class="compass-pager"
                data-compass="pager"
                :aria-label="$t('Pagination')"
            >
                <template v-for="link in [previous, next]" :key="link.label">
                    <span v-if="link === next" aria-current="page">{{
                        $t('Page :page', { page: String(current) })
                    }}</span>
                    <Link v-if="link.url" :href="link.url">{{
                        $t(link.label)
                    }}</Link>
                    <span v-else aria-disabled="true">{{
                        $t(link.label)
                    }}</span>
                </template>
            </nav>
        </section>
    </section>
</template>
