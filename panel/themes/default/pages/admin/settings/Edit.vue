<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Mail, Save } from '@lucide/vue';
import BrandingImageField from '@/components/admin/BrandingImageField.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    useModuleLinks,
    screenLinks,
    useMaintenanceControl,
    usePanelSettings,
    type PanelSettingsProps as Props,
} from '@proxmotion/theme-sdk';

/**
 * One page of Panel settings (docs/adr/0038), opened from its entry under
 * Panel settings in the menu. A setting never saved here follows its .env
 * variable; once saved, the value here wins. Security and deployment
 * settings stay in .env and are only shown.
 */
const props = defineProps<Props>();
const {
    keyboardOptions: CONSOLE_KEYBOARDS,
    foreground,
    current,
    form,
    branding,
    brandColorValid,
    brandColorPicker,
    brandColorLowContrast,
    brandColorStatus,
    sendingTest,
    sendTestEmail,
    mailerDelivers,
    countedOptions,
    trafficActionOptions,
    suspendModeOptions,
    timezoneOptions,
    usageActionOptions,
    submit,
    passwordCharacterOptions,
    passwordExampleText,
    passwordSkipsCloudInit,
    panelBackupScheduleOptions,
    panelBackupTargetLabels,
    chatLabels,
    togglePanelBackupTarget,
    sectionClass,
} = usePanelSettings(props);
const {
    state,
    active,
    canManage,
    zone,
    explanation,
    open,
    form: maintenance,
    start,
} = useMaintenanceControl();
const moduleLinks = useModuleLinks();
</script>

