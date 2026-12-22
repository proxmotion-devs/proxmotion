<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    DatabaseBackup,
    Download,
    Mail,
    Trash2,
    FlaskConical,
    RotateCcw,
    ShieldCheck,
} from '@lucide/vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import Pagination from '@/components/admin/Pagination.vue';
import { Spinner } from '@/components/ui/spinner';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import {
    screenLinks,
    useFormatters,
    usePanelBackups,
    type PanelBackupsProps as Props,
    type PanelBackupRow,
} from '@proxmotion/theme-sdk';

/**
 * Backups of the panel itself (docs/adr/0068 §6): its database, branding
 * and theme packages. Not the backups of servers.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Panel backups', href: screenLinks.panelBackups() },
        ],
    },
});
const props = defineProps<Props>();
const {
    pending,
    usable,
    backUpNow,
    check,
    testRestore,
    sendEmail,
    emailResult,
    removeBackup,
    kindLabels,
    scheduleLabels,
    statusTones,
    statusLabels,
} = usePanelBackups(props);
const { formatBytes, formatNumber, formatDateTime } = useFormatters();
const deleting = ref<PanelBackupRow | null>(null);
const confirmOpen = ref(false);
function askDelete(backup: PanelBackupRow) {
    deleting.value = backup;
    confirmOpen.value = true;
}
function confirmDelete() {
    if (deleting.value !== null) removeBackup(deleting.value);
    confirmOpen.value = false;
}
</script>

<template>
    <Head title="Panel backups" />
    <main class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Panel backups"
                description="Encrypted backups of the panel's own database, branding and theme packages. Server backups are on each server's page."
            />
            <Button
                v-if="can.manage"
                :disabled="!status.key || pending !== null || status.busy"
                data-test="panel-backup-now"
                @click="backUpNow"
            >
                <Spinner v-if="pending === 'store'" />
                <DatabaseBackup v-else />
                {{ $t('Back up now') }}
            </Button>
        </div>

        <Notice
            v-if="!status.key"
            tone="danger"
            data-test="panel-backup-no-key"
        >
            {{
                $t(
                    'No backup key is set: add PROXMOTION_BACKUP_KEY to .env (see the panel backups guide).',
                )
            }}
            {{
                $t(
                    'Backup email requires a valid PROXMOTION_BACKUP_KEY. Only encrypted archives can be sent.',
                )
            }}
        </Notice>
        <Notice
            v-if="status.email_enabled && !status.email_mailer"
            tone="warning"
        >
            {{
                $t(
                    'Backup email requires SMTP or sendmail. With the log mailer no mail leaves the panel.',
                )
            }}
        </Notice>
        <Notice v-if="status.pending" data-test="panel-backup-pending">
            {{
                status.pending === 'queued'
                    ? $t('The operation waits for a queue worker.')
                    : $t('A panel backup operation is running.')
            }}
        </Notice>
        <Notice
            v-if="status.restore?.status === 'running'"
            data-test="panel-backup-restoring"
        >
            {{
                $t('A restore is running: :step', {
                    step: $t(status.restore.step ?? ''),
                })
            }}
        </Notice>
        <Notice
            v-else-if="status.restore?.status === 'failed'"
            tone="danger"
            data-test="panel-backup-restore-failed"
        >
            {{ $t('The last restore failed:') }}
            {{
                status.restore.error
                    ? $t(status.restore.error.key, status.restore.error.replace)
                    : ''
            }}
        </Notice>
        <Notice
            v-else-if="status.restore?.status === 'succeeded'"
            tone="success"
            data-test="panel-backup-restored"
        >
            {{
                $t('The panel was restored from :file.', {
                    file: status.restore.file ?? '',
                })
            }}
        </Notice>

        <section
            class="grid gap-4 rounded-xl border bg-card p-5 text-card-foreground sm:grid-cols-2 lg:grid-cols-5"
            data-test="panel-backup-status"
        >
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Last attempt') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ formatDateTime(status.last_attempt?.at) }}
                </p>
                <StatusBadge
                    v-if="status.last_attempt"
                    class="mt-1"
                    :tone="
                        status.last_attempt.ok === null
                            ? 'progress'
                            : status.last_attempt.ok
                              ? 'success'
                              : 'danger'
                    "
                    :label="
                        status.last_attempt.ok === null
                            ? 'Running'
                            : status.last_attempt.ok
                              ? 'Succeeded'
                              : 'Failed'
                    "
                />
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Last success') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ formatDateTime(status.last_success?.at) }}
                </p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Last check') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ formatDateTime(status.last_verified?.at) }}
                </p>
                <StatusBadge
                    v-if="status.last_verified"
                    class="mt-1"
                    :tone="status.last_verified.ok ? 'success' : 'danger'"
                    :label="status.last_verified.ok ? 'Intact' : 'Damaged'"
                />
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Last restore test') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ formatDateTime(status.last_restore_test?.at) }}
                </p>
                <StatusBadge
                    v-if="status.last_restore_test"
                    class="mt-1"
                    :tone="status.last_restore_test.ok ? 'success' : 'danger'"
                    :label="status.last_restore_test.ok ? 'Restores' : 'Failed'"
                />
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Schedule') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ $t(scheduleLabels[status.schedule]) }}
                </p>
                <p
                    v-if="status.next_scheduled"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        $t('Next: :time', {
                            time: formatDateTime(status.next_scheduled),
                        })
                    }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        status.targets.length
                            ? $t('Copies: :targets', {
                                  targets: status.targets.join(', '),
                              })
                            : $t('Kept on this server only')
                    }}
                </p>
                <Link
                    v-if="can.settings"
                    :href="screenLinks.panelBackupSettings()"
                    class="text-xs underline underline-offset-4"
                    >{{ $t('Change') }}</Link
                >
            </div>
        </section>

        <section class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm" data-test="panel-backup-list">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">{{ $t('Taken') }}</th>
                        <th class="px-3 py-2 font-medium">{{ $t('Kind') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Status') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Content') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Checks') }}
                        </th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="backups.data.length === 0">
                        <td
                            colspan="6"
                            class="px-3 py-6 text-center text-muted-foreground"
                        >
                            {{ $t('No panel backup was taken yet.') }}
                        </td>
                    </tr>
                    <tr
                        v-for="backup in backups.data"
                        :key="backup.uuid"
                        class="border-t align-top"
                        :data-test="'panel-backup-' + backup.uuid"
                    >
                        <td class="px-3 py-2">
                            <div class="font-medium">
                                {{ formatDateTime(backup.created_at) }}
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ backup.panel_version }}
                                <template v-if="backup.by">
                                    · {{ backup.by }}</template
                                >
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            {{ $t(kindLabels[backup.kind]) }}
                        </td>
                        <td class="px-3 py-2">
                            <StatusBadge
                                :tone="statusTones[backup.status]"
                                :label="statusLabels[backup.status]"
                            />
                            <p
                                v-if="backup.error"
                                class="mt-1 max-w-xs text-xs text-destructive"
                            >
                                {{ $t(backup.error.key, backup.error.replace) }}
                            </p>
                            <p
                                v-if="backup.email_status"
                                class="mt-1 max-w-xs text-xs"
                                :class="
                                    backup.email_error
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ emailResult(backup) }}
                            </p>
                            <p
                                v-for="copy in backup.copies"
                                :key="copy.target"
                                class="mt-1 text-xs"
                                :class="
                                    copy.status === 'succeeded'
                                        ? 'text-muted-foreground'
                                        : 'text-destructive'
                                "
                            >
                                {{ copy.target }}:
                                {{
                                    $t(
                                        copy.status === 'succeeded'
                                            ? 'Copied'
                                            : 'Copy failed',
                                    )
                                }}
                            </p>
                            <p
                                v-if="
                                    backup.status === 'succeeded' &&
                                    !backup.local
                                "
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                {{ $t('Only on a remote target') }}
                            </p>
                        </td>
                        <td class="px-3 py-2 text-xs text-muted-foreground">
                            <template v-if="backup.rows !== null">
                                {{
                                    $t(
                                        ':rows rows in :tables tables, :files files',
                                        {
                                            rows: formatNumber(backup.rows),
                                            tables: String(backup.tables ?? 0),
                                            files: String(backup.files ?? 0),
                                        },
                                    )
                                }}
                                <br />{{ formatBytes(backup.size) }}
                            </template>
                        </td>
                        <td class="px-3 py-2 text-xs">
                            <p v-if="backup.verified_at">
                                <StatusBadge
                                    :tone="
                                        backup.verify_ok ? 'success' : 'danger'
                                    "
                                    :label="
                                        backup.verify_ok ? 'Intact' : 'Damaged'
                                    "
                                />
                                <span
                                    v-if="backup.verify_error"
                                    class="ml-1 text-destructive"
                                    >{{
                                        $t(
                                            backup.verify_error.key,
                                            backup.verify_error.replace,
                                        )
                                    }}</span
                                >
                            </p>
                            <p v-if="backup.restore_tested_at" class="mt-1">
                                <StatusBadge
                                    :tone="
                                        backup.restore_test_ok
                                            ? 'success'
                                            : 'danger'
                                    "
                                    :label="
                                        backup.restore_test_ok
                                            ? 'Restores'
                                            : 'Restore test failed'
                                    "
                                />
                                <span
                                    v-if="backup.restore_test_error"
                                    class="ml-1 text-destructive"
                                    >{{
                                        $t(
                                            backup.restore_test_error.key,
                                            backup.restore_test_error.replace,
                                        )
                                    }}</span
                                >
                            </p>
                            <p
                                v-if="backup.restored_at"
                                class="mt-1 text-muted-foreground"
                            >
                                {{
                                    $t('Restored :time', {
                                        time: formatDateTime(
                                            backup.restored_at,
                                        ),
                                    })
                                }}
                            </p>
                        </td>
                        <td class="px-3 py-2">
                            <div
                                v-if="usable(backup)"
                                class="flex flex-wrap justify-end gap-1"
                            >
                                <template v-if="can.manage">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        :disabled="pending !== null"
                                        :data-test="
                                            'panel-backup-verify-' + backup.uuid
                                        "
                                        @click="check(backup)"
                                    >
                                        <Spinner
                                            v-if="
                                                pending ===
                                                'verify:' + backup.uuid
                                            "
                                        />
                                        <ShieldCheck v-else />
                                        {{ $t('Check') }}
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        :disabled="pending !== null"
                                        :data-test="
                                            'panel-backup-test-' + backup.uuid
                                        "
                                        @click="testRestore(backup)"
                                    >
                                        <Spinner
                                            v-if="
                                                pending ===
                                                'test:' + backup.uuid
                                            "
                                        />
                                        <FlaskConical v-else />
                                        {{ $t('Test restore') }}
                                    </Button>
                                    <Button
                                        v-if="backup.can_email"
                                        variant="outline"
                                        size="sm"
                                        :disabled="pending !== null"
                                        @click="sendEmail(backup)"
                                    >
                                        <Spinner
                                            v-if="
                                                pending ===
                                                'email:' + backup.uuid
                                            "
                                        />
                                        <Mail v-else />
                                        {{ $t('Send again by email') }}
                                    </Button>
                                    <Button
                                        v-if="backup.local"
                                        as="a"
                                        variant="outline"
                                        size="sm"
                                        :href="
                                            screenLinks.panelBackupDownload(
                                                backup.uuid,
                                            ).url
                                        "
                                    >
                                        <Download />
                                        {{ $t('Download') }}
                                    </Button>
                                </template>
                                <Button
                                    v-if="can.restore"
                                    as-child
                                    variant="outline"
                                    size="sm"
                                    class="text-destructive"
                                >
                                    <Link
                                        :href="
                                            screenLinks.panelBackupPreview(
                                                backup.uuid,
                                            )
                                        "
                                        :data-test="
                                            'panel-backup-restore-' +
                                            backup.uuid
                                        "
                                    >
                                        <RotateCcw />
                                        {{ $t('Restore') }}
                                    </Link>
                                </Button>
                                <Button
                                    v-if="can.manage"
                                    variant="outline"
                                    size="sm"
                                    class="text-destructive"
                                    :disabled="pending !== null"
                                    :data-test="
                                        'panel-backup-delete-' + backup.uuid
                                    "
                                    @click="askDelete(backup)"
                                >
                                    <Trash2 />
                                    {{ $t('Delete') }}
                                </Button>
                            </div>
                            <div
                                v-else-if="
                                    can.manage && backup.status === 'failed'
                                "
                                class="flex justify-end"
                            >
                                <Button
                                    variant="outline"
                                    size="sm"
                                    class="text-destructive"
                                    :disabled="pending !== null"
                                    :data-test="
                                        'panel-backup-delete-' + backup.uuid
                                    "
                                    @click="askDelete(backup)"
                                >
                                    <Trash2 />
                                    {{ $t('Delete') }}
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
        <Pagination :paginator="backups" />
        <ConfirmDialog
            v-model:open="confirmOpen"
            title="Delete this backup?"
            :description="
                $t(
                    'The archive is deleted here and on every remote target it was copied to.',
                )
            "
            confirm-label="Delete"
            destructive
            @confirm="confirmDelete"
        />
    </main>
</template>
