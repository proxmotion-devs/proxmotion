<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    type ClusterDetailsProps,
    screenLinks,
    usePermissions,
    infrastructureRemoval,
    useLocale,
    useClusterDetails,
    useIncomingMoves,
    useClusterEditor,
    forgetMissingDisk,
    overview,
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
const props = defineProps<ClusterDetailsProps>();
const { can } = usePermissions();
const {
    editOpen: dialogOpen,
    reload,
    reloading,
    showRange,
    syncing,
    startSync,
    pending,
    checkPermissions,
    nodeDialogOpen,
    nodeForm,
    editNode,
    submitNode,
    overcommitOpen,
    overcommitForm,
    editOvercommit,
    submitOvercommit,
    copyOpen,
    openCopy,
    copyForm,
    copyNodeOptions,
    copyStorageOptions,
    canCopy,
    submitCopy,
    copyStatusLabel,
    toggleStorage,
    toggleBackups,
} = useClusterDetails(props);
const { form, locationOptions, submit } = useClusterEditor(props, dialogOpen);
const {
    open: incomingOpen,
    form: incoming,
    submit: submitIncoming,
    openDialog,
    checkPermissions: checkIncoming,
} = useIncomingMoves({
    get cluster() {
        return props.cluster;
    },
    get permissionCheck() {
        return props.incomingPermissionCheck;
    },
});
const remove = infrastructureRemoval;
</script>
<template>
    <Head :title="cluster.name" />
    <section data-compass="clusters/Show" class="compass-panel grid gap-4">
        <h1>{{ cluster.name }}</h1>
        <Link
            v-if="cluster.ceph_health && can('nodes.view')"
            :href="screenLinks.ceph(cluster.uuid)"
            >Ceph</Link
        >
        <Link v-if="can('nodes.view')" :href="screenLinks.san(cluster.uuid)">{{
            $t('SAN storage')
        }}</Link>
        <Link
            v-if="can('nodes.view')"
            :href="screenLinks.networkStorages(cluster.uuid)"
            >{{ $t('Network storage') }}</Link
        >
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
        <div>
            {{ cluster.hosts.join(', ') }} · {{ cluster.last_sync_error }}
            {{ cluster.storage_health }} {{ cluster.ceph_health }}
            <button :disabled="syncing" @click="startSync">
                {{ $t('Sync') }}
            </button>
            <button @click="dialogOpen = true">{{ $t('Edit') }}</button>
            <button
                :disabled="removing"
                @click="
                    confirmRemoval(cluster.name, (done) =>
                        remove.cluster(cluster.uuid, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
            <button :disabled="pending !== null" @click="checkPermissions">
                {{ $t('Check permissions') }}
            </button>
            <button @click="openDialog">{{ $t('Incoming moves') }}</button>
            <button v-if="cluster.incoming_token_id" @click="checkIncoming">
                {{ $t('Incoming moves') }} · {{ $t('Check permissions') }}
            </button>
            <button @click="editOvercommit">{{ $t('Over-commit') }}</button>
        </div>
        <form v-if="dialogOpen" class="grid gap-3" @submit.prevent="submit">
            <label
                >{{ $t('Location')
                }}<select v-model="form.location">
                    <option
                        v-for="loc in locationOptions"
                        :key="loc.value"
                        :value="loc.value"
                    >
                        {{ loc.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Name') }}<input v-model="form.name" required
            /></label>
            <label
                >{{ $t('API hosts') }}<textarea v-model="form.hosts" required />
            </label>
            <label
                >{{ $t('Port')
                }}<input v-model.number="form.port" type="number" required
            /></label>
            <label
                >{{ $t('API token ID')
                }}<input v-model="form.token_id" autocomplete="off"
            /></label>
            <label
                >{{ $t('API token secret')
                }}<input
                    v-model="form.token_secret"
                    autocomplete="new-password"
                    type="password"
            /></label>
            <label
                >{{ $t('Resource pool') }}<input v-model="form.resource_pool"
            /></label>
            <label
                ><input type="checkbox" v-model="form.verify_tls" />{{
                    $t('Verify TLS certificate')
                }}</label
            >
            <label
                ><input type="checkbox" v-model="form.is_active" />{{
                    $t('Active')
                }}</label
            >
            <p v-for="(msg, key) in form.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="form.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="form.processing"
                @click="dialogOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <form
            v-if="incomingOpen"
            @submit.prevent="submitIncoming"
            class="grid gap-2"
        >
            <label
                >{{ $t('API token ID')
                }}<input
                    autocomplete="off"
                    v-model="incoming.incoming_token_id"
            /></label>
            <label
                >{{ $t('API token secret')
                }}<input
                    autocomplete="new-password"
                    type="password"
                    v-model="incoming.incoming_token_secret"
            /></label>
            <label
                >{{ $t('TLS fingerprint')
                }}<input v-model="incoming.tls_fingerprint"
            /></label>
            <p v-for="(msg, key) in incoming.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="incoming.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="incoming.processing"
                @click="incomingOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <section
            v-for="(entries, i) in [permissionCheck, incomingPermissionCheck]"
            :key="i"
        >
            <h2 v-if="entries">
                {{ $t(i ? 'Incoming moves' : 'Permissions') }}
            </h2>
            <p v-for="entry in entries" :key="entry.path">
                {{ entry.path }} · {{ $t(entry.purpose) }} · −
                {{ entry.missing.join(', ') }} / + {{ entry.excess.join(', ') }}
            </p>
        </section>
        <section v-if="ha">
            HA · {{ ha.manager }} · {{ ha.quorate }}
            <p v-for="h in ha.resources" :key="h.sid">
                {{ h.sid }} · {{ h.node }} · {{ h.requested }}
            </p>
        </section>
        <p v-if="haSyncError" role="alert">{{ haSyncError }}</p>
        <form v-if="overcommitOpen" @submit.prevent="submitOvercommit">
            <label
                >{{ $t('CPU') }} %<input
                    type="number"
                    v-model.number="overcommitForm.cpu_overcommit"
                    required
            /></label>
            <label
                >{{ $t('Memory') }} %<input
                    type="number"
                    v-model.number="overcommitForm.memory_overcommit"
                    required
            /></label>
            <label
                >{{ $t('Disk') }} %<input
                    type="number"
                    v-model.number="overcommitForm.disk_overcommit"
                    required /></label
            ><label
                ><input
                    type="checkbox"
                    v-model="overcommitForm.apply_to_nodes"
                />{{ $t('Apply to nodes') }}</label
            >
            <p
                v-for="(msg, key) in overcommitForm.errors"
                :key="key"
                role="alert"
            >
                {{ msg }}
            </p>
            <button :disabled="overcommitForm.processing">
                {{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="overcommitForm.processing"
                @click="overcommitOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <article v-for="n in nodes" :key="n.uuid">
            <h2>
                <Link :href="screenLinks.showNode(n.uuid)">{{ n.name }}</Link> ·
                {{ n.status }}
            </h2>
            <button @click="editNode(n)">{{ $t('Edit') }}</button
            ><button
                v-if="n.status !== 'online'"
                :disabled="removing"
                @click="confirmRemoval(n.name, (done) => remove.node(n, done))"
            >
                {{ $t('Delete') }}
            </button>
            <div v-for="s in n.storages" :key="s.id">
                {{ s.name }} · {{ overview.storageView(s).health }}
                <label v-if="s.supports_vm_disks"
                    ><input
                        type="checkbox"
                        :disabled="!s.is_available && !s.use_for_servers"
                        :checked="s.use_for_servers"
                        @change="
                            toggleStorage(
                                s,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />{{ $t('Use for servers') }}</label
                >
                <label v-if="s.supports_backups"
                    ><input
                        type="checkbox"
                        :disabled="!s.is_available && !s.use_for_backups"
                        :checked="s.use_for_backups"
                        @change="
                            toggleBackups(
                                s,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />{{ $t('Backups') }}</label
                >
            </div>
            <template v-for="disk in n.disks" :key="disk.id"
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
        </article>
        <form
            v-if="nodeDialogOpen"
            @submit.prevent="submitNode"
            class="grid gap-2"
        >
            <label
                ><input type="checkbox" v-model="nodeForm.is_maintenance" />{{
                    $t('Maintenance')
                }}</label
            >
            <label
                ><input
                    type="checkbox"
                    v-model="nodeForm.lxc_provisioning_enabled"
                />LXC</label
            ><label
                >{{ $t('CPU') }} %<input
                    type="number"
                    v-model.number="nodeForm.cpu_overcommit"
                    required
            /></label>
            <label
                >{{ $t('Memory') }} %<input
                    type="number"
                    v-model.number="nodeForm.memory_overcommit"
                    required
            /></label>
            <label
                >{{ $t('Disk') }} %<input
                    type="number"
                    v-model.number="nodeForm.disk_overcommit"
                    required
            /></label>
            <label
                >{{ $t('Maximum servers')
                }}<input
                    type="number"
                    v-model.number="nodeForm.max_servers" /></label
            ><label
                >{{ $t('API host') }}<input v-model="nodeForm.api_host"
            /></label>
            <p v-for="(msg, key) in nodeForm.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="nodeForm.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="nodeForm.processing"
                @click="nodeDialogOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <p v-for="item in templates" :key="item.id">
            {{ item.name }} · {{ item.vmid }} · {{ item.node }}
            <button v-if="nodes.length > 1" @click="openCopy(item)">
                {{ $t('Copy') }}
            </button>
        </p>
        <form v-if="copyOpen" @submit.prevent="submitCopy">
            <label
                >{{ $t('Node')
                }}<select v-model="copyForm.node">
                    <option disabled value="">—</option>
                    <option
                        v-for="o in copyNodeOptions"
                        :value="o.value"
                        :key="o.value"
                        :disabled="o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Storage')
                }}<select v-model="copyForm.storage">
                    <option disabled value="">—</option>
                    <option
                        v-for="o in copyStorageOptions"
                        :value="o.value"
                        :key="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <p v-for="(msg, key) in copyForm.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="!canCopy">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="copyForm.processing"
                @click="copyOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <p v-for="copy in templateCopies" :key="copy.uuid">
            {{ copy.vmid }} · {{ copy.to }} · {{ $t(copyStatusLabel(copy)) }}
            {{ copy.error }}
        </p>
        <InternalNotes
            v-if="notes"
            :key="cluster.uuid"
            subject="cluster"
            :uuid="cluster.uuid"
            :notes="notes"
        />
    </section>
</template>