<template>
    <Head :title="current.title" />

    <div class="flex flex-col gap-6 px-4 pt-4">
        <nav
            v-if="moduleLinks.length"
            :aria-label="$t('Modules')"
            class="flex flex-wrap gap-2"
        >
            <Link
                v-for="link in moduleLinks"
                :key="link.href"
                :href="link.href"
                class="rounded-md border px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted"
                >{{ link.title }}</Link
            >
        </nav>
        <Heading :title="current.title" :description="current.description" />
        <section
            v-if="category === 'general' && (canManage || active)"
            :class="sectionClass"
        >
            <Heading
                variant="small"
                title="Customer maintenance"
                description="Pause customer operations across all billing systems."
            />
            <p
                v-if="active"
                class="text-sm [overflow-wrap:anywhere] whitespace-pre-wrap"
            >
                {{ state?.message ?? $t('Customer maintenance is active') }}
            </p>
            <Button
                v-else
                type="button"
                variant="outline"
                class="self-start"
                @click="open = true"
            >
                {{ $t('Start maintenance') }}
            </Button>
            <FormDialog
                v-if="canManage && !active"
                v-model:open="open"
                title="Start customer maintenance?"
                submit-label="Start maintenance"
                :processing="maintenance.processing"
                @submit="start"
            >
                <p class="text-sm">{{ explanation }}</p>
                <FormField
                    label="Message for customers (optional)"
                    for="maintenance-message"
                    :error="maintenance.errors.message"
                >
                    <textarea
                        id="maintenance-message"
                        v-model="maintenance.message"
                        rows="3"
                        maxlength="500"
                        class="w-full rounded-md border border-input p-2 text-sm"
                    />
                </FormField>
                <FormField
                    label="End time (optional)"
                    for="maintenance-until"
                    :error="maintenance.errors.until"
                >
                    <Input
                        id="maintenance-until"
                        v-model="maintenance.until"
                        type="datetime-local"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Panel time zone is :zone. Leave blank to end manually.',
                                { zone },
                            )
                        }}
                    </p>
                </FormField>
            </FormDialog>
        </section>
    </div>

    <form class="flex flex-col gap-6 p-4" @submit.prevent="submit">
        <p
            v-if="unsaved.length > 0"
            class="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
            data-test="settings-unsaved"
        >
            {{
                $t(
                    'Some of these values still come from .env or the defaults. Once you save this page, the values here are used and the .env variables are ignored.',
                )
            }}
        </p>

        <template v-if="category === 'servers'">
            <section :class="sectionClass" data-test="settings-power">
                <Heading
                    variant="small"
                    title="Suspending and shutting down"
                    description="A suspension by a billing system, an administrator or a usage limit, and the Shutdown button."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Suspended servers are"
                        for="suspend_mode"
                        :error="form.errors.suspend_mode"
                        :hint="
                            form.suspend_mode === 'pause'
                                ? 'A paused server keeps its memory on the node while it is suspended, and must be unsuspended before it can be moved. Containers are always shut down.'
                                : 'Unsuspending starts the server again.'
                        "
                    >
                        <NativeSelect
                            id="suspend_mode"
                            v-model="form.suspend_mode"
                            :options="suspendModeOptions"
                        />
                    </FormField>
                    <FormField
                        label="Shutdown timeout (seconds)"
                        for="shutdown_timeout_seconds"
                        :error="form.errors.shutdown_timeout_seconds"
                        hint="A shutdown asks the operating system first; when it is still running after this time, its power is cut."
                    >
                        <Input
                            id="shutdown_timeout_seconds"
                            v-model.number="form.shutdown_timeout_seconds"
                            type="number"
                            min="10"
                            max="3600"
                        />
                    </FormField>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-provisioning">
                <Heading
                    variant="small"
                    title="Creating and reinstalling servers"
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Lowest VMID of new servers"
                        for="min_vmid"
                        :error="form.errors.min_vmid"
                        hint="0: Proxmox's next free ID. A higher value keeps new servers apart from VMs managed by hand."
                    >
                        <Input
                            id="min_vmid"
                            v-model.number="form.min_vmid"
                            type="number"
                            min="0"
                        />
                    </FormField>
                    <FormField
                        label="Time limit of a creation or reinstall (minutes)"
                        for="provisioning_deadline_minutes"
                        :error="form.errors.provisioning_deadline_minutes"
                        hint="All waits included, e.g. Windows setup."
                    >
                        <Input
                            id="provisioning_deadline_minutes"
                            v-model.number="form.provisioning_deadline_minutes"
                            type="number"
                            min="15"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="DNS name checked from inside"
                        for="verify_dns_name"
                        :error="form.errors.verify_dns_name"
                        hint="After a creation or reinstall the server checks that this name resolves. Empty: DNS is not checked."
                    >
                        <Input
                            id="verify_dns_name"
                            v-model="form.verify_dns_name"
                            class="font-mono"
                            placeholder="example.com"
                            autocomplete="off"
                        />
                    </FormField>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-passwords">
                <Heading
                    variant="small"
                    title="Generated passwords"
                    description="Used when the panel makes up a root password: a new server ordered without one, a reinstall, a reset without a chosen password. A password you or a billing system chose is kept as it is."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Random part length"
                        for="password_length"
                        :error="form.errors.password_length"
                        hint="12 to 64 characters."
                    >
                        <Input
                            id="password_length"
                            v-model.number="form.password_length"
                            type="number"
                            min="12"
                            max="64"
                        />
                    </FormField>
                    <FormField
                        label="Characters"
                        for="password_characters"
                        :error="form.errors.password_characters"
                        hint="Windows needs three kinds of characters in a password. With letters and digits only, add a symbol or a capital letter to the prefix or suffix."
                    >
                        <NativeSelect
                            id="password_characters"
                            v-model="form.password_characters"
                            :options="passwordCharacterOptions"
                        />
                    </FormField>
                    <FormField
                        label="Prefix"
                        for="password_prefix"
                        :error="form.errors.password_prefix"
                        hint="Letters, digits and ! @ # % + = . , : _ - only. Up to 32."
                    >
                        <Input
                            id="password_prefix"
                            v-model="form.password_prefix"
                            class="font-mono"
                            autocomplete="off"
                        />
                    </FormField>
                    <FormField
                        label="Suffix"
                        for="password_suffix"
                        :error="form.errors.password_suffix"
                        hint="The same characters as the prefix. Up to 32."
                    >
                        <Input
                            id="password_suffix"
                            v-model="form.password_suffix"
                            class="font-mono"
                            autocomplete="off"
                        />
                    </FormField>
                </div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Example') }}:
                    <span
                        class="font-mono text-foreground"
                        data-test="password-example"
                        >{{ passwordExampleText ?? '—' }}</span
                    >
                </p>
                <p
                    v-if="passwordSkipsCloudInit"
                    class="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground"
                    data-test="password-cloud-init"
                >
                    {{
                        $t(
                            "Passwords in this format do not fit Cloudbase-Init's user data: Windows servers get a temporary password first, which the guest agent replaces once Windows setup has finished. Start the prefix with a letter and leave out colons so that Cloudbase-Init sets them directly.",
                        )
                    }}
                </p>
            </section>

            <section :class="sectionClass" data-test="settings-ssh-keys">
                <Heading
                    variant="small"
                    title="SSH keys"
                    description="Keys that can log in as root (Administrator on Windows), given when a server is created or reinstalled and changed on its SSH keys tab, also through billing systems."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Most keys per server"
                        for="ssh_keys_max"
                        :error="form.errors.ssh_keys_max"
                        hint="1 to 100. Together the keys may be at most 20 KB, so the guest agent can write them at once. Servers keep the keys they have when this is lowered."
                    >
                        <Input
                            id="ssh_keys_max"
                            v-model.number="form.ssh_keys_max"
                            type="number"
                            min="1"
                            max="100"
                        />
                    </FormField>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-moves">
                <Heading
                    variant="small"
                    title="Moving servers"
                    description="Moves to another node of the same cluster are always offered."
                />
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        id="cross_cluster_moves"
                        :model-value="form.cross_cluster_moves"
                        @update:model-value="
                            (checked) =>
                                (form.cross_cluster_moves = checked === true)
                        "
                    />
                    <span class="grid gap-1">
                        <span class="font-medium">{{
                            $t('Allow moves to other clusters and locations')
                        }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            $t(
                                "These use Proxmox's remote migration, which Proxmox still calls experimental. Try it on a test server first. The target cluster also needs an incoming move token.",
                            )
                        }}</span>
                    </span>
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Time limit of a move (minutes)"
                        for="move_deadline_minutes"
                        :error="form.errors.move_deadline_minutes"
                        hint="Copying disks to another cluster can take hours."
                    >
                        <Input
                            id="move_deadline_minutes"
                            v-model.number="form.move_deadline_minutes"
                            type="number"
                            min="30"
                            max="10080"
                        />
                    </FormField>
                    <FormField
                        label="Bandwidth limit of a move (KiB/s)"
                        for="move_bwlimit_kib"
                        :error="form.errors.move_bwlimit_kib"
                        hint="Empty: Proxmox's own migration limit."
                    >
                        <Input
                            id="move_bwlimit_kib"
                            v-model.number="form.move_bwlimit_kib"
                            type="number"
                            min="1"
                        />
                    </FormField>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-terminated">
                <Heading
                    variant="small"
                    title="Terminated servers"
                    description="How long terminated servers stay in the server list. Only the list changes: their page, tasks, backups and audit log are kept, and links to them keep working."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="List terminated servers for (days)"
                        for="terminated_listed_days"
                        :error="form.errors.terminated_listed_days"
                        hint="0: always. Older terminated servers leave the server list; their page, tasks and audit log are kept."
                    >
                        <Input
                            id="terminated_listed_days"
                            v-model.number="form.terminated_listed_days"
                            type="number"
                            min="0"
                            max="3650"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'backups'">
            <section :class="sectionClass" data-test="settings-backup-window">
                <Heading
                    variant="small"
                    title="Scheduled backups"
                    description="Packages and servers with a daily, weekly or monthly backup schedule are backed up in this window, spread over its first half. A server that is busy is tried again until the window ends."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Backup window starts"
                        for="backup_window_start"
                        :error="form.errors.backup_window_start"
                        hint="In the panel's time zone."
                    >
                        <Input
                            id="backup_window_start"
                            v-model="form.backup_window_start"
                            type="time"
                        />
                    </FormField>
                    <FormField
                        label="Backup window ends"
                        for="backup_window_end"
                        :error="form.errors.backup_window_end"
                        hint="Before the start: the window ends on the next day. No scheduled backup starts after it."
                    >
                        <Input
                            id="backup_window_end"
                            v-model="form.backup_window_end"
                            type="time"
                        />
                    </FormField>
                    <FormField
                        label="Backups at once per node"
                        for="backups_per_node"
                        :error="form.errors.backups_per_node"
                        hint="Manual backups count too."
                    >
                        <Input
                            id="backups_per_node"
                            v-model.number="form.backups_per_node"
                            type="number"
                            min="1"
                            max="20"
                        />
                    </FormField>
                    <FormField
                        label="Backups at once per backup storage"
                        for="backups_per_storage"
                        :error="form.errors.backups_per_storage"
                    >
                        <Input
                            id="backups_per_storage"
                            v-model.number="form.backups_per_storage"
                            type="number"
                            min="1"
                            max="50"
                        />
                    </FormField>
                </div>
            </section>
            <section :class="sectionClass" data-test="settings-backups">
                <Heading variant="small" title="Server backups" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Time limit of a backup or restore (minutes)"
                        for="backup_deadline_minutes"
                        :error="form.errors.backup_deadline_minutes"
                        hint="Backing up a large server can take hours."
                    >
                        <Input
                            id="backup_deadline_minutes"
                            v-model.number="form.backup_deadline_minutes"
                            type="number"
                            min="30"
                            max="2880"
                        />
                    </FormField>
                    <FormField
                        label="Simultaneous backup downloads"
                        for="backup_downloads"
                        :error="form.errors.backup_downloads"
                    >
                        <Input
                            id="backup_downloads"
                            v-model.number="form.backup_downloads"
                            type="number"
                            min="1"
                            max="50"
                        />
                    </FormField>
                    <FormField
                        label="Address for downloads"
                        for="download_url"
                        :error="form.errors.download_url"
                        hint="A host name of its own for customers' download links. It has to lead to this panel and serves only downloads. Empty: the panel's address."
                    >
                        <Input
                            id="download_url"
                            v-model="form.download_url"
                            placeholder="https://mirror.example.com"
                        />
                    </FormField>
                    <FormField
                        label="Keep backups of terminated servers (days)"
                        for="backups_keep_terminated_days"
                        :error="form.errors.backups_keep_terminated_days"
                        hint="0: deleted with the server. Otherwise they stay listed under the terminated server until then."
                    >
                        <Input
                            id="backups_keep_terminated_days"
                            v-model.number="form.backups_keep_terminated_days"
                            type="number"
                            min="0"
                            max="365"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'backups'">
            <Notice
                v-if="!environment.panel_backup_key"
                tone="warning"
                data-test="settings-panel-backup-key"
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
            <section :class="sectionClass" data-test="settings-panel-backups">
                <Heading
                    variant="small"
                    title="Scheduled panel backups"
                    description="Backups of the panel's own database, branding and theme packages, encrypted with PROXMOTION_BACKUP_KEY. Keep that key and APP_KEY outside this server: without them no backup can be restored."
                />
                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField
                        label="Schedule"
                        for="panel_backup_schedule"
                        :error="form.errors.panel_backup_schedule"
                    >
                        <NativeSelect
                            id="panel_backup_schedule"
                            v-model="form.panel_backup_schedule"
                            :options="panelBackupScheduleOptions"
                        />
                    </FormField>
                    <FormField
                        label="Time"
                        for="panel_backup_time"
                        :error="form.errors.panel_backup_time"
                        hint="In the panel's time zone."
                    >
                        <Input
                            id="panel_backup_time"
                            v-model="form.panel_backup_time"
                            type="time"
                        />
                    </FormField>
                    <FormField
                        label="Scheduled backups kept"
                        for="panel_backup_keep"
                        :error="form.errors.panel_backup_keep"
                        hint="Older ones are deleted, here and on the remote targets. Manual backups stay until deleted."
                    >
                        <Input
                            id="panel_backup_keep"
                            v-model.number="form.panel_backup_keep"
                            type="number"
                            min="1"
                            max="365"
                        />
                    </FormField>
                </div>
            </section>
            <section
                :class="sectionClass"
                data-test="settings-panel-backup-targets"
            >
                <Heading
                    variant="small"
                    title="Remote copies"
                    description="Every backup is kept on this server. Ticked targets also get a copy. Owners set up their addresses and credentials."
                />
                <label
                    v-for="(label, target) in panelBackupTargetLabels"
                    :key="target"
                    class="flex items-center gap-2 text-sm"
                >
                    <Checkbox
                        :model-value="
                            form.panel_backup_targets.includes(target)
                        "
                        :disabled="
                            !environment.panel_backup_targets.includes(target)
                        "
                        @update:model-value="
                            (value) =>
                                togglePanelBackupTarget(target, value === true)
                        "
                    />
                    {{ $t(label) }}
                    <StatusBadge
                        v-if="
                            !environment.panel_backup_targets.includes(target)
                        "
                        label="Not set up yet"
                        tone="neutral"
                    />
                    <Button
                        v-if="environment.can_connect"
                        variant="outline"
                        size="sm"
                        class="ml-auto"
                        as-child
                    >
                        <Link :href="screenLinks.connection(target)">{{
                            $t('Set it up')
                        }}</Link>
                    </Button>
                </label>
                <p
                    v-if="form.errors.panel_backup_targets"
                    class="text-sm text-destructive"
                >
                    {{ form.errors.panel_backup_targets }}
                </p>
            </section>
            <section
                v-if="fields.includes('panel_backup_email')"
                :class="sectionClass"
            >
                <Heading
                    variant="small"
                    title="Panel backups by email"
                    description="Send the encrypted database and files after each verified manual or scheduled backup. Leave the address empty to turn this off."
                />
                <Notice v-if="!environment.panel_backup_mailer" tone="warning">
                    {{
                        $t(
                            'Backup email requires SMTP or sendmail. With the log mailer no mail leaves the panel.',
                        )
                    }}
                </Notice>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Backup recipient"
                        for="panel_backup_email"
                        :error="form.errors.panel_backup_email"
                    >
                        <Input
                            id="panel_backup_email"
                            v-model="form.panel_backup_email"
                            type="email"
                            maxlength="254"
                            autocomplete="off"
                        />
                    </FormField>
                    <FormField
                        label="Maximum archive size (MiB)"
                        for="panel_backup_email_max_mb"
                        hint="Base64 adds about a third. Larger archives get one notice without an attachment."
                        :error="form.errors.panel_backup_email_max_mb"
                    >
                        <Input
                            id="panel_backup_email_max_mb"
                            v-model.number="form.panel_backup_email_max_mb"
                            type="number"
                            min="1"
                            max="50"
                            required
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'security'">
            <section :class="sectionClass" data-test="settings-access">
                <Heading
                    variant="small"
                    title="Panel access"
                    description="Only these addresses can open the panel, its sign-in page included. Leave it empty to open it from everywhere. The billing API and customers' consoles are not affected."
                />
                <FormField
                    label="Allowed networks"
                    for="panel_networks"
                    :error="form.errors.panel_networks"
                    hint="One address or CIDR per line. Changing it asks for your password."
                >
                    <textarea
                        id="panel_networks"
                        v-model="form.panel_networks"
                        rows="4"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                        placeholder="203.0.113.0/24"
                    />
                </FormField>
                <FormField
                    label="Sign out after (minutes)"
                    for="session_lifetime_minutes"
                    :error="form.errors.session_lifetime_minutes"
                    :hint="
                        environment.can_connect
                            ? 'An administrator who does nothing for this long signs in again. 5 to 10080.'
                            : 'Only Owners may change this.'
                    "
                    class="max-w-xs"
                >
                    <Input
                        id="session_lifetime_minutes"
                        :disabled="!environment.can_connect"
                        v-model.number="form.session_lifetime_minutes"
                        type="number"
                        min="5"
                        max="10080"
                    />
                </FormField>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            "Your address now: :address. If it is your proxy's address, set TRUSTED_PROXIES first. Locked out? Run :command on the server.",
                            {
                                address: environment.your_address,
                                command: 'php artisan panel:networks --clear',
                            },
                        )
                    }}
                </p>
            </section>
            <section :class="sectionClass" data-test="settings-isolation">
                <Heading
                    variant="small"
                    title="Protected networks"
                    description="Servers of every location cannot open connections to these networks, e.g. the panel's own address. Each location can add its own; the Proxmox nodes are always protected."
                />
                <FormField
                    label="Networks"
                    for="protected_networks"
                    :error="form.errors.protected_networks"
                    hint="One address or CIDR per line. Applied to a server's firewall at its next firewall change."
                >
                    <textarea
                        id="protected_networks"
                        v-model="form.protected_networks"
                        rows="4"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                        placeholder="198.51.100.0/24"
                    />
                </FormField>
            </section>
        </template>

        <template v-if="category === 'usage'">
            <section :class="sectionClass" data-test="settings-usage">
                <Heading
                    variant="small"
                    title="Traffic quotas"
                    description="Traffic is counted every 5 minutes. A server's quota comes from its package or its own resources; empty means unlimited."
                />
                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField
                        label="Traffic resets on day"
                        for="traffic_reset_day"
                        :error="form.errors.traffic_reset_day"
                        hint="Of every month, at midnight in the panel's time zone (1–28)."
                    >
                        <Input
                            id="traffic_reset_day"
                            v-model.number="form.traffic_reset_day"
                            type="number"
                            min="1"
                            max="28"
                        />
                    </FormField>
                    <FormField
                        label="Traffic that counts"
                        for="traffic_counted"
                        :error="form.errors.traffic_counted"
                    >
                        <NativeSelect
                            id="traffic_counted"
                            v-model="form.traffic_counted"
                            :options="countedOptions"
                        />
                    </FormField>
                    <FormField
                        label="When a server is over its quota"
                        for="traffic_action"
                        :error="form.errors.traffic_action"
                        hint="A server suspended over its quota is unsuspended when the next month starts or its quota is raised."
                    >
                        <NativeSelect
                            id="traffic_action"
                            v-model="form.traffic_action"
                            :options="trafficActionOptions"
                        />
                    </FormField>
                    <FormField
                        v-if="form.traffic_action === 'throttle'"
                        label="Port speed over the quota (Mbps)"
                        for="traffic_throttle_mbps"
                        :error="form.errors.traffic_throttle_mbps"
                        hint="The server stays online with unlimited traffic at this speed until the next month starts or its quota is raised. Packages may have their own."
                    >
                        <Input
                            id="traffic_throttle_mbps"
                            v-model.number="form.traffic_throttle_mbps"
                            type="number"
                            min="1"
                        />
                    </FormField>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-limits">
                <Heading
                    variant="small"
                    title="Usage limits"
                    description="A server whose average over the time window reaches a limit is over it. Leave a limit empty to turn it off."
                />
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <FormField
                        label="CPU (%)"
                        for="usage_cpu_percent"
                        :error="form.errors.usage_cpu_percent"
                        hint="Of the server's own vCPUs."
                    >
                        <Input
                            id="usage_cpu_percent"
                            v-model.number="form.usage_cpu_percent"
                            type="number"
                            min="1"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="Memory (%)"
                        for="usage_memory_percent"
                        :error="form.errors.usage_memory_percent"
                        hint="Without the balloon driver Proxmox reports what QEMU holds, which stays near the server's memory."
                    >
                        <Input
                            id="usage_memory_percent"
                            v-model.number="form.usage_memory_percent"
                            type="number"
                            min="1"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="Disk I/O (MB/s)"
                        for="usage_disk_mb_s"
                        :error="form.errors.usage_disk_mb_s"
                        hint="Read and write together."
                    >
                        <Input
                            id="usage_disk_mb_s"
                            v-model.number="form.usage_disk_mb_s"
                            type="number"
                            min="1"
                        />
                    </FormField>
                    <FormField
                        label="Network (Mbps)"
                        for="usage_network_mbps"
                        :error="form.errors.usage_network_mbps"
                        hint="Incoming and outgoing together."
                    >
                        <Input
                            id="usage_network_mbps"
                            v-model.number="form.usage_network_mbps"
                            type="number"
                            min="1"
                        />
                    </FormField>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Time window (minutes)"
                        for="usage_window_minutes"
                        :error="form.errors.usage_window_minutes"
                        hint="How long the average must stay at or above a limit."
                    >
                        <Input
                            id="usage_window_minutes"
                            v-model.number="form.usage_window_minutes"
                            type="number"
                            min="15"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="When a server is over a limit"
                        for="usage_action"
                        :error="form.errors.usage_action"
                        hint="A stopped server may be started again by its customer. A suspended one stays suspended until you or the billing system unsuspend it."
                    >
                        <NativeSelect
                            id="usage_action"
                            v-model="form.usage_action"
                            :options="usageActionOptions"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'general'">
            <section :class="sectionClass" data-test="settings-internet">
                <Heading
                    variant="small"
                    title="Time and updates"
                    description="What the panel asks on the internet by itself."
                />
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        id="update_checks"
                        :model-value="form.update_checks"
                        @update:model-value="
                            (checked) => (form.update_checks = checked === true)
                        "
                    />
                    <span class="grid gap-1">
                        <span class="font-medium">{{
                            $t('Look for new versions every day')
                        }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            $t(
                                'Nothing is installed by itself. You can always check by hand on Updates.',
                            )
                        }}</span>
                    </span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        id="internet_time"
                        :disabled="!environment.can_connect"
                        :model-value="form.internet_time"
                        @update:model-value="
                            (checked) => (form.internet_time = checked === true)
                        "
                    />
                    <span class="grid gap-1">
                        <span class="font-medium">{{
                            $t('Correct the time with internet time')
                        }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            $t(
                                "The panel keeps the right time even when this server's clock is wrong.",
                            )
                        }}</span>
                    </span>
                </label>
                <FormField
                    v-if="form.internet_time"
                    label="Time sources"
                    for="time_sources"
                    :error="form.errors.time_sources"
                    :hint="
                        environment.can_connect
                            ? 'HTTPS addresses, one per line, 2 to 5. Two of them have to agree.'
                            : 'Only Owners may change this.'
                    "
                >
                    <textarea
                        id="time_sources"
                        :disabled="!environment.can_connect"
                        v-model="form.time_sources"
                        rows="3"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    />
                </FormField>
            </section>
            <section :class="sectionClass" data-test="settings-other">
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Time zone"
                        for="timezone"
                        :error="form.errors.timezone"
                        hint="Every date in the panel is shown in it, and the backup window and the traffic months follow it. It does not depend on this server's own time zone."
                    >
                        <NativeSelect
                            id="timezone"
                            v-model="form.timezone"
                            :options="timezoneOptions"
                        />
                    </FormField>
                    <FormField
                        label="Longest console session (minutes)"
                        for="console_max_minutes"
                        :error="form.errors.console_max_minutes"
                    >
                        <Input
                            id="console_max_minutes"
                            v-model.number="form.console_max_minutes"
                            type="number"
                            min="1"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="Idle console sessions close after (minutes)"
                        for="console_idle_minutes"
                        :error="form.errors.console_idle_minutes"
                    >
                        <Input
                            id="console_idle_minutes"
                            v-model.number="form.console_idle_minutes"
                            type="number"
                            min="1"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="Default console keyboard"
                        for="console_keyboard"
                        :error="form.errors.console_keyboard"
                        hint="Used when typing pasted text into a graphical console. Match the keyboard layout inside the guest."
                    >
                        <NativeSelect
                            id="console_keyboard"
                            v-model="form.console_keyboard"
                            :options="
                                CONSOLE_KEYBOARDS.map((option) => ({
                                    value: option.value,
                                    label: $t(option.label),
                                }))
                            "
                        />
                    </FormField>
                    <FormField
                        label="Report stopped servers after (minutes)"
                        for="drift_stopped_grace_minutes"
                        :error="form.errors.drift_stopped_grace_minutes"
                        hint="Customers may shut their servers down themselves, so a stopped active server is only reported after this long."
                    >
                        <Input
                            id="drift_stopped_grace_minutes"
                            v-model.number="form.drift_stopped_grace_minutes"
                            type="number"
                            min="0"
                            max="10080"
                        />
                    </FormField>
                    <FormField
                        label="Keep the activity log for (days)"
                        for="audit_retention_days"
                        :error="form.errors.audit_retention_days"
                        hint="Older entries are deleted once a day. Only Owners may change this."
                    >
                        <Input
                            id="audit_retention_days"
                            v-model.number="form.audit_retention_days"
                            type="number"
                            min="30"
                            max="3650"
                        />
                    </FormField>
                    <FormField
                        label="Keep details of errors for (days)"
                        for="error_sample_retention_days"
                        :error="form.errors.error_sample_retention_days"
                        hint="What each occurrence said. Only administrators who see every resource may change this."
                    >
                        <Input
                            id="error_sample_retention_days"
                            v-model.number="form.error_sample_retention_days"
                            type="number"
                            min="1"
                            max="365"
                        />
                    </FormField>
                    <FormField
                        label="Keep errors for (days)"
                        for="error_retention_days"
                        :error="form.errors.error_retention_days"
                        hint="Counted from when an error last happened. Only administrators who see every resource may change this."
                    >
                        <Input
                            id="error_retention_days"
                            v-model.number="form.error_retention_days"
                            type="number"
                            min="7"
                            max="730"
                        />
                    </FormField>
                    <FormField
                        label="Storage warning at (%)"
                        for="storage_warning_percent"
                        :error="form.errors.storage_warning_percent"
                        hint="A storage or a thin pool's metadata used at or above this is shown as a warning."
                    >
                        <Input
                            id="storage_warning_percent"
                            v-model.number="form.storage_warning_percent"
                            type="number"
                            min="50"
                            max="99"
                        />
                    </FormField>
                    <FormField
                        label="Storage critical at (%)"
                        for="storage_critical_percent"
                        :error="form.errors.storage_critical_percent"
                        hint="Must be above the warning."
                    >
                        <Input
                            id="storage_critical_percent"
                            v-model.number="form.storage_critical_percent"
                            type="number"
                            min="51"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="Documentation address"
                        for="docs_url"
                        :error="form.errors.docs_url"
                        hint="Where the full guides can be read, e.g. your fork. The Help page links to it."
                    >
                        <Input
                            id="docs_url"
                            v-model="form.docs_url"
                            type="url"
                            placeholder="https://"
                            autocomplete="off"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'monitoring'">
            <section :class="sectionClass" data-test="settings-monitoring">
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        id="component_checks"
                        :model-value="form.component_checks"
                        @update:model-value="
                            (checked) =>
                                (form.component_checks = checked === true)
                        "
                    />
                    {{
                        $t(
                            'Check for known vulnerabilities every 15 minutes and on demand. Send package names, ecosystems and versions to OSV.',
                        )
                    }}
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Read live figures every (seconds)"
                        for="dashboard_refresh_seconds"
                        :error="form.errors.dashboard_refresh_seconds"
                        hint="How often the nodes' CPU, memory, network and tasks are read from Proxmox for the dashboard."
                    >
                        <Input
                            id="dashboard_refresh_seconds"
                            v-model.number="form.dashboard_refresh_seconds"
                            type="number"
                            min="10"
                            max="300"
                        />
                    </FormField>
                    <FormField
                        label="I/O wait alert at (%)"
                        for="alert_iowait_percent"
                        :error="form.errors.alert_iowait_percent"
                        hint="A node whose I/O wait stays at or above this for 5 minutes is shown as an alert."
                    >
                        <Input
                            id="alert_iowait_percent"
                            v-model.number="form.alert_iowait_percent"
                            type="number"
                            min="5"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="Memory alert at (%)"
                        for="alert_memory_percent"
                        :error="form.errors.alert_memory_percent"
                        hint="A node whose memory in use reaches this is shown in the dashboard's alerts."
                    >
                        <Input
                            id="alert_memory_percent"
                            v-model.number="form.alert_memory_percent"
                            type="number"
                            min="50"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="IP pool alert at (%)"
                        for="alert_ip_pool_percent"
                        :error="form.errors.alert_ip_pool_percent"
                        hint="IPv4 addresses taken or reserved, of all pools. The bar turns amber at 80%."
                    >
                        <Input
                            id="alert_ip_pool_percent"
                            v-model.number="form.alert_ip_pool_percent"
                            type="number"
                            min="50"
                            max="100"
                        />
                    </FormField>
                    <FormField
                        label="Forecast alert within (days)"
                        for="alert_forecast_days"
                        :error="form.errors.alert_forecast_days"
                        hint="A node, storage or IP pool expected to be full within this many days is shown as an alert. 0 turns it off."
                    >
                        <Input
                            id="alert_forecast_days"
                            v-model.number="form.alert_forecast_days"
                            type="number"
                            min="0"
                            max="365"
                        />
                    </FormField>
                    <FormField
                        label="Read disks every (minutes)"
                        for="disk_read_minutes"
                        :error="form.errors.disk_read_minutes"
                        hint="SMART results and temperatures of physical disks. Proxmox runs smartctl for every disk, so not more often than every 10 minutes."
                    >
                        <Input
                            id="disk_read_minutes"
                            v-model.number="form.disk_read_minutes"
                            type="number"
                            min="10"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="Disk life warning at or below (%)"
                        for="disk_life_warning_percent"
                        :error="form.errors.disk_life_warning_percent"
                        hint="Proxmox's wearout is the rated life left: 98 means 98% left. SSDs and NVMe only."
                    >
                        <Input
                            id="disk_life_warning_percent"
                            v-model.number="form.disk_life_warning_percent"
                            type="number"
                            min="1"
                            max="99"
                        />
                    </FormField>
                    <FormField
                        label="Disk life critical at or below (%)"
                        for="disk_life_critical_percent"
                        :error="form.errors.disk_life_critical_percent"
                        hint="Must be below the warning."
                    >
                        <Input
                            id="disk_life_critical_percent"
                            v-model.number="form.disk_life_critical_percent"
                            type="number"
                            min="0"
                            max="98"
                        />
                    </FormField>
                    <FormField
                        label="Disk temperature warning at (°C)"
                        for="disk_temperature_warning"
                        :error="form.errors.disk_temperature_warning"
                        hint="A disk at or above this is shown as a warning."
                    >
                        <Input
                            id="disk_temperature_warning"
                            v-model.number="form.disk_temperature_warning"
                            type="number"
                            min="30"
                            max="99"
                        />
                    </FormField>
                    <FormField
                        label="Disk temperature critical at (°C)"
                        for="disk_temperature_critical"
                        :error="form.errors.disk_temperature_critical"
                        hint="Must be above the warning."
                    >
                        <Input
                            id="disk_temperature_critical"
                            v-model.number="form.disk_temperature_critical"
                            type="number"
                            min="31"
                            max="120"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'branding'">
            <section :class="sectionClass" data-test="settings-branding">
                <Heading
                    variant="small"
                    title="Name and colour"
                    description="Shown in the menu, page titles, emails and on the customer console."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Panel name"
                        for="brand_name"
                        :error="form.errors.brand_name"
                        hint="Empty: APP_NAME of .env."
                    >
                        <Input
                            id="brand_name"
                            v-model="form.brand_name"
                            maxlength="60"
                            autocomplete="off"
                        />
                    </FormField>
                    <FormField
                        label="Colour"
                        for="brand_color"
                        :error="form.errors.brand_color"
                        hint="Buttons, the menu's logo square and focus rings, as #rrggbb. Empty: the default black and white theme."
                    >
                        <div class="flex gap-2">
                            <input
                                v-model="brandColorPicker"
                                type="color"
                                class="h-9 w-12 shrink-0 cursor-pointer rounded-md border bg-transparent p-1"
                                :aria-label="$t('Pick a colour')"
                            />
                            <Input
                                id="brand_color"
                                v-model="form.brand_color"
                                class="font-mono"
                                placeholder="#2563eb"
                                maxlength="7"
                                autocomplete="off"
                            />
                        </div>
                    </FormField>
                </div>
                <div
                    v-if="brandColorValid"
                    class="flex flex-wrap items-center gap-3"
                    data-test="brand-color-preview"
                >
                    <span
                        class="inline-flex h-9 items-center rounded-md px-4 text-sm font-medium"
                        :style="{
                            backgroundColor: form.brand_color,
                            color: foreground(form.brand_color),
                        }"
                        >{{ $t('Save settings') }}</span
                    >
                    <span
                        class="inline-flex h-9 items-center rounded-md bg-neutral-950 px-3"
                    >
                        <span
                            class="inline-flex h-7 items-center rounded px-3 text-sm font-medium"
                            :style="{
                                backgroundColor: form.brand_color,
                                color: foreground(form.brand_color),
                            }"
                            >{{ $t('Dark mode') }}</span
                        >
                    </span>
                </div>
                <Notice
                    v-if="brandColorLowContrast.length > 0"
                    data-test="brand-color-contrast"
                >
                    {{
                        brandColorLowContrast.includes('light')
                            ? $t(
                                  'This colour hardly stands out from the white page background: buttons will be hard to see in light mode.',
                              )
                            : $t(
                                  'This colour hardly stands out from the dark page background: buttons will be hard to see in dark mode.',
                              )
                    }}
                </Notice>
                <Notice v-if="brandColorStatus" data-test="brand-color-status">
                    {{
                        brandColorStatus === 'warning'
                            ? $t(
                                  'This colour looks like the amber the panel uses for warnings: primary buttons may be taken for one.',
                              )
                            : $t(
                                  'This colour looks like the red the panel uses for errors and deleting: primary buttons may be taken for one.',
                              )
                    }}
                </Notice>
            </section>

            <section :class="sectionClass" data-test="settings-branding-images">
                <Heading
                    variant="small"
                    title="Logo and favicon"
                    description="PNG, JPEG or WebP. Uploaded at once, without saving the page."
                />
                <div class="grid gap-6 md:grid-cols-3">
                    <BrandingImageField
                        image="logo"
                        label="Logo"
                        hint="Square works best: shown at 32 pixels in the menu and on the sign-in page. Up to 1 MB and 2048 pixels."
                        :url="branding.logo_url"
                    />
                    <BrandingImageField
                        image="logo_dark"
                        label="Logo in dark mode"
                        hint="Optional, for a logo that does not show on a dark background."
                        :url="branding.logo_dark_url"
                        dark
                    />
                    <BrandingImageField
                        image="favicon"
                        label="Favicon"
                        hint="Square, 32 to 512 pixels, up to 256 KB. Also the icon of bookmarks on phones."
                        :url="branding.favicon_url"
                    />
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-support">
                <Heading
                    variant="small"
                    title="Support"
                    description="Customers see these on the console page, e.g. when their console link has expired. Your own support address or page, not the panel's."
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Support email"
                        for="support_email"
                        :error="form.errors.support_email"
                    >
                        <Input
                            id="support_email"
                            v-model="form.support_email"
                            type="email"
                            placeholder="support@example.com"
                            autocomplete="off"
                        />
                    </FormField>
                    <FormField
                        label="Support page"
                        for="support_url"
                        :error="form.errors.support_url"
                        hint="Linked instead of the email when both are set."
                    >
                        <Input
                            id="support_url"
                            v-model="form.support_url"
                            type="url"
                            placeholder="https://"
                            autocomplete="off"
                        />
                    </FormField>
                </div>
            </section>
        </template>

        <template v-if="category === 'security'">
            <section :class="sectionClass" data-test="settings-environment">
                <Heading
                    variant="small"
                    title="Set in .env only"
                    description="These protect the panel or depend on how it is installed, so they cannot be changed here."
                />
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <dt class="grid">
                            <span>{{
                                $t(
                                    'Two-factor authentication for administrators',
                                )
                            }}</span>
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >PROXMOTION_REQUIRE_ADMIN_2FA</span
                            >
                        </dt>
                        <dd>
                            <StatusBadge
                                v-if="environment.require_admin_two_factor"
                                tone="success"
                                label="Required"
                            />
                            <StatusBadge
                                v-else
                                tone="warning"
                                label="Not required"
                            />
                        </dd>
                    </div>
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <dt class="grid">
                            <span>{{ $t('Console proxy') }}</span>
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >CONSOLE_PROXY_SECRET</span
                            >
                        </dt>
                        <dd>
                            <StatusBadge
                                v-if="environment.console_proxy"
                                tone="success"
                                label="Set up"
                            />
                            <StatusBadge
                                v-else
                                tone="warning"
                                label="Not set up"
                            />
                        </dd>
                    </div>
                </dl>
            </section>
        </template>

        <template v-if="category === 'notifications'">
            <Notice v-if="!mailerDelivers" data-test="mailer-not-delivering">
                {{
                    $t(
                        'No mail server is set up: mail is written to the log, not sent. An Owner sets one up below.',
                    )
                }}
            </Notice>
            <section :class="sectionClass" data-test="settings-mail-server">
                <Heading
                    variant="small"
                    title="Mail server"
                    description="Password resets, notifications and backups by email leave the panel through this server."
                />
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <StatusBadge
                        :tone="mailerDelivers ? 'success' : 'warning'"
                        :label="environment.mailer"
                    />
                    <span class="font-mono text-xs">{{
                        environment.mail_from ?? '—'
                    }}</span>
                    <Button
                        v-if="environment.can_connect"
                        variant="outline"
                        size="sm"
                        class="ml-auto"
                        as-child
                    >
                        <Link :href="screenLinks.connection('mail')">{{
                            $t('Set it up')
                        }}</Link>
                    </Button>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-chats">
                <Heading
                    variant="small"
                    title="Telegram, Discord and webhook"
                    description="Send events and the activity log to a chat or to a receiver of your own. Each has its own choice of events and works without the email switch below."
                />
                <div
                    v-for="(label, chat) in chatLabels"
                    :key="chat"
                    class="flex flex-wrap items-center gap-2 text-sm"
                >
                    <span class="w-24 font-medium">{{ label }}</span>
                    <StatusBadge
                        :tone="environment.chats[chat] ? 'success' : 'neutral'"
                        :label="
                            environment.chats[chat] ? 'Set up' : 'Not set up'
                        "
                    />
                    <Button
                        v-if="environment.can_connect"
                        variant="outline"
                        size="sm"
                        class="ml-auto"
                        as-child
                    >
                        <Link
                            :href="screenLinks.connection(chat)"
                            :data-test="`chat-${chat}`"
                            >{{ $t('Set it up') }}</Link
                        >
                    </Button>
                </div>
            </section>

            <section :class="sectionClass" data-test="settings-notifications">
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        id="notifications_enabled"
                        :model-value="form.notifications_enabled"
                        @update:model-value="
                            (checked) =>
                                (form.notifications_enabled = checked === true)
                        "
                    />
                    <span class="grid gap-1">
                        <span class="font-medium">{{
                            $t('Send email notifications')
                        }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            $t(
                                'Each administrator chooses the events they get under Settings > Notifications. Mail goes through the mail server above.',
                            )
                        }}</span>
                    </span>
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Further recipients"
                        for="notification_recipients"
                        :error="form.errors.notification_recipients"
                        hint="One address per line, at most 10, e.g. a team mailbox. They get every event."
                    >
                        <textarea
                            id="notification_recipients"
                            v-model="form.notification_recipients"
                            rows="4"
                            class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                            placeholder="ops@example.com"
                        />
                    </FormField>
                    <FormField
                        label="Repeat notifications after (minutes)"
                        for="notification_throttle_minutes"
                        :error="form.errors.notification_throttle_minutes"
                        hint="Drift, unreachable clusters and failed webhooks are mailed once per this long for each cluster or endpoint."
                    >
                        <Input
                            id="notification_throttle_minutes"
                            v-model.number="form.notification_throttle_minutes"
                            type="number"
                            min="5"
                            max="1440"
                        />
                    </FormField>
                    <FormField
                        label="Remind after (hours)"
                        for="notification_reminder_hours"
                        :error="form.errors.notification_reminder_hours"
                        hint="Sent again while a cluster stays unreachable, a storage unhealthy, a webhook or panel backup failing, until someone marks it as taken care of. 0 sends no reminders."
                    >
                        <Input
                            id="notification_reminder_hours"
                            v-model.number="form.notification_reminder_hours"
                            type="number"
                            min="0"
                            max="720"
                        />
                    </FormField>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="sendingTest"
                        data-test="send-test-email"
                        @click="sendTestEmail"
                    >
                        <Mail class="h-4 w-4" />
                        {{ $t('Send a test email') }}
                    </Button>
                    <span class="text-xs text-muted-foreground">{{
                        $t(
                            'Sent to your own address, also while notifications are off.',
                        )
                    }}</span>
                </div>
            </section>
        </template>

        <div v-if="fields.length > 0">
            <Button type="submit" :disabled="form.processing">
                <Save class="h-4 w-4" />
                {{ $t('Save settings') }}
            </Button>
        </div>
    </form>
</template>
