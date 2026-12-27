import {
    usePanelSettings,
    type PanelSettingsProps,
    useWebhookEditor,
    useBillingSystems,
    useWebhook,
    useBrandingImage,
    type BillingSystemsProps,
    type WebhookProps,
} from '@proxmotion/theme-sdk';
import { ref, nextTick } from 'vue';
const page = reactive({
    props: { locale: 'en' },
    flash: {} as Record<string, unknown>,
});
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    setLayoutProps: vi.fn(),
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
}));
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import { afterEach, it, expect, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import {
    useActivityLog,
    type ActivityLogProps,
    useAdministrators,
    usePanelBackups,
    usePanelBackupRestore,
    type PanelBackupsProps,
    type PanelBackupRestoreProps,
    type PanelBackupRow,
    useThemes,
    useUpdates,
    type ThemesProps,
    type UpdatesProps,
} from '@proxmotion/theme-sdk';
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    page.flash = {};
    vi.unstubAllGlobals();
});
function setup<T>(factory: () => T) {
    let model!: T;
    const wrapper = mount({
        setup() {
            model = factory();
            return () => null;
        },
    });
    return { model, wrapper };
}
it('clears administrator passwords when closed or unmounted', () => {
    const { model, wrapper } = setup(useAdministrators);
    model.openForm();
    model.form.password = 'temporary';
    model.dialogOpen.value = false;
    expect(model.form.password).toBe('');
    model.openForm();
    model.form.password = 'temporary';
    wrapper.unmount();
    expect(model.form.password).toBe('');
});
it('only installs a reviewed file and protects selected and forced themes', async () => {
    const props = reactive<ThemesProps>({
        themes: ['default', 'other'].map((key) => ({
            key,
            name: key,
            package: key !== 'default',
            available: true,
            version: null,
            parent: null,
            publisher: null,
            preview: null,
            affectedUsers: 3,
        })),
        forced: true,
        active: 'default',
        selected: 'other',
        feed: false,
        inspection: null,
        updates: null,
    });
    const { model } = setup(() => useThemes(props));
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.stubGlobal(
        'confirm',
        vi.fn(() => {
            throw new Error('Unexpected native dialog');
        }),
    );
    model.submit('remove', 'other');
    model.submit('activate', 'other');
    model.submit('updates');
    model.submit('install');
    expect(post).not.toHaveBeenCalled();
    model.submit('activate', 'default');
    expect(model.pending.value?.action).toBe('activate');
    expect(post).not.toHaveBeenCalled();
    model.confirm();
    expect(post).toHaveBeenCalledOnce();
    props.selected = 'default';
    model.submit('remove', 'other');
    expect(model.pending.value?.description).toContain('panel theme: 3');
    model.dialogOpen.value = false;
    const file = new File(['a'], 'a.zip');
    const input = document.createElement('input');
    input.type = 'file';
    const files = new DataTransfer();
    files.items.add(file);
    input.files = files.files;
    model.input.value = input;
    model.inspect({ target: input } as unknown as Event);
    expect(model.form.package?.name).toBe(file.name);
    props.inspection = {
        digest: 'abc',
        replaces: 'prior-build',
        key: 'a',
        name: 'A',
        publisher: 'publisher',
        size: 1,
        preview: null,
    };
    const success = post.mock.calls.at(-1)?.[2]?.onSuccess;
    success?.({
        props: { manage: { inspection: props.inspection } },
    } as unknown as Parameters<NonNullable<typeof success>>[0]);
    await nextTick();
    post.mockClear();
    // Inspection itself opens the single trust dialog, including in legacy views.
    expect(model.pending.value?.action).toBe('install');
    expect(model.pending.value?.inspection?.replaces).toBe('prior-build');
    props.inspection.digest = 'other';
    model.pending.value?.accept();
    model.submit('install');
    expect(post).not.toHaveBeenCalled();
    props.inspection.digest = 'abc';
    model.submit('install');
    expect(model.pending.value?.description).toContain('publisher');
    model.dialogOpen.value = false;
    model.confirm();
    expect(post).not.toHaveBeenCalled();
    model.submit('install');
    props.inspection.digest = 'changed';
    model.confirm();
    expect(post).not.toHaveBeenCalled();
    props.inspection.digest = 'abc';
    model.submit('install');
    model.confirm();
    model.confirm();
    expect(post).toHaveBeenCalledOnce();
    expect(model.form.digest).toBe('abc');
    expect(model.form.trusted).toBe(true);
    expect(model.form.replaces).toBe('prior-build');
    model.cancel();
    expect(model.form.package).toBeNull();
    model.submit('install');
    expect(post).toHaveBeenCalledOnce();
});
it('limits stale update results to a check and selects deployment commands', () => {
    const props = reactive<UpdatesProps>({
        current: '1',
        channel: 'beta',
        configured: true,
        automatic: false,
        compose: true,
        checked: null,
        failed: 'timeout',
        history: [],
        channels: { beta: { entries: [], available: true } },
    });
    const { model } = setup(() => useUpdates(props));
    expect(model.commands.value).toEqual([
        'bash install.sh upgrade --compose --beta --check',
    ]);
    props.failed = null;
    model.docker.value = false;
    expect(model.commands.value[1]).toBe('sudo proxmotion upgrade --beta');
    model.selected.value = 'rc';
    expect(model.commands.value).toEqual([
        'sudo proxmotion upgrade --rc --check',
    ]);
});

