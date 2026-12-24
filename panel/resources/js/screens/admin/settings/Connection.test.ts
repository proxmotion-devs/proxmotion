import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { mount } from '@vue/test-utils';
import { defineComponent } from 'vue';
import { useConnection, type ConnectionProps } from './Connection';

const { submit, visit, post } = vi.hoisted(() => ({
    submit: vi.fn(),
    visit: vi.fn(),
    post: vi.fn(),
}));

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
    getActiveLanguage: () => 'en',
}));
vi.mock('@/lib/unsavedChanges', () => ({ useUnsavedChanges: vi.fn() }));
vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/vue3')>();

    return {
        ...original,
        setLayoutProps: vi.fn(),
        router: { visit, post },
        useForm: (data: Record<string, unknown>) => {
            let transform = (values: Record<string, unknown>) => values;
            const form = {
                ...data,
                processing: false,
                isDirty: false,
                errors: {},
                transform(callback: typeof transform) {
                    transform = callback;

                    return form;
                },
                submit: (action: unknown) =>
                    submit(
                        action,
                        transform(
                            Object.fromEntries(
                                Object.keys(data).map((key) => [
                                    key,
                                    form[key as keyof typeof form],
                                ]),
                            ),
                        ),
                    ),
            };

            return form;
        },
    };
});

const use = (props: Partial<ConnectionProps>) => {
    let result!: ReturnType<typeof useConnection>;
    mount(
        defineComponent({
            setup() {
                result = useConnection({
                    connection: 'mail',
                    values: {},
                    secrets: [],
                    source: 'env',
                    events: [],
                    google: null,
                    ...props,
                });

                return () => null;
            },
        }),
    );

    return result;
};

beforeEach(() => vi.clearAllMocks());

it('starts secrets empty and says that one is saved', () => {
    const { form, fields } = use({
        values: { mailer: 'smtp', host: 'smtp.example.com', port: 465 },
        secrets: ['password'],
        source: 'panel',
    });

    expect(form.host).toBe('smtp.example.com');
    expect(form.password).toBe('');
    expect(
        fields.value.find((field) => field.key === 'password')?.hint,
    ).toContain('Saved.');
});

it('sends only the fields of the chosen mailer', () => {
    const { submit: save } = use({
        values: { mailer: 'sendmail', from_address: 'panel@example.com' },
    });
    save();

    expect(submit).toHaveBeenCalledWith(
        expect.objectContaining({
            url: '/admin/settings/connections/mail',
            method: 'put',
        }),
        {
            mailer: 'sendmail',
            from_address: 'panel@example.com',
            from_name: '',
        },
    );
});

it('offers an SMTP server when .env names another kind of mailer', () => {
    expect(use({ values: { mailer: 'ses' } }).form.mailer).toBe('smtp');
});

it.each([
    ['mail', '/admin/settings/notifications/test'],
    ['s3', '/admin/settings/connections/s3/test'],
    ['sftp', '/admin/settings/connections/sftp/test'],
    ['google', '/admin/settings/connections/google/test'],
    ['telegram', '/admin/settings/connections/telegram/test'],
    ['discord', '/admin/settings/connections/discord/test'],
    ['webhook', '/admin/settings/connections/webhook/test'],
] as const)('tests %s through its own route', (connection, url) => {
    use({ connection }).sendTest();

    expect(visit).toHaveBeenCalledWith(
        expect.objectContaining({ url, method: 'post' }),
        expect.anything(),
    );
});

it('starts a chat with the default events and sends the chosen ones', () => {
    const events = [
        { value: 'task_failed', label: 'A server task failed', default: true },
        { value: 'drift_detected', label: 'Drift was found', default: false },
    ];
    const {
        form,
        toggle,
        submit: save,
    } = use({ connection: 'discord', source: 'none', events });

    expect(form.events).toEqual(['task_failed']);
    toggle('events', 'drift_detected', true);
    toggle('events', 'task_failed', false);
    save();

    expect(submit).toHaveBeenCalledWith(expect.anything(), {
        webhook_url: '',
        locale: 'en',
        activity: 'none',
        events: ['drift_detected'],
    });
});

it('asks whether the code was entered only while one waits, one request at a time', () => {
    vi.useFakeTimers();
    use({ connection: 'google', google: { account: null, pending: null } });
    vi.advanceTimersByTime(20_000);
    expect(post).not.toHaveBeenCalled();

    use({
        connection: 'google',
        google: {
            account: null,
            pending: {
                code: 'GQVQ-JKEC',
                url: 'https://www.google.com/device',
                interval: 5,
                until: '2026-12-23T12:00:00Z',
            },
        },
    });
    vi.advanceTimersByTime(20_000);
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0][2]).toMatchObject({
        async: true,
        showProgress: false,
    });
    post.mock.calls[0][2].onFinish();
    vi.advanceTimersByTime(6_000);
    expect(post).toHaveBeenCalledTimes(2);
    vi.useRealTimers();
});
