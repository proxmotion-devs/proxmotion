<script setup lang="ts">
import {
    Head,
    router,
    setLayoutProps,
    useForm,
    usePage,
} from '@inertiajs/vue3';
import { Mail, Save } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import BrandingImageField from '@/components/admin/BrandingImageField.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    foreground,
    isBrandColor,
    lowContrastModes,
    resemblesStatus,
} from '@/lib/brandColor';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import { fitsCloudInit, passwordExample } from '@/lib/passwordExample';
import type { PasswordCharacters } from '@/lib/passwordExample';
import { SETTINGS_CATEGORIES } from '@/lib/settingsCategories';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import type { SettingsCategoryKey } from '@/lib/settingsCategories';
import { edit, index, testEmail, update } from '@/routes/admin/settings';
import type { PanelSettings } from '@/types/admin';

/**
 * One page of Panel settings (docs/adr/0038), opened from its entry under
 * Panel settings in the menu. A setting never saved here follows its .env
 * variable; once saved, the value here wins. Security and deployment
 * settings stay in .env and are only shown.
 */
const props = defineProps<{
    category: SettingsCategoryKey;
    /** The settings this page saves. */
    fields: string[];
    settings: PanelSettings;
    unsaved: string[];
    environment: {
        require_admin_two_factor: boolean;
        console_proxy: boolean;
        mailer: string;
        mail_from: string | null;
    };
}>();

const current = computed(
    () =>
        SETTINGS_CATEGORIES.find((entry) => entry.key === props.category) ??
        SETTINGS_CATEGORIES[0],
);

setLayoutProps({
    breadcrumbs: [
        { title: 'Panel settings', href: index() },
        { title: current.value.title, href: edit(props.category) },
    ],
});

const form = useForm({
    suspend_mode: props.settings.suspend_mode,
    shutdown_timeout_seconds: props.settings.shutdown_timeout_seconds,
    cross_cluster_moves: props.settings.cross_cluster_moves,
    move_deadline_minutes: props.settings.move_deadline_minutes,
    move_bwlimit_kib: (props.settings.move_bwlimit_kib ?? '') as OptionalNumber,
    terminated_listed_days: props.settings.terminated_listed_days,
    min_vmid: props.settings.min_vmid,
    provisioning_deadline_minutes: props.settings.provisioning_deadline_minutes,
    backup_deadline_minutes: props.settings.backup_deadline_minutes,
    backup_window_start: props.settings.backup_window_start,
    backup_window_end: props.settings.backup_window_end,
    backups_per_node: props.settings.backups_per_node,
    backups_per_storage: props.settings.backups_per_storage,
    backups_keep_terminated_days: props.settings.backups_keep_terminated_days,
    verify_dns_name: props.settings.verify_dns_name ?? '',
    protected_networks: props.settings.protected_networks.join('\n'),
    drift_stopped_grace_minutes: props.settings.drift_stopped_grace_minutes,
    storage_warning_percent: props.settings.storage_warning_percent,
    storage_critical_percent: props.settings.storage_critical_percent,
    dashboard_refresh_seconds: props.settings.dashboard_refresh_seconds,
    alert_iowait_percent: props.settings.alert_iowait_percent,
    alert_memory_percent: props.settings.alert_memory_percent,
    alert_ip_pool_percent: props.settings.alert_ip_pool_percent,
    disk_read_minutes: props.settings.disk_read_minutes,
    disk_life_warning_percent: props.settings.disk_life_warning_percent,
    disk_life_critical_percent: props.settings.disk_life_critical_percent,
    disk_temperature_warning: props.settings.disk_temperature_warning,
    disk_temperature_critical: props.settings.disk_temperature_critical,
    console_max_minutes: props.settings.console_max_minutes,
    console_idle_minutes: props.settings.console_idle_minutes,
    docs_url: props.settings.docs_url ?? '',
    traffic_reset_day: props.settings.traffic_reset_day,
    traffic_counted: props.settings.traffic_counted,
    traffic_action: props.settings.traffic_action,
    usage_cpu_percent: (props.settings.usage_cpu_percent ??
        '') as OptionalNumber,
    usage_memory_percent: (props.settings.usage_memory_percent ??
        '') as OptionalNumber,
    usage_disk_mb_s: (props.settings.usage_disk_mb_s ?? '') as OptionalNumber,
    usage_network_mbps: (props.settings.usage_network_mbps ??
        '') as OptionalNumber,
    usage_window_minutes: props.settings.usage_window_minutes,
    usage_action: props.settings.usage_action,
    password_length: props.settings.password_length,
    password_characters: props.settings.password_characters,
    password_prefix: props.settings.password_prefix ?? '',
    password_suffix: props.settings.password_suffix ?? '',
    ssh_keys_max: props.settings.ssh_keys_max,
    notifications_enabled: props.settings.notifications_enabled,
    notification_recipients: props.settings.notification_recipients.join('\n'),
    notification_throttle_minutes: props.settings.notification_throttle_minutes,
    brand_name: props.settings.brand_name ?? '',
    brand_color: props.settings.brand_color ?? '',
    support_email: props.settings.support_email ?? '',
    support_url: props.settings.support_url ?? '',
});

