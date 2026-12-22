<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    type DriftsProps,
    useDriftActions,
    usePagination,
    screenLinks,
    useLocale,
    type Drift,
    type DriftAction,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Drift report', href: screenLinks.drifts() }],
    },
});
const props = defineProps<DriftsProps>();
const { t } = useLocale();
const { previous, next, pages } = usePagination(() => props.drifts);
const showIgnored = ref(false);
const filter = ref('');
const {
    pending,
    resolve,
    choices,
    typeLabels,
    driftLabel,
    list,
    problemSentence,
    cardDifferences,
} = useDriftActions({
    get drifts() {
        return showIgnored.value ? props.ignored : props.drifts.data;
    },
    get ignored() {
        return showIgnored.value;
    },
});
const labels = {
    accept: 'Accept Proxmox values',
    restore: 'Show again',
    error: 'Mark server as failed',
    dismiss: 'Dismiss',
    firewall: 'Enable anti-spoofing',
    power: 'Stop VM again',
};
function run(d: Drift, action: DriftAction) {
    if (
        action === 'firewall' &&
        !window.confirm(
            t('Enable anti-spoofing?') +
                '\n' +
                list(d.expected?.addresses).join(', '),
        )
    )
        return;
    resolve(d, action);
}
</script>
<template>
    <Head :title="$t('Drift report')" />
    <section data-compass="drifts/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Drift report') }}</h1>
        <label
            ><input type="checkbox" v-model="showIgnored" />{{
                $t('Ignored')
            }}</label
        >
        <label
            >{{ $t('Type')
            }}<select v-model="filter">
                <option value="">{{ $t('All') }}</option>
                <option
                    v-for="(label, key) in typeLabels"
                    :key="key"
                    :value="key"
                >
                    {{ $t(label) }}
                </option>
            </select></label
        >
        <article
            v-for="d in (showIgnored ? props.ignored : drifts.data).filter(
                (row) => !filter || row.type === filter,
            )"
            :key="d.uuid"
        >
            <h2>
                {{ $t(driftLabel(d)) }} · {{ d.cluster.name }} ·
                {{ d.vmid }}
            </h2>
            <Link
                v-if="d.server"
                :href="screenLinks.showServer(d.server.uuid)"
                >{{ d.server.hostname }}</Link
            >
            <p>{{ d.expected }} → {{ d.actual }}</p>
            <p v-if="d.type === 'firewall_mismatch'">
                {{ problemSentence(d.actual?.problems) }}
                <span
                    v-for="line in cardDifferences(d.actual)"
                    :key="line"
                    class="block"
                    data-test="card-difference"
                    >{{ line }}</span
                >
            </p>
            <Link
                v-if="!showIgnored && d.type === 'unmanaged_vm'"
                :href="screenLinks.adopt()"
                >{{ $t('Adopt') }}</Link
            >
            <button
                v-for="action in choices(d)"
                :key="action"
                :disabled="pending !== null"
                @click="run(d, action)"
            >
                {{
                    $t(
                        action === 'power' && d.expected?.status === 'running'
                            ? 'Start VM'
                            : labels[action],
                    )
                }}
            </button>
        </article>
        <nav v-if="!showIgnored">
            <Link v-if="previous.url" :href="previous.url">{{
                $t(previous.label)
            }}</Link
            ><template v-for="(item, i) in pages" :key="i"
                ><Link v-if="item.url" :href="item.url">{{ item.label }}</Link
                ><span v-else>{{ item.label }}</span></template
            ><Link v-if="next.url" :href="next.url">{{ $t(next.label) }}</Link>
        </nav>
    </section>
</template>
