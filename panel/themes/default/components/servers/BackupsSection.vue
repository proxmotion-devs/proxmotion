<script setup lang="ts">
import {
    Archive,
    CalendarClock,
    LoaderCircle,
    Plus,
    RotateCcw,
} from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import {
    useServerBackups,
    type ServerBackupsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerBackupsProps>();

const {
    items,
    full,
    pending,
    destinations,
    transfer,
    statusLabels,
    warning,
    stale,
    nextScheduled,
    takeForm,
    taking,
    openTake,
    take,
    schedule,
    scheduleForm,
    scheduling,
    scheduleOptions,
    openSchedule,
    saveSchedule,
    restoreForm,
    restoring,
    restoreOpen,
    startRestore,
    restore,
    formatDateTime,
    formatBytes,
    BACKUP_SCHEDULE_LABELS,
    confirmsHostname,
    marks,
    remove,
} = useServerBackups(props);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="server-backups"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="flex items-center gap-2 font-medium">
                <Archive class="h-4 w-4" />
                {{ $t('Backups') }}
                <Badge
                    variant="secondary"
                    class="font-normal"
                    data-test="backup-count"
                >
                    {{ items.length }} / {{ backups.slots }}
                </Badge>
            </h2>
            <Button
                v-if="!terminated"
                size="sm"
                :disabled="
                    disabled || busy || full || backups.unavailable !== null
                "
                data-test="take-backup"
                @click="openTake"
            >
                <Plus class="h-4 w-4" />
                {{ $t('Take backup') }}
            </Button>
        </div>
        <p v-if="terminated" class="text-sm text-muted-foreground">
            {{
                $t(
                    'The server is terminated. Its backups are kept for the days set on Panel settings, then deleted; they can no longer be restored.',
                )
            }}
        </p>
        <p v-else class="text-sm text-muted-foreground">
            {{
                $t(
                    'Backups are full copies of the server on a backup storage. They survive reinstalls and are deleted with the server. Restoring one replaces the disk and deletes the snapshots; the panel then puts back the current resources, firewall, addresses, hostname and SSH keys.',
                )
            }}
        </p>
        <p
            v-if="backups.unavailable && !terminated"
            class="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
            data-test="backups-unavailable"
        >
            {{ backups.unavailable }}
        </p>
        <div
            v-if="
                !terminated &&
                (!backups.unavailable || schedule.effective !== 'none')
            "
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm"
            data-test="backup-schedule"
        >
            <span class="grid">
                <span class="flex items-center gap-2 font-medium">
                    <CalendarClock class="h-4 w-4" />
                    {{ $t(BACKUP_SCHEDULE_LABELS[schedule.effective]) }} ·
                    {{ schedule.timezone }}
                    <span
                        class="font-normal text-muted-foreground"
                        data-test="backup-schedule-source"
                    >
                        ({{
                            schedule.own === null
                                ? $t("package's schedule")
                                : $t("server's own schedule")
                        }})
                    </span>
                </span>
                <span
                    v-if="schedule.blocked"
                    class="text-xs text-status-warning-text"
                    data-test="backup-schedule-blocked"
                >
                    {{ schedule.blocked }}
                </span>
                <span
                    v-else-if="schedule.next_at"
                    class="text-xs text-muted-foreground"
                    data-test="backup-schedule-next"
                >
                    {{ nextScheduled }}
                </span>
            </span>
            <Button
                variant="outline"
                size="sm"
                :disabled="disabled"
                data-test="change-backup-schedule"
                @click="openSchedule"
            >
                {{ $t('Change') }}
            </Button>
        </div>
        <p
            v-if="busy"
            class="flex items-center gap-2 rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
            data-test="backups-busy"
        >
            <LoaderCircle class="h-4 w-4 animate-spin" />
            {{
                $t(
                    'A backup task is running; the list follows once it is done.',
                )
            }}
        </p>

        <ul v-if="items.length > 0" class="grid gap-2 text-sm">
            <li
                v-for="backup in items"
                :key="backup.id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2"
                data-test="backup"
            >
                <span class="grid">
                    <span class="flex flex-wrap items-center gap-2 font-medium">
                        {{
                            backup.label ??
                            (backup.kind === 'scheduled'
                                ? $t('Scheduled backup')
                                : $t('No label'))
                        }}
                        <Badge
                            v-if="backup.kind === 'scheduled'"
                            variant="secondary"
                            class="font-normal"
                            data-test="backup-scheduled"
                        >
                            {{ $t('Scheduled') }}
                        </Badge>
                        <StatusBadge
                            v-for="mark in marks(backup)"
                            :key="mark.label"
                            :tone="mark.tone"
                            :label="mark.label"
                        />
                    </span>
                    <span class="text-xs text-muted-foreground">
                        {{ formatDateTime(backup.created_at) }} ·
                        {{ formatBytes(backup.size_bytes) }} ·
                        {{ backup.os_template ?? '—' }} ·
                        <span class="font-mono">{{ backup.storage }}</span>
                    </span>
                    <span
                        v-if="backup.unrestorable_reason && !terminated"
                        class="text-xs text-status-warning-text"
                        data-test="backup-unrestorable"
                    >
                        {{ backup.unrestorable_reason }}
                    </span>
                </span>
                <span class="flex items-center gap-1">
                    <Button
                        v-if="!terminated"
                        variant="outline"
                        size="sm"
                        class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                        :disabled="disabled || busy || !backup.restorable"
                        data-test="restore-backup"
                        @click="startRestore(backup)"
                    >
                        <RotateCcw class="h-4 w-4" />
                        {{ $t('Restore') }}
                    </Button>
                    <DeletePrompt
                        v-if="!disabled && !busy"
                        :submit="(finish) => remove(backup.id, finish)"
                        :name="backup.label ?? $t('No label')"
                        description="The backup is deleted from its storage. The server itself does not change."
                    />
                </span>
                <div v-if="!terminated" class="grid w-full gap-2 border-t pt-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs text-muted-foreground">{{
                            backup.downloadable
                                ? $t('Downloadable')
                                : $t('Download unavailable')
                        }}</span>
                        <Button
                            v-if="backups.can_download && backup.downloadable"
                            variant="outline"
                            size="sm"
                            :disabled="!!pending || disabled || busy"
                            @click="transfer(backup.id, false)"
                        >
                            <LoaderCircle
                                v-if="pending === backup.id"
                                class="size-4 animate-spin"
                            />{{ $t('Download') }}
                        </Button>
                        <template
                            v-if="backup.exportable && backups.targets?.length"
                        >
                            <select
                                v-model="destinations[backup.id]"
                                :aria-label="$t('Backup target')"
                                class="rounded-md border bg-background p-2"
                            >
                                <option :value="undefined" disabled>
                                    {{ $t('Backup target') }}
                                </option>
                                <option
                                    v-for="target in backups.targets"
                                    :key="target.id"
                                    :value="target.id"
                                >
                                    {{ target.name }}
                                </option>
                            </select>
                            <Button
                                size="sm"
                                :disabled="
                                    !!pending ||
                                    disabled ||
                                    busy ||
                                    !destinations[backup.id]
                                "
                                @click="transfer(backup.id, true)"
                            >
                                <LoaderCircle
                                    v-if="pending === 'copy' + backup.id"
                                    class="size-4 animate-spin"
                                />{{ $t('Export') }}
                            </Button>
                        </template>
                    </div>
                    <div
                        v-for="copy in backup.exports"
                        :key="copy.id"
                        class="flex flex-wrap items-center gap-2 text-xs"
                    >
                        <strong>{{ copy.target.name }}</strong
                        >{{ $t(statusLabels[copy.status]) }} ·
                        {{ formatBytes(copy.bytes_done) }} /
                        {{ formatBytes(copy.size_bytes) }}
                        <progress
                            v-if="copy.status === 'running'"
                            :value="copy.bytes_done"
                            :max="copy.size_bytes"
                        />
                        <span v-if="copy.expires_at">{{
                            $t('Expires :time', {
                                time: formatDateTime(copy.expires_at),
                            })
                        }}</span>
                        <Button
                            v-if="
                                copy.status === 'completed' &&
                                backups.can_download
                            "
                            size="sm"
                            variant="outline"
                            :disabled="!!pending || disabled || busy"
                            @click="transfer(backup.id, false, copy.id)"
                        >
                            <LoaderCircle
                                v-if="pending === copy.id"
                                class="size-4 animate-spin"
                            />{{ $t('Download') }}
                        </Button>
                    </div>
                    <p
                        v-if="backup.exports?.length"
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            $t(
                                'Deleting the source leaves remote copies until expiry and removes download access.',
                            )
                        }}
                    </p>
                </div>
            </li>
        </ul>
        <p
            v-else-if="!backups.unavailable"
            class="text-sm text-muted-foreground"
        >
            {{ $t('No backups yet.') }}
        </p>

        <FormDialog
            v-model:open="taking"
            title="Take backup"
            description="The server keeps running. A backup of a large server can take a long time; meanwhile the server takes no other operation."
            :submit-label="warning ? 'Delete and take backup' : 'Take backup'"
            :destructive="!!warning"
            :submit-disabled="stale || full || !!busy || !!disabled"
            :processing="takeForm.processing"
            @submit="take"
        >
            <p v-if="stale" class="text-sm text-destructive">
                {{
                    $t(
                        'The backup list has changed. Review the oldest scheduled backup and confirm again.',
                    )
                }}
            </p>
            <p v-else-if="warning" class="text-sm break-words text-destructive">
                {{ warning }}
            </p>
            <p v-if="backups.storage" class="text-sm text-muted-foreground">
                {{ $t('Storage: :name', { name: backups.storage }) }}
            </p>
            <FormField
                label="Label"
                for="backup_label"
                :error="takeForm.errors.label"
                hint="Optional, e.g. Before the PHP upgrade."
            >
                <Input
                    id="backup_label"
                    v-model="takeForm.label"
                    maxlength="64"
                />
            </FormField>
        </FormDialog>

        <FormDialog
            v-model:open="scheduling"
            title="Backup schedule"
            description="Scheduled backups are taken in the backup window of Panel settings. Once the backup slots are full, each one deletes the oldest scheduled backup; manual backups are never deleted automatically."
            submit-label="Save"
            :processing="scheduleForm.processing"
            @submit="saveSchedule"
        >
            <FormField
                label="Schedule"
                for="backup_schedule"
                :error="scheduleForm.errors.schedule"
            >
                <NativeSelect
                    id="backup_schedule"
                    v-model="scheduleForm.schedule"
                    :options="scheduleOptions"
                />
            </FormField>
        </FormDialog>

        <FormDialog
            v-model:open="restoreOpen"
            title="Restore backup"
            description="Everything written to the disk since the backup is lost, the snapshots are deleted and apps installed since are removed. The operating system and root password become those of the backup."
            submit-label="Restore"
            :processing="restoreForm.processing"
            destructive
            :submit-disabled="
                !confirmsHostname(restoreForm.confirm_hostname, hostname)
            "
            @submit="restore"
        >
            <p v-if="restoring" class="text-sm">
                {{
                    $t('Backup: :label (:time)', {
                        label: restoring.label ?? $t('No label'),
                        time: formatDateTime(restoring.created_at),
                    })
                }}
            </p>
            <HostnameConfirmField
                id="backup_confirm_hostname"
                v-model="restoreForm.confirm_hostname"
                :hostname="hostname"
                :error="restoreForm.errors.confirm_hostname"
            />
        </FormDialog>
    </section>
</template>
