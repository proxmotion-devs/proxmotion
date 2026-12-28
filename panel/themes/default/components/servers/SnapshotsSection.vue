<script setup lang="ts">
import { Camera, LoaderCircle, Plus, RotateCcw } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    useServerSnapshots,
    type ServerSnapshotsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerSnapshotsProps>();

const {
    items,
    full,
    takeForm,
    taking,
    openTake,
    take,
    rollbackForm,
    rollingBack,
    rollbackOpen,
    startRollback,
    rollback,
    formatDateTime,
    confirmsHostname,
    remove,
} = useServerSnapshots(props);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="server-snapshots"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="flex items-center gap-2 font-medium">
                <Camera class="h-4 w-4" />
                {{ $t('Snapshots') }}
                <Badge
                    variant="secondary"
                    class="font-normal"
                    data-test="snapshot-count"
                >
                    {{ items.length }} / {{ snapshots.slots }}
                </Badge>
            </h2>
            <Button
                size="sm"
                :disabled="
                    disabled || busy || full || snapshots.unavailable !== null
                "
                data-test="take-snapshot"
                @click="openTake"
            >
                <Plus class="h-4 w-4" />
                {{ $t('Take snapshot') }}
            </Button>
        </div>
        <p class="text-sm text-muted-foreground">
            {{
                $t(
                    "Snapshots keep the server's disk and settings, not its memory, on the server's own storage. A reinstall deletes them, and on storages other than LVM-thin, LVM with volume chains, ZFS, Ceph RBD and qcow2 files the disk cannot grow while there are any. Rolling back takes the disk to that moment; the panel then puts back the current resources, firewall, addresses, hostname and SSH keys.",
                )
            }}
        </p>
        <p
            v-if="snapshots.unavailable"
            class="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
            data-test="snapshots-unavailable"
        >
            {{ snapshots.unavailable }}
        </p>
        <p
            v-if="busy"
            class="flex items-center gap-2 rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
            data-test="snapshots-busy"
        >
            <LoaderCircle class="h-4 w-4 animate-spin" />
            {{
                $t(
                    'A snapshot task is running; the list follows once it is done.',
                )
            }}
        </p>

        <ul v-if="items.length > 0" class="grid gap-2 text-sm">
            <li
                v-for="snapshot in items"
                :key="snapshot.id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2"
                data-test="snapshot"
            >
                <span class="grid">
                    <span class="font-medium">
                        {{ snapshot.label ?? $t('No label') }}
                    </span>
                    <span class="text-xs text-muted-foreground">
                        {{ formatDateTime(snapshot.created_at) }}
                    </span>
                    <span
                        v-if="snapshot.rollback_blocked"
                        class="text-xs text-muted-foreground"
                        data-test="rollback-blocked"
                    >
                        {{ snapshot.rollback_blocked }}
                    </span>
                </span>
                <span class="flex items-center gap-1">
                    <Button
                        variant="outline"
                        size="sm"
                        class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                        :disabled="
                            disabled || busy || !!snapshot.rollback_blocked
                        "
                        data-test="rollback-snapshot"
                        @click="startRollback(snapshot)"
                    >
                        <RotateCcw class="h-4 w-4" />
                        {{ $t('Roll back') }}
                    </Button>
                    <DeletePrompt
                        v-if="!disabled && !busy"
                        :submit="(finish) => remove(snapshot.id, finish)"
                        :name="snapshot.label ?? $t('No label')"
                        description="The snapshot is deleted from Proxmox. The server itself does not change."
                    />
                </span>
            </li>
        </ul>
        <p
            v-else-if="!snapshots.unavailable"
            class="text-sm text-muted-foreground"
        >
            {{ $t('No snapshots yet.') }}
        </p>

        <FormDialog
            v-model:open="taking"
            title="Take snapshot"
            description="The server keeps running. Taking it may slow the server down for a moment."
            submit-label="Take snapshot"
            :processing="takeForm.processing"
            @submit="take"
        >
            <FormField
                label="Label"
                for="snapshot_label"
                :error="takeForm.errors.label"
                hint="Optional, e.g. Before the PHP upgrade."
            >
                <Input
                    id="snapshot_label"
                    v-model="takeForm.label"
                    maxlength="64"
                />
            </FormField>
        </FormDialog>

        <FormDialog
            v-model:open="rollbackOpen"
            title="Roll back to snapshot"
            description="Everything written to the disk since the snapshot is lost, and apps installed since are removed. The root password becomes the one of that time."
            submit-label="Roll back"
            :processing="rollbackForm.processing"
            destructive
            :submit-disabled="
                !confirmsHostname(rollbackForm.confirm_hostname, hostname)
            "
            @submit="rollback"
        >
            <p v-if="rollingBack" class="text-sm">
                {{
                    $t('Snapshot: :label (:time)', {
                        label: rollingBack.label ?? $t('No label'),
                        time: formatDateTime(rollingBack.created_at),
                    })
                }}
            </p>
            <HostnameConfirmField
                id="snapshot_confirm_hostname"
                v-model="rollbackForm.confirm_hostname"
                :hostname="hostname"
                :error="rollbackForm.errors.confirm_hostname"
            />
        </FormDialog>
    </section>
</template>
