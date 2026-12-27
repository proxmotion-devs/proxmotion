<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    type ClusterListProps,
    screenLinks,
    infrastructureRemoval,
    useLocale,
    useClusterList,
    useClusterEditor,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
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
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Clusters', href: screenLinks.clusters() }],
    },
});
const props = defineProps<ClusterListProps>();
const { dialogOpen, startSync, syncing, formatDateTime } = useClusterList();
const { form, locationOptions, submit } = useClusterEditor(
    {
        cluster: null,
        get locations() {
            return props.locations;
        },
    },
    dialogOpen,
);
const remove = infrastructureRemoval;
</script>
<template>
    <Head :title="$t('Clusters')" />
    <section data-compass="clusters/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Clusters') }}</h1>
        <Link :href="screenLinks.locations()">{{ $t('Locations') }}</Link>
        <button :disabled="!locations.length" @click="dialogOpen = true">
            {{ $t('Add cluster') }}
        </button>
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
        <article v-for="c in clusters" :key="c.uuid">
            <Link :href="screenLinks.showCluster(c.uuid)">{{ c.name }}</Link> ·
            {{ c.hosts.join(', ') }} · {{ c.location.name }} ·
            {{ c.nodes_count }} · {{ formatDateTime(c.last_synced_at) }}
            {{ c.last_sync_error }} {{ c.storage_health }}
            <button :disabled="syncing === c.uuid" @click="startSync(c.uuid)">
                {{ $t('Sync') }}
            </button>
            <button
                :disabled="removing"
                @click="
                    confirmRemoval(c.name, (done) =>
                        remove.cluster(c.uuid, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <section v-if="removedNodes?.length">
            <h2>{{ $t('Removed nodes') }}</h2>
            <article v-for="n in removedNodes" :key="n.uuid">
                {{ n.name }} · {{ n.address }} · {{ n.cluster }} ·
                {{ n.location }} · {{ $t('Servers it had') }}: {{ n.servers }} ·
                {{ $t('Last seen') }}: {{ formatDateTime(n.last_seen_at) }} ·
                {{ $t('Removed') }}: {{ formatDateTime(n.removed_at) }}
            </article>
        </section>
    </section>
</template>
