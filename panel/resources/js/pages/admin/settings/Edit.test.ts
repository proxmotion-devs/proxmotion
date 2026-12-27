import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { SettingsCategoryKey } from '@/lib/settingsCategories';
import Edit from '@/pages/admin/settings/Edit.vue';
import type { PanelSettings } from '@/types/admin';

const { submit, transformed, layoutProps, visit } = vi.hoisted(() => ({
    submit: vi.fn(),
    visit: vi.fn(),
    transformed: { value: null as Record<string, unknown> | null },
    layoutProps: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Link: { props: ['href'], template: '<a><slot /></a>' },
        Head: { template: '<div />' },
        setLayoutProps: layoutProps,
        router: { visit },
        usePage: () => ({
            props: {
                branding: {
                    name: 'Proxmotion',
                    color: null,
                    color_foreground: null,
                    logo_url: '/branding/logo.png',
                    logo_dark_url: null,
                    favicon_url: null,
                    support_email: null,
                    support_url: null,
                },
            },
        }),
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                transform: (
                    callback: (
                        values: Record<string, unknown>,
                    ) => Record<string, unknown>,
                ) => ({
                    submit: (...args: unknown[]) => {
                        transformed.value = callback({ ...data, ...form });
                        submit(...args);
                    },
                }),
            });

            return form;
        },
    };
});

const settings = (overrides: Partial<PanelSettings> = {}): PanelSettings => ({
    suspend_mode: 'shutdown',
    shutdown_timeout_seconds: 120,
    cross_cluster_moves: false,
    move_deadline_minutes: 720,
    move_bwlimit_kib: null,
    terminated_listed_days: 0,
    min_vmid: 0,
    provisioning_deadline_minutes: 120,
    backup_deadline_minutes: 360,
    backup_window_start: '01:00',
    backup_window_end: '06:00',
    backups_per_node: 1,
    backups_per_storage: 2,
    backup_downloads: 2,
    download_url: null,
    backups_keep_terminated_days: 0,
    verify_dns_name: 'example.com',
    session_lifetime_minutes: 120,
    update_checks: true,
    internet_time: true,
    time_sources: ['https://a.example.com', 'https://b.example.com'],
    panel_networks: [],
    protected_networks: ['198.51.100.0/24', '203.0.113.7'],
    drift_stopped_grace_minutes: 60,
    timezone: 'Europe/Istanbul',
    audit_retention_days: 365,
    error_sample_retention_days: 30,
    error_retention_days: 90,
    storage_warning_percent: 85,
    storage_critical_percent: 95,
    component_checks: true,
    dashboard_refresh_seconds: 30,
    alert_iowait_percent: 30,
    alert_memory_percent: 85,
    alert_ip_pool_percent: 90,
    alert_forecast_days: 30,
    disk_read_minutes: 10,
    disk_life_warning_percent: 20,
    disk_life_critical_percent: 10,
    disk_temperature_warning: 60,
    disk_temperature_critical: 70,
    console_max_minutes: 60,
    console_idle_minutes: 15,
    console_keyboard: 'us',
    docs_url: null,
    traffic_reset_day: 1,
    traffic_counted: 'both',
    traffic_action: 'none',
    traffic_throttle_mbps: 100,
    usage_cpu_percent: null,
    usage_memory_percent: null,
    usage_disk_mb_s: null,
    usage_network_mbps: null,
    usage_window_minutes: 60,
    usage_action: 'none',
    password_length: 20,
    password_characters: 'mixed',
    password_prefix: null,
    password_suffix: null,
    ssh_keys_max: 20,
    notifications_enabled: false,
    notification_recipients: [],
    notification_throttle_minutes: 60,
    notification_reminder_hours: 24,
    brand_name: null,
    brand_color: null,
    support_email: null,
    support_url: null,
    brand_logo: null,
    brand_logo_dark: null,
    brand_favicon: null,
    panel_backup_schedule: 'none',
    panel_backup_time: '02:30',
    panel_backup_keep: 7,
    panel_backup_email: null,
    panel_backup_email_max_mb: 15,
    panel_backup_targets: [],
    ...overrides,
});