it('says why a version cannot be installed from the page', () => {
    const props = reactive<UpdatesProps>({
        current: '1.0.8-beta.1',
        channel: 'beta',
        configured: false,
        automatic: true,
        compose: false,
        checked: null,
        failed: null,
        history: [],
        channels: {
            beta: { entries: [], available: true, newer: ['1.0.8-beta.2'] },
        },
        target: '1.0.8-beta.2',
    });
    const { model } = setup(() => useUpdates(props));
    expect(model.installHint.value).toBeNull();

    props.agentPlan = { status: 'unavailable' };
    expect(model.installHint.value).toContain('--with-agent');

    props.agentPlan = { status: 'unsigned', version: '1.0.8-beta.2' };
    expect(model.installHint.value).toContain('could not verify the signature');

    props.agentPlan = { status: 'signed', version: '1.0.8-beta.2' };
    props.preflight = [
        {
            key: 'backup',
            label: 'Panel backup',
            status: 'warning',
            message: '',
            replace: {},
        },
    ];
    expect(model.installHint.value).toContain('every check below');
    // What is installed decides, not whose commands are shown.
    model.docker.value = true;
    expect(model.installHint.value).toContain('every check below');
    model.docker.value = false;
    model.target.value = '1.0.8-beta.3';
    expect(model.installHint.value).toBeNull();
    model.target.value = '1.0.8-beta.2';

    props.preflight = [{ ...props.preflight[0], status: 'ok' }];
    expect(model.canInstall.value).toBe(true);
    expect(model.installHint.value).toBeNull();
});

it('restricts token scopes and dismisses the matching reveal', () => {
    const props = reactive<BillingSystemsProps>({
        billingSystems: [
            {
                uuid: 'billing',
                name: 'system',
                tokens: [],
                webhooks: [],
                servers_count: 0,
            },
        ],
        scopes: [{ value: 'read', label: 'Read' }],
        webhookEvents: [],
    });
    page.flash = {
        newToken: {
            billing_system: 'billing',
            secret: 'temporary',
            name: 'module',
        },
    };
    const { model } = setup(() => useBillingSystems(props));
    expect(model.newToken.value?.secret).toBe('temporary');
    model.dismissToken();
    expect(model.newToken.value).toBeNull();
    model.openTokenForm(props.billingSystems[0]);
    model.toggleScope('unknown', true);
    expect(model.tokenForm.scopes).toEqual(['read']);
    props.billingSystems = [];
    const submit = vi.spyOn(model.tokenForm, 'submit');
    model.submitToken();
    expect(submit).not.toHaveBeenCalled();
});
it('resets secrets on endpoint changes and skips pending deliveries', async () => {
    const props = reactive({
        endpoint: { uuid: 'one' },
        billingSystem: { name: 'billing' },
        deliveries: { data: [{ uuid: 'job', status: 'pending' }] },
    } as unknown as WebhookProps);
    page.flash = { newWebhookSecret: { endpoint: 'one', secret: 'temporary' } };
    const { model } = setup(() => useWebhook(props));
    expect(model.newSecret.value).toBe('temporary');
    props.endpoint.uuid = 'two';
    await nextTick();
    expect(model.newSecret.value).toBeNull();
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    model.retryDelivery('job');
    model.retryDelivery('unknown');
    expect(visit).not.toHaveBeenCalled();
    props.deliveries.data[0].status = 'failed';
    model.retryDelivery('job');
    expect(visit).toHaveBeenCalledOnce();
});
it('preserves the settings form during an image removal and blocks repeats', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const { model } = setup(() =>
        useBrandingImage({
            image: 'logo',
            label: 'Logo',
            hint: '',
            url: 'image',
        }),
    );
    model.remove();
    model.remove();
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][1]?.preserveState).toBe(true);
});
it('sends only the current settings fields and keeps test mail in notifications', () => {
    const props = reactive({
        category: 'branding',
        settings: {
            panel_networks: [],
            time_sources: [],
            protected_networks: [],
            notification_recipients: [],
            panel_backup_targets: [],
        },
        fields: ['brand_name'],
        environment: { mailer: 'log' },
    } as unknown as PanelSettingsProps);
    const { model } = setup(() => usePanelSettings(props));
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    model.sendTestEmail();
    expect(visit).not.toHaveBeenCalled();
    model.form.brand_name = 'Example';
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    model.submit();
    expect(put.mock.calls[0][1]).toEqual({ brand_name: 'Example' });
    props.category = 'notifications';
    model.submit();
    expect(put).toHaveBeenCalledOnce();
});
it('closes webhook drafts when switching systems', async () => {
    const props = reactive({
        system: 'one',
        events: [{ value: 'created', label: 'Created' }],
        endpoint: null,
    });
    const open = ref(true);
    const { model } = setup(() => useWebhookEditor(props, open));
    expect(model.form.events).toEqual(['created']);
    props.system = 'two';
    await nextTick();
    expect(open.value).toBe(false);
    const submit = vi.spyOn(model.form, 'submit');
    model.submit();
    expect(submit).not.toHaveBeenCalled();
});

