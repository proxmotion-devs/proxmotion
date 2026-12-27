import { CONSOLE_KEYBOARDS } from '@/lib/keysyms';
import { router, setLayoutProps, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import {
    foreground,
    isBrandColor,
    lowContrastModes,
    resemblesStatus,
} from '@/lib/brandColor';
import { timeZoneLabel } from '@/lib/format';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import { fitsCloudInit, passwordExample } from '@/lib/passwordExample';
import type { PasswordCharacters } from '@/lib/passwordExample';
import { SETTINGS_CATEGORIES } from '@/lib/settingsCategories';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import type { SettingsCategoryKey } from '@/lib/settingsCategories';
import { edit, index, testEmail, update } from '@/routes/admin/settings';
import type { PanelSettings } from '@/types/admin';

export type Props = {
    category: SettingsCategoryKey;
    /** The settings this page saves. */
    fields: string[];
    settings: PanelSettings;
    unsaved: string[];
    /** Every time zone PHP knows. */
    timezones: string[];
    environment: {
        your_address: string;
        require_admin_two_factor: boolean;
        console_proxy: boolean;
        mailer: string;
        /** Whether this is an Owner, who may set up the mail server and backup targets and change the clock and session lifetime. */
        can_connect: boolean;
        /** Whether each chat is set up (docs/adr/0082). */
        chats: Record<'telegram' | 'discord' | 'webhook', boolean>;
        mail_from: string | null;
        panel_backup_key: boolean;
        panel_backup_mailer: boolean;
        panel_backup_targets: ('s3' | 'sftp' | 'smb' | 'google')[];
    };
};

export function useEdit(props: Readonly<Props>) {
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
        move_bwlimit_kib: (props.settings.move_bwlimit_kib ??
            '') as OptionalNumber,
        terminated_listed_days: props.settings.terminated_listed_days,
        min_vmid: props.settings.min_vmid,
        provisioning_deadline_minutes:
            props.settings.provisioning_deadline_minutes,
        backup_deadline_minutes: props.settings.backup_deadline_minutes,
        backup_window_start: props.settings.backup_window_start,
        backup_window_end: props.settings.backup_window_end,
        backups_per_node: props.settings.backups_per_node,
        backups_per_storage: props.settings.backups_per_storage,
        backup_downloads: props.settings.backup_downloads,
        download_url: props.settings.download_url ?? '',
        backups_keep_terminated_days:
            props.settings.backups_keep_terminated_days,
        verify_dns_name: props.settings.verify_dns_name ?? '',
        session_lifetime_minutes: props.settings.session_lifetime_minutes,
        update_checks: props.settings.update_checks,
        internet_time: props.settings.internet_time,
        time_sources: props.settings.time_sources.join('\n'),
        panel_networks: props.settings.panel_networks.join('\n'),
        protected_networks: props.settings.protected_networks.join('\n'),
        drift_stopped_grace_minutes: props.settings.drift_stopped_grace_minutes,
        timezone: props.settings.timezone,
        audit_retention_days: props.settings.audit_retention_days,
        error_sample_retention_days: props.settings.error_sample_retention_days,
        error_retention_days: props.settings.error_retention_days,
        storage_warning_percent: props.settings.storage_warning_percent,
        storage_critical_percent: props.settings.storage_critical_percent,
        component_checks: props.settings.component_checks,
        dashboard_refresh_seconds: props.settings.dashboard_refresh_seconds,
        alert_iowait_percent: props.settings.alert_iowait_percent,
        alert_memory_percent: props.settings.alert_memory_percent,
        alert_ip_pool_percent: props.settings.alert_ip_pool_percent,
        alert_forecast_days: props.settings.alert_forecast_days,
        disk_read_minutes: props.settings.disk_read_minutes,
        disk_life_warning_percent: props.settings.disk_life_warning_percent,
        disk_life_critical_percent: props.settings.disk_life_critical_percent,
        disk_temperature_warning: props.settings.disk_temperature_warning,
        disk_temperature_critical: props.settings.disk_temperature_critical,
        console_max_minutes: props.settings.console_max_minutes,
        console_idle_minutes: props.settings.console_idle_minutes,
        console_keyboard: props.settings.console_keyboard,
        docs_url: props.settings.docs_url ?? '',
        traffic_reset_day: props.settings.traffic_reset_day,
        traffic_counted: props.settings.traffic_counted,
        traffic_action: props.settings.traffic_action,
        traffic_throttle_mbps: props.settings.traffic_throttle_mbps,
        usage_cpu_percent: (props.settings.usage_cpu_percent ??
            '') as OptionalNumber,
        usage_memory_percent: (props.settings.usage_memory_percent ??
            '') as OptionalNumber,
        usage_disk_mb_s: (props.settings.usage_disk_mb_s ??
            '') as OptionalNumber,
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
        notification_recipients:
            props.settings.notification_recipients.join('\n'),
        notification_throttle_minutes:
            props.settings.notification_throttle_minutes,
        notification_reminder_hours: props.settings.notification_reminder_hours,
        brand_name: props.settings.brand_name ?? '',
        brand_color: props.settings.brand_color ?? '',
        support_email: props.settings.support_email ?? '',
        support_url: props.settings.support_url ?? '',
        panel_backup_schedule: props.settings.panel_backup_schedule,
        panel_backup_time: props.settings.panel_backup_time,
        panel_backup_keep: props.settings.panel_backup_keep,
        panel_backup_email: props.settings.panel_backup_email ?? '',
        panel_backup_email_max_mb: props.settings.panel_backup_email_max_mb,
        panel_backup_targets: [...props.settings.panel_backup_targets],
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

    const sendTestEmail = () => {
        if (props.category !== 'notifications' || sendingTest.value) return;
        sendingTest.value = true;
        router.visit(testEmail(), {
            preserveScroll: true,

            onFinish: () => (sendingTest.value = false),
        });
    };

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
        { value: 'throttle', label: trans('Lower its port speed') },
        { value: 'suspend', label: trans('Suspend the server') },
    ]);

    const timezoneOptions = computed(() =>
        props.timezones.map((zone) => ({
            value: zone,
            label: timeZoneLabel(zone),
        })),
    );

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

    // Backups of the panel itself (docs/adr/0068 §4).
    const panelBackupScheduleOptions = computed(() => [
        { value: 'none', label: trans('Only when started by hand') },
        { value: 'daily', label: trans('Every day') },
        { value: 'weekly', label: trans('Every Monday') },
        { value: 'monthly', label: trans('On the 1st of every month') },
    ]);
    const panelBackupTargetLabels = {
        s3: 'S3-compatible storage',
        sftp: 'SFTP server',
        smb: 'Windows or NAS share (SMB)',
        google: 'Google Drive',
    } as const;
    const chatLabels = {
        telegram: 'Telegram',
        discord: 'Discord',
        webhook: 'Webhook',
    } as const;
    const togglePanelBackupTarget = (
        target: 's3' | 'sftp' | 'smb' | 'google',
        on: boolean,
    ) => {
        const others = form.panel_backup_targets.filter((t) => t !== target);
        form.panel_backup_targets = on ? [...others, target] : others;
    };

    const usageActionOptions = computed(() => [
        { value: 'none', label: trans('Only record it') },
        { value: 'stop', label: trans('Shut the server down') },
        { value: 'suspend', label: trans('Suspend the server') },
    ]);

    const category = props.category;
    const submit = () => {
        if (
            form.processing ||
            category !== props.category ||
            !props.fields.length
        )
            return;
        form.transform((data) => {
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
        }).submit(update(props.category), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults();
                form.reset();
            },
        });
    };
    // Generated root passwords (docs/adr/0038): the format and an example of it.
    const passwordCharacterOptions = computed(() => [
        { value: 'lower', label: trans('Lowercase letters and digits') },
        {
            value: 'mixed',
            label: trans('Upper and lowercase letters and digits'),
        },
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
    return {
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
        panelBackupScheduleOptions,
        panelBackupTargetLabels,
        chatLabels,
        togglePanelBackupTarget,
        usageActionOptions,
        submit,
        passwordCharacterOptions,
        passwordExampleText,
        passwordSkipsCloudInit,
        sectionClass,
    };
}
