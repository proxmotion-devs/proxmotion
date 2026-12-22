<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    usePanelBackups,
    type PanelBackupsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<PanelBackupsProps>();
const {
    pending,
    usable,
    backUpNow,
    check,
    testRestore,
    removeBackup,
    kindLabels,
    statusLabels,
} = usePanelBackups(props);
</script>
<template>
    <Head :title="$t('Panel backups')" />
    <section>
        <h1>{{ $t('Panel backups') }}</h1>
        <p role="alert" v-if="!status.key">
            {{
                $t(
                    'No backup key is set: add PROXMOTION_BACKUP_KEY to .env (see the panel backups guide).',
                )
            }}
        </p>
        <p v-if="status.pending" data-test="panel-backup-pending">
            {{
                status.pending === 'queued'
                    ? $t('The operation waits for a queue worker.')
                    : $t('A panel backup operation is running.')
            }}
        </p>
        <p v-if="status.restore?.status === 'running'">
            {{ $t(status.restore.step ?? '') }}
        </p>
        <button
            v-if="can.manage"
            :disabled="!status.key || pending !== null || status.busy"
            @click="backUpNow"
        >
            {{ $t('Back up now') }}
        </button>
        <article v-for="backup in backups.data" :key="backup.uuid">
            <p>
                {{ backup.created_at }} · {{ $t(kindLabels[backup.kind]) }} ·
                {{ $t(statusLabels[backup.status]) }}
            </p>
            <p role="alert" v-if="backup.error">
                {{ $t(backup.error.key, backup.error.replace) }}
            </p>
            <template v-if="usable(backup)">
                <template v-if="can.manage">
                    <button @click="check(backup)">{{ $t('Check') }}</button>
                    <button @click="testRestore(backup)">
                        {{ $t('Test restore') }}
                    </button>
                    <a
                        v-if="backup.local"
                        :href="screenLinks.panelBackupDownload(backup.uuid).url"
                        >{{ $t('Download') }}</a
                    >
                    <button @click="removeBackup(backup)">
                        {{ $t('Delete') }}
                    </button>
                </template>
                <Link
                    v-if="can.restore"
                    :href="screenLinks.panelBackupPreview(backup.uuid)"
                    >{{ $t('Restore') }}</Link
                >
            </template>
        </article>
    </section>
</template>