const mountPage = (
    category: SettingsCategoryKey,
    fields: string[],
    unsaved: string[] = [],
    overrides: Partial<PanelSettings> = {},
) =>
    mount(Edit, {
        props: {
            category,
            fields,
            settings: settings(overrides),
            unsaved,
            timezones: ['Europe/Istanbul', 'UTC'],
            environment: {
                your_address: '203.0.113.7',
                require_admin_two_factor: true,
                console_proxy: false,
                mailer: 'log',
                can_connect: true,
                chats: { telegram: true, discord: false, webhook: false },
                mail_from: 'panel@example.com',
                panel_backup_key: true,
                panel_backup_mailer: false,
                panel_backup_targets: [],
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('Panel settings page', () => {
    beforeEach(() => {
        submit.mockReset();
        visit.mockReset();
        layoutProps.mockReset();
        transformed.value = null;
    });

    it('warns when backup mail cannot leave and submits only authorized fields', async () => {
        const wrapper = mountPage('backups', [
            'panel_backup_email',
            'panel_backup_email_max_mb',
        ]);
        expect(wrapper.text()).toContain('no mail leaves the panel');
        await wrapper.get('#panel_backup_email').setValue('vault@example.com');
        await wrapper.get('form').trigger('submit');
        expect(transformed.value).toEqual({
            panel_backup_email: 'vault@example.com',
            panel_backup_email_max_mb: 15,
        });
        const limited = mountPage('backups', ['panel_backup_keep']);
        expect(limited.find('#panel_backup_email').exists()).toBe(false);
    });

    it('shows only its category and sends only its settings', async () => {
        const wrapper = mountPage('security', ['protected_networks']);

        expect(
            (wrapper.find('#protected_networks').element as HTMLTextAreaElement)
                .value,
        ).toBe('198.51.100.0/24\n203.0.113.7');
        expect(wrapper.find('#min_vmid').exists()).toBe(false);
        expect(wrapper.find('#usage_cpu_percent').exists()).toBe(false);

        await wrapper.find('form').trigger('submit');

        expect(wrapper.findAll('button[type="submit"]')).toHaveLength(1);
        expect(submit).toHaveBeenCalledOnce();
        expect(submit.mock.calls[0][0]).toMatchObject({
            url: '/admin/settings/security',
            method: 'put',
        });
        expect(transformed.value).toEqual({
            protected_networks: '198.51.100.0/24\n203.0.113.7',
        });
    });

    it('sends empty limits as null', async () => {
        const fields = [
            'traffic_reset_day',
            'traffic_counted',
            'traffic_action',
            'traffic_throttle_mbps',
            'usage_cpu_percent',
            'usage_memory_percent',
            'usage_disk_mb_s',
            'usage_network_mbps',
            'usage_window_minutes',
            'usage_action',
        ];
        const wrapper = mountPage('usage', fields);

        await wrapper.find('form').trigger('submit');

        expect(Object.keys(transformed.value ?? {})).toEqual(fields);
        expect(transformed.value).toMatchObject({
            traffic_reset_day: 1,
            usage_cpu_percent: null,
            usage_network_mbps: null,
            usage_window_minutes: 60,
            usage_action: 'none',
        });
    });

    it('is titled after its category in the breadcrumbs', () => {
        mountPage('usage', ['traffic_reset_day']);

        expect(layoutProps).toHaveBeenCalledWith({
            breadcrumbs: [
                expect.objectContaining({ title: 'Panel settings' }),
                expect.objectContaining({ title: 'Usage and quotas' }),
            ],
        });
    });

    it('shows what is set in .env only', () => {
        const wrapper = mountPage('security', ['protected_networks']);

        expect(
            wrapper.find('[data-test="settings-environment"]').exists(),
        ).toBe(true);
    });

    it('warns when generated passwords do not fit cloud-init', async () => {
        const fields = ['password_prefix', 'password_suffix'];
        const hint = (wrapper: ReturnType<typeof mountPage>) =>
            wrapper.find('[data-test="password-cloud-init"]').exists();

        expect(hint(mountPage('servers', fields))).toBe(false);
        expect(
            hint(
                mountPage('servers', fields, [], {
                    password_suffix: '.example.com',
                }),
            ),
        ).toBe(false);

        const wrapper = mountPage('servers', fields, [], {
            password_prefix: '@',
        });
        expect(hint(wrapper)).toBe(true);

        await wrapper.find('#password_prefix').setValue('Acme-');
        expect(hint(wrapper)).toBe(false);

        await wrapper.find('#password_suffix').setValue(':x');
        expect(hint(wrapper)).toBe(true);
    });

    it('says when values still come from .env', () => {
        expect(
            mountPage('servers', ['min_vmid'], ['min_vmid'])
                .find('[data-test="settings-unsaved"]')
                .exists(),
        ).toBe(true);
        expect(
            mountPage('servers', ['min_vmid'])
                .find('[data-test="settings-unsaved"]')
                .exists(),
        ).toBe(false);
    });

    it('sends the notification settings and queues a test email', async () => {
        const wrapper = mountPage('notifications', [
            'notifications_enabled',
            'notification_recipients',
            'notification_throttle_minutes',
            'notification_reminder_hours',
        ]);

        // The mailer of the fixture only logs.
        expect(
            wrapper.find('[data-test="mailer-not-delivering"]').exists(),
        ).toBe(true);

        await wrapper
            .find('#notification_recipients')
            .setValue('ops@example.com\nnoc@example.com');
        await wrapper.find('form').trigger('submit');

        expect(submit.mock.calls[0][0]).toMatchObject({
            url: '/admin/settings/notifications',
        });
        expect(transformed.value).toEqual({
            notifications_enabled: false,
            notification_recipients: 'ops@example.com\nnoc@example.com',
            notification_throttle_minutes: 60,
            notification_reminder_hours: 24,
        });

        await wrapper.find('[data-test="send-test-email"]').trigger('click');

        expect(submit).toHaveBeenCalledOnce();
        expect(visit.mock.calls[0][0]).toMatchObject({
            url: '/admin/settings/notifications/test',
            method: 'post',
        });
    });

    it('sends the branding and warns about colours that hardly stand out', async () => {
        const fields = [
            'brand_name',
            'brand_color',
            'support_email',
            'support_url',
        ];
        const wrapper = mountPage('branding', fields, [], {
            brand_color: '#2563eb',
        });
        const warning = () =>
            wrapper.find('[data-test="brand-color-contrast"]').exists();

        expect(wrapper.find('[data-test="brand-color-preview"]').exists()).toBe(
            true,
        );
        expect(warning()).toBe(false);
        // The uploaded logo of the shared branding is shown.
        expect(
            wrapper.find('[data-test="branding-logo"] img').attributes('src'),
        ).toBe('/branding/logo.png');
        expect(
            wrapper.find('[data-test="branding-favicon"] img').exists(),
        ).toBe(false);

        await wrapper.find('#brand_color').setValue('#fef08a');
        expect(warning()).toBe(true);

        await wrapper.find('#brand_color').setValue('#fef');
        expect(warning()).toBe(false);
        expect(wrapper.find('[data-test="brand-color-preview"]').exists()).toBe(
            false,
        );

        await wrapper.find('#brand_name').setValue('Example Cloud');
        await wrapper.find('form').trigger('submit');

        expect(submit.mock.calls[0][0]).toMatchObject({
            url: '/admin/settings/branding',
        });
        expect(transformed.value).toEqual({
            brand_name: 'Example Cloud',
            brand_color: '#fef',
            support_email: '',
            support_url: '',
        });
    });
});
