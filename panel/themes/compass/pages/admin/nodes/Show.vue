<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    type NodeDetailsProps,
    useLocale,
    screenLinks,
    overview,
    useNodeDetails,
    usePermissions,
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
const { can } = usePermissions();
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
        <Link
            v-if="evacuation.servers.length && can('nodes.evacuate')"
            :href="screenLinks.emptyNode(node.uuid)"
            >{{ $t('Move all servers off this node') }}</Link
        >
        <template v-if="can('servers.disk_move')">
            <template v-for="s in storages" :key="s.id">
                <Link
                    v-if="s.servers?.length"
                    :href="screenLinks.emptyStorage(node.uuid, s.name)"
                    >{{
                        $t('Move all disks off :storage', { storage: s.name })
                    }}</Link
                >
            </template>
        </template>
        <InternalNotes
            v-if="notes"
            :key="node.uuid"
            subject="node"
            :uuid="node.uuid"
            :notes="notes"
        />
    </section>
</template>
