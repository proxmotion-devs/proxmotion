<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    diskCounters,
    forgetMissingDisk,
    lifeLabel,
    overview,
    screenLinks,
    smartLabel,
    useDisks,
    useFormatters,
    useLocale,
    usePagination,
    type DisksProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'Physical disks', href: screenLinks.disks() },
        ],
    },
});
const props = defineProps<DisksProps>();
const { form, apply, show, clearNode, stateLabels } = useDisks(props);
const { formatBytes, formatDateTime, formatNumber, formatPercent } =
    useFormatters();
const { visible, current, previous, next } = usePagination(() => props.disks);
const { healthLabel, problemText } = overview;
const { t } = useLocale();
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm(t('Delete :name?', { name }))) return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
</script>
<template>
    <Head :title="$t('Physical disks')" />
    <section data-compass="disks/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Physical disks') }}</h1>
        <p>
            {{
                $t(
                    'The disks of the Proxmox nodes and what SMART says about them. The panel only reads them.',
                )
            }}
        </p>
        <Link :href="screenLinks.networkStorages()">{{
            $t('Network storage')
        }}</Link>
        <Link :href="screenLinks.nodePools(node?.uuid)">{{
            $t('Storage pools')
        }}</Link>
        <form class="grid gap-3" @submit.prevent="apply">
            <div
                role="group"
                class="flex flex-wrap gap-2"
                :aria-label="$t('State')"
            >
                <button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }} ({{ counts[state] }})
                </button>
            </div>
            <label
                >{{ $t('Disk') }}
                <input
                    v-model="form.search"
                    type="search"
                    :placeholder="$t('Model, serial number or path')"
                />
            </label>
            <label v-if="clusters.length > 1"
                >{{ $t('Cluster') }}
                <select v-model="form.cluster" @change="apply">
                    <option value="">{{ $t('Any') }}</option>
                    <option
                        v-for="c in clusters"
                        :key="c.value"
                        :value="c.value"
                    >
                        {{ c.label }}
                    </option>
                </select>
            </label>
            <div class="flex gap-2">
                <button type="submit">{{ $t('Search') }}</button>
                <button
                    v-if="node"
                    type="button"
                    data-test="clear-node"
                    @click="clearNode"
                >
                    {{ $t('Only :name', { name: node.name }) }} ✕
                </button>
            </div>
        </form>
        <p v-if="disks.data.length === 0">{{ $t('No disk matches.') }}</p>
        <article v-for="disk in disks.data" :key="disk.id" class="grid gap-1">
            <h2>
                <Link :href="screenLinks.showNode(disk.node.uuid)">{{
                    disk.node.name
                }}</Link>
                · {{ disk.devpath }} · {{ $t(healthLabel[disk.health]) }}
                <template v-if="disk.is_new"> · {{ $t('New') }}</template>
            </h2>
            <p>
                {{
                    [disk.vendor, disk.model, disk.serial]
                        .filter(Boolean)
                        .join(' · ') || '—'
                }}
                · {{ disk.type ?? '—' }} · {{ formatBytes(disk.size_bytes) }} ·
                {{ disk.used ?? '—' }}
            </p>
            <p>
                SMART: {{ $t(smartLabel(disk)) }} · {{ $t('Temperature') }}:
                {{
                    disk.temperature_celsius === null
                        ? '—'
                        : `${disk.temperature_celsius} °C`
                }}
                · {{ $t('Life left') }}:
                {{
                    disk.wearout === null
                        ? $t(lifeLabel(disk))
                        : formatPercent(disk.wearout)
                }}
            </p>
            <ul class="flex flex-wrap gap-x-3">
                <li
                    v-for="counter in diskCounters(
                        disk,
                        formatBytes,
                        formatNumber,
                    )"
                    :key="counter.key"
                    :data-trouble="counter.trouble"
                >
                    {{ $t(counter.key, { value: counter.value }) }}
                </li>
            </ul>
            <p
                v-for="problem in disk.health_problems"
                :key="problem.message"
                role="status"
            >
                {{ problemText(problem) }}
            </p>
            <p v-if="disk.missing_since">
                {{
                    $t('Missing since :time', {
                        time: formatDateTime(disk.missing_since),
                    })
                }}
            </p>
            <button
                v-if="!disk.is_present"
                type="button"
                :disabled="removing"
                @click="
                    confirmRemoval(disk.devpath, (done) =>
                        forgetMissingDisk(disk, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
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
                <span v-else aria-disabled="true">{{ $t(link.label) }}</span>
            </template>
        </nav>
    </section>
</template>
