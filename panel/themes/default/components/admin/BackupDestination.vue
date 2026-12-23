<script setup lang="ts">
import {
    useBackupDestination,
    type BackupDestination,
} from '@proxmotion/theme-sdk';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
const props = defineProps<{
    storage?: number;
    /** Whether the storage is a Proxmox Backup Server. */
    pbs?: boolean;
    reader?: string;
    target?: BackupDestination;
    google?: boolean;
}>();
const { show, open, editing, save, form, pending, test } = useBackupDestination(
    props.storage,
    props.pbs,
);
</script>
<template>
    <Button size="sm" variant="outline" @click="show(target)">{{
        storage
            ? $t('Backup reader')
            : target
              ? $t('Edit')
              : $t('Add backup target')
    }}</Button>
    <template v-if="storage && reader && reader !== 'none'">
        <span class="mx-2 text-xs">{{ reader }}</span>
        <Button size="sm" variant="ghost" :disabled="!!pending" @click="test"
            ><Spinner v-if="pending" />{{ $t('Test') }}</Button
        >
    </template>
    <FormDialog
        v-model:open="open"
        :title="storage ? 'Backup reader' : 'Backup target'"
        :processing="form.processing"
        @submit="save"
    >
        <template v-if="!storage">
            <FormField label="Name" :error="form.errors.name"
                ><Input v-model="form.name" required
            /></FormField>
            <FormField
                label="Retention in days"
                hint="Leave empty to keep exports indefinitely."
                :error="form.errors.retention_days"
                ><Input
                    v-model="form.retention_days"
                    type="number"
                    min="1"
                    max="3650"
            /></FormField>
            <label
                ><input v-model="form.is_active" type="checkbox" />
                {{ $t('Active') }}</label
            >
            <label
                ><input v-model="form.customers" type="checkbox" />
                {{ $t('Allow customer exports on selected packages') }}</label
            >
        </template>
        <template v-if="!editing">
            <FormField label="Type" :error="form.errors.type">
                <select
                    v-model="form.type"
                    class="rounded-md border bg-background p-2"
                >
                    <option v-if="storage" value="none">
                        {{ $t('Disabled') }}
                    </option>
                    <option v-if="pbs" value="pbs">
                        Proxmox Backup Server
                    </option>
                    <template v-else>
                        <option v-if="storage" value="mount">
                            {{ $t('Read-only mount') }}
                        </option>
                        <option v-else value="s3">S3</option>
                        <option value="sftp">SFTP</option>
                        <option value="smb">
                            {{ $t('Windows or NAS share (SMB)') }}
                        </option>
                        <option v-if="!storage" value="google">
                            Google Drive
                        </option>
                    </template>
                </select>
            </FormField>
            <p
                v-if="form.type === 'google'"
                class="text-sm text-muted-foreground"
            >
                {{
                    google
                        ? $t(
                              'Copies go to the folder Proxmotion server backups of the Google account connected on Panel settings. They are not encrypted by the panel.',
                          )
                        : $t(
                              'An Owner has to sign in to Google on Panel settings first.',
                          )
                }}
            </p>
            <template v-if="form.type === 's3'">
                <FormField label="S3 endpoint" :error="form.errors.endpoint"
                    ><Input v-model="form.endpoint" type="url" required
                /></FormField>
                <label
                    ><input v-model="form.allow_http" type="checkbox" />
                    {{ $t('Allow HTTP without transport encryption') }}</label
                >
                <FormField label="Region" :error="form.errors.region"
                    ><Input v-model="form.region" required
                /></FormField>
                <FormField label="Bucket" :error="form.errors.bucket"
                    ><Input v-model="form.bucket" required
                /></FormField>
                <FormField label="Access key" :error="form.errors.key"
                    ><Input v-model="form.key" autocomplete="off" required
                /></FormField>
                <FormField label="Secret key" :error="form.errors.secret"
                    ><Input
                        v-model="form.secret"
                        type="password"
                        autocomplete="new-password"
                        required
                /></FormField>
            </template>
            <template v-if="form.type === 'pbs'">
                <FormField
                    label="Server"
                    hint="The address of the Proxmox Backup Server itself."
                    :error="form.errors.host"
                    ><Input v-model="form.host" required
                /></FormField>
                <FormField label="Port" :error="form.errors.port"
                    ><Input v-model.number="form.port" type="number" required
                /></FormField>
                <FormField label="Datastore" :error="form.errors.datastore"
                    ><Input v-model="form.datastore" required
                /></FormField>
                <FormField
                    label="Namespace"
                    hint="As in the storage's settings on Proxmox VE. Empty for the root namespace."
                    :error="form.errors.namespace"
                    ><Input v-model="form.namespace"
                /></FormField>
                <FormField
                    label="API token ID"
                    hint="A token of Proxmox Backup Server with the role DatastoreReader on this datastore, e.g. panel@pbs!download."
                    :error="form.errors.username"
                    ><Input v-model="form.username" autocomplete="off" required
                /></FormField>
                <FormField
                    label="API token secret"
                    :error="form.errors.password"
                    ><Input
                        v-model="form.password"
                        type="password"
                        autocomplete="new-password"
                        required
                /></FormField>
                <FormField
                    label="Certificate fingerprint (SHA-256)"
                    hint="On the dashboard of Proxmox Backup Server under Show Fingerprint. A new certificate needs the new one here."
                    :error="form.errors.fingerprint"
                    ><Input v-model="form.fingerprint" required
                /></FormField>
            </template>
            <template v-if="form.type === 'smb'">
                <FormField
                    label="Server"
                    hint="A Windows server or a NAS such as QNAP or Synology, on port 445."
                    :error="form.errors.host"
                    ><Input v-model="form.host" required
                /></FormField>
                <FormField label="Share" :error="form.errors.share"
                    ><Input v-model="form.share" required
                /></FormField>
                <FormField
                    label="Folder"
                    :hint="
                        storage
                            ? 'The folder that contains dump. Leave it empty for the share itself.'
                            : 'It has to exist on the share. Leave it empty for the share itself.'
                    "
                    :error="form.errors.base"
                    ><Input v-model="form.base"
                /></FormField>
                <FormField
                    label="Domain"
                    hint="Only for accounts of a Windows domain."
                    :error="form.errors.domain"
                    ><Input v-model="form.domain"
                /></FormField>
                <FormField label="Username" :error="form.errors.username"
                    ><Input v-model="form.username" autocomplete="off" required
                /></FormField>
                <FormField label="Password" :error="form.errors.password"
                    ><Input
                        v-model="form.password"
                        type="password"
                        autocomplete="new-password"
                        required
                /></FormField>
            </template>
            <FormField
                v-if="form.type === 'mount' || form.type === 'sftp'"
                label="Absolute base directory"
                :error="form.errors.base"
                ><Input v-model="form.base" required
            /></FormField>
            <template v-if="form.type === 'sftp'">
                <FormField label="SFTP host" :error="form.errors.host"
                    ><Input v-model="form.host" required
                /></FormField>
                <FormField label="Port" :error="form.errors.port"
                    ><Input v-model.number="form.port" type="number" required
                /></FormField>
                <FormField label="Username" :error="form.errors.username"
                    ><Input v-model="form.username" required
                /></FormField>
                <FormField
                    label="SHA256 host key fingerprint"
                    :error="form.errors.fingerprint"
                    ><Input v-model="form.fingerprint" required
                /></FormField>
                <FormField label="Password" :error="form.errors.password"
                    ><Input
                        v-model="form.password"
                        type="password"
                        autocomplete="new-password"
                /></FormField>
                <FormField
                    label="Private key"
                    hint="Supply a password or a private key."
                    :error="form.errors.private_key"
                >
                    <textarea
                        v-model="form.private_key"
                        autocomplete="off"
                        class="rounded-md border p-2 font-mono text-xs"
                    />
                </FormField>
            </template>
        </template>
    </FormDialog>
</template>