const backupRow = (
    overrides: Partial<PanelBackupRow> = {},
): PanelBackupRow => ({
    uuid: 'b1',
    kind: 'manual',
    status: 'succeeded',
    file: 'proxmotion-20270110T023000Z-b1.pmxbackup',
    size: 1024,
    panel_version: '1.1.0',
    rows: 10,
    tables: 2,
    files: 1,
    copies: [],
    error: null,
    by: 'Ada',
    created_at: '2027-01-10T02:30:00Z',
    finished_at: '2027-01-10T02:31:00Z',
    local: true,
    email_status: null,
    email_error: null,
    email_sent_at: null,
    can_email: false,
    verified_at: null,
    verify_ok: null,
    verify_error: null,
    restore_tested_at: null,
    restore_test_ok: null,
    restore_test_error: null,
    restored_at: null,
    ...overrides,
});
it('starts panel backups and checks once at a time, only with a key', () => {
    const props = reactive({
        backups: {
            data: [backupRow()],
            current_page: 1,
            last_page: 1,
            total: 1,
            links: [],
        },
        status: {
            last_attempt: null,
            last_success: null,
            last_verified: null,
            last_restore_test: null,
            next_scheduled: null,
            schedule: 'none',
            key: false,
            email_enabled: false,
            email_mailer: false,
            targets: [],
            pending: null,
            busy: false,
            restore: null,
        },
        can: { manage: true, restore: true, settings: true },
    } as PanelBackupsProps);
    const { model } = setup(() => usePanelBackups(props));
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    model.backUpNow();
    expect(visit).not.toHaveBeenCalled();
    props.status.key = true;
    model.backUpNow();
    visit.mock.calls[0][1]?.onStart?.({} as never);
    model.check(props.backups.data[0]);
    expect(visit).toHaveBeenCalledOnce();
    expect(JSON.stringify(visit.mock.calls[0][0])).toContain(
        '/admin/panel-backups',
    );
    visit.mock.calls[0][1]?.onFinish?.({} as never);
    model.sendEmail(backupRow());
    expect(visit).toHaveBeenCalledOnce();
    model.sendEmail(backupRow({ can_email: true }));
    expect(visit.mock.calls[1][0]).toMatchObject({
        url: '/admin/panel-backups/b1/email',
        method: 'post',
    });
    props.backups.data[0].email_status = 'queued';
    expect(model.busy.value).toBe(true);
    expect(model.usable(backupRow({ status: 'failed', file: null }))).toBe(
        false,
    );
});
it('confirms a panel restore only with the typed name and a compatible backup', () => {
    const props = reactive({
        backup: backupRow(),
        preview: {
            panel_version: '1.1.0',
            schema_version: '1.1.0',
            created_at: '2027-01-10T02:30:00Z',
            kind: 'manual',
            driver: 'sqlite',
            tables: [{ table: 'users', rows: 1 }],
            rows: 1,
            files: 0,
            migrations: 3,
            compatible: true,
            missing_migrations: 0,
            extra_migrations: 0,
            app_key_matches: false,
        },
        error: null,
        confirmation: 'Proxmotion',
    } as PanelBackupRestoreProps);
    const { model } = setup(() => usePanelBackupRestore(props));
    model.form.confirm = 'Proxmotion';
    expect(model.canConfirm.value).toBe(false);
    props.preview!.app_key_matches = true;
    expect(model.canConfirm.value).toBe(true);
    model.form.confirm = 'proxmotion';
    expect(model.canConfirm.value).toBe(false);
});

it('filters the activity log and exports what is filtered', () => {
    const props = reactive({
        entries: {
            data: [],
            current_page: 1,
            last_page: 1,
            total: 0,
            links: [],
        },
        filters: {
            q: null,
            action: 'server.',
            result: null,
            source: null,
            subject: null,
            from: null,
            to: null,
        },
        sources: ['admin', 'api'],
        results: ['succeeded', 'failed', 'refused'],
        canExport: true,
    } as ActivityLogProps);
    const { model } = setup(() => useActivityLog(props));
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    expect(model.filtered.value).toBe(true);
    expect(model.exportUrl.value).toContain('/admin/activity/export.csv');
    expect(model.exportUrl.value).toContain('action=server.');
    model.only('8b6c1f6e-0000-4000-8000-000000000001');
    expect(JSON.stringify(visit.mock.calls[0][0])).toContain(
        'subject=8b6c1f6e-0000-4000-8000-000000000001',
    );
    props.canExport = false;
    expect(model.exportUrl.value).toBeNull();
    expect(
        model.actorName({
            actor: {
                kind: 'system',
                uuid: null,
                name: null,
                email: null,
                role: null,
            },
        } as never),
    ).toBe('Proxmotion');
});
