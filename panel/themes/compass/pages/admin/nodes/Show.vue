<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    type NodeDetailsProps,
    useLocale,
    screenLinks,
    overview,
    useNodeDetails,
    useNodeEvacuation,
    forgetMissingDisk,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import InternalNotes from '../../../components/InternalNotes.vue';
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm($tConfirm('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: $tConfirm } = useLocale();
const props = defineProps<NodeDetailsProps>();
const { reload, reloading, showRange, memoryPercent } = useNodeDetails(props);
const {
    open: dialogOpen,
    form,
    start,
    submit,
    toggle,
    results,
    targetOptions,
    storageOptions,
    routedChosen,
    canSubmit,
} = useNodeEvacuation({
    get node() {
        return props.node;
    },
    get servers() {
        return props.evacuation.servers;
    },
    get targets() {
        return props.evacuation.targets;
    },
});
</script>
<template>
    <Head :title="node.name" />
    <section data-compass="nodes/Show" class="compass-panel grid gap-4">
        <h1>{{ node.name }}</h1>
        <div>
            <button :disabled="reloading" @click="reload">
                {{ $t('Refresh') }}
            </button>
            <button
                v-for="(label, key) in overview.RANGE_LABELS"
                :key="key"
                :aria-pressed="key === range"
                @click="showRange(key)"
            >
                {{ $t(label) }}
            </button>
        </div>
        <Link :href="screenLinks.showCluster(node.cluster.uuid)">{{
            node.cluster.name
        }}</Link>
        <p>
            {{ node.address }} · {{ node.status }} · {{ node.cpu_cores }} CPU ·
            {{ memoryPercent ?? '—' }} % {{ $t('Memory') }} ·
            {{ node.is_maintenance ? $t('Maintenance') : '' }}
        </p>
        <Link :href="screenLinks.servers()"
            >{{ $t('Guests') }} · {{ servers.active }}</Link
        >
        <p v-for="s in storages" :key="s.name">{{ s.name }} · {{ s.health }}</p>
        <p>{{ node.disk_health_error }}</p>
        <template v-for="disk in disks" :key="disk.id"
            ><span>{{ disk.devpath }} · {{ disk.health }}</span>
            <button
                v-if="!disk.is_present"
                :disabled="removing"
                @click="
                    confirmRemoval(disk.devpath, (done) =>
                        forgetMissingDisk(disk, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button></template
        >
        <p v-for="task in recentTasks" :key="task.id">
            {{ task.type }} · {{ task.status }} {{ task.error
            }}<Link
                v-if="task.server && !task.server.terminated"
                :href="screenLinks.showServer(task.server.uuid)"
                >{{ task.server.hostname }}</Link
            >
        </p>
        <button
            :disabled="!evacuation.servers.length || !evacuation.targets.length"
            @click="start"
        >
            {{ $t('Move servers to another node') }}
        </button>
        <form v-if="dialogOpen" class="grid gap-2" @submit.prevent="submit">
            <label
                >{{ $t('Node')
                }}<select v-model="form.target_node">
                    <option
                        v-for="o in targetOptions"
                        :key="o.value"
                        :value="o.value"
                        :disabled="o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Storage')
                }}<select v-model="form.storage">
                    <option
                        v-for="o in storageOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label v-for="vm in evacuation.servers" :key="vm.uuid"
                ><input
                    type="checkbox"
                    :disabled="vm.refusal !== null"
                    :checked="form.servers.includes(vm.uuid)"
                    @change="
                        toggle(
                            vm.uuid,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />{{ vm.hostname }} ·
                {{
                    $t(
                        vm.power === 'running'
                            ? 'Powered on'
                            : vm.power === 'stopped'
                              ? 'Powered off'
                              : 'Power state unknown',
                    )
                }}
                <span v-if="vm.refusal">· {{ vm.refusal }}</span></label
            >
            <label v-if="routedChosen"
                ><input type="checkbox" v-model="form.routed_confirmed" />{{
                    $t(
                        'The provider routes the routed addresses of these servers to the new node.',
                    )
                }}</label
            >
            <label v-if="!node.is_maintenance"
                ><input type="checkbox" v-model="form.maintenance" />{{
                    $t('Maintenance')
                }}</label
            >
            <p v-for="(msg, key) in form.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="!canSubmit">
                {{ $t('Move servers to another node') }}</button
            ><button
                type="button"
                :disabled="form.processing"
                @click="dialogOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <p v-for="result in results" :key="result.uuid">
            {{ result.hostname }} ·
            {{ result.move === null ? result.reason : $t('Queued') }}
        </p>
        <InternalNotes
            v-if="notes"
            :key="node.uuid"
            subject="node"
            :uuid="node.uuid"
            :notes="notes"
        />
    </section>
</template>