useUnsavedChanges(() => form.isDirty);

// Branding (docs/adr/0053): the images in use come with every page.
const page = usePage();
const branding = computed(() => page.props.branding);

const brandColorValid = computed(() => isBrandColor(form.brand_color));

// The native colour picker needs a colour even while the field is empty.
const brandColorPicker = computed({
    get: () => (brandColorValid.value ? form.brand_color : '#000000'),
    set: (value: string) => (form.brand_color = value),
});

const brandColorLowContrast = computed(() =>
    brandColorValid.value ? lowContrastModes(form.brand_color) : [],
);
// Amber and red already mean "needs a look" and "failed" (DESIGN.md).
const brandColorStatus = computed(() =>
    brandColorValid.value ? resemblesStatus(form.brand_color) : null,
);

// Email notifications (docs/adr/0044): a test mail through the mailer of .env.
const sendingTest = ref(false);

const sendTestEmail = () =>
    router.visit(testEmail(), {
        preserveScroll: true,
        onStart: () => (sendingTest.value = true),
        onFinish: () => (sendingTest.value = false),
    });

// Mailers that never deliver: notifications only end up in the log.
const mailerDelivers = computed(
    () => !['log', 'array'].includes(props.environment.mailer),
);

// Traffic quotas and usage limits (docs/adr/0039).
const countedOptions = computed(() => [
    { value: 'both', label: trans('Incoming and outgoing') },
    { value: 'out', label: trans('Outgoing only') },
    { value: 'in', label: trans('Incoming only') },
]);

const trafficActionOptions = computed(() => [
    { value: 'none', label: trans('Only record it') },
    { value: 'suspend', label: trans('Suspend the server') },
]);

const suspendModeOptions = computed(() => [
    {
        value: 'shutdown',
        label: trans(
            'Shut down (from inside, the power cut after the timeout)',
        ),
    },
    {
        value: 'pause',
        label: trans('Pause (memory kept, carries on where it was)'),
    },
]);

const usageActionOptions = computed(() => [
    { value: 'none', label: trans('Only record it') },
    { value: 'stop', label: trans('Shut the server down') },
    { value: 'suspend', label: trans('Suspend the server') },
]);

const submit = () =>
    form
        .transform((data) => {
            const values: Record<string, unknown> = {
                ...data,
                move_bwlimit_kib: optionalNumber(data.move_bwlimit_kib),
                usage_cpu_percent: optionalNumber(data.usage_cpu_percent),
                usage_memory_percent: optionalNumber(data.usage_memory_percent),
                usage_disk_mb_s: optionalNumber(data.usage_disk_mb_s),
                usage_network_mbps: optionalNumber(data.usage_network_mbps),
            };

            // Only this page's settings; the others keep their values.
            return Object.fromEntries(
                props.fields.map((field) => [field, values[field]]),
            );
        })
        .submit(update(props.category), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults();
                form.reset();
            },
        });

// Generated root passwords (docs/adr/0038): the format and an example of it.
const passwordCharacterOptions = computed(() => [
    { value: 'lower', label: trans('Lowercase letters and digits') },
    { value: 'mixed', label: trans('Upper and lowercase letters and digits') },
    { value: 'symbols', label: trans('Letters, digits and symbols') },
]);

const passwordExampleText = computed(() =>
    passwordExample(
        Number(form.password_length),
        form.password_characters as PasswordCharacters,
        form.password_prefix,
        form.password_suffix,
    ),
);

// A prefix that does not start with a letter, or a colon: Windows passwords then go through the guest agent.
const passwordSkipsCloudInit = computed(
    () =>
        passwordExampleText.value !== null &&
        !fitsCloudInit(passwordExampleText.value),
);

const sectionClass = 'flex flex-col gap-4 rounded-xl border p-4';
</script>

<template>
    <Head :title="current.title" />

    <form class="flex flex-col gap-6 p-4" @submit.prevent="submit">
        <Heading :title="current.title" :description="current.description" />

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
                    description="Packages and servers with a daily or weekly backup schedule are backed up in this window, spread over its first half. A server that is busy is tried again until the window ends."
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
                <Heading variant="small" title="Backups" />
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

        <template v-if="category === 'network'">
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
            <section :class="sectionClass" data-test="settings-other">
                <div class="grid gap-4 sm:grid-cols-2">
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

        <template v-if="category === 'environment'">
            <section :class="sectionClass" data-test="settings-environment">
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
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                        data-test="environment-mail"
                    >
                        <dt class="grid">
                            <span>{{ $t('Mail') }}</span>
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >MAIL_MAILER, MAIL_FROM_ADDRESS</span
                            >
                        </dt>
                        <dd class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-xs">{{
                                environment.mail_from ?? '—'
                            }}</span>
                            <StatusBadge
                                :tone="mailerDelivers ? 'success' : 'warning'"
                                :label="environment.mailer"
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
                        'The mailer in .env is ":mailer": mail is written to the log, not sent. Set MAIL_MAILER and the SMTP settings in .env to send it.',
                        { mailer: environment.mailer },
                    )
                }}
            </Notice>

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
                                'Each administrator chooses the events they get under Settings > Notifications. Mail goes through the mail settings of .env.',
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
