import { router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { getActiveLanguage, trans } from 'laravel-vue-i18n';
import { computed, onUnmounted } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { edit, testEmail } from '@/routes/admin/settings';
import { edit as connectionPage } from '@/routes/admin/settings/connections';
import { destroy, test, update } from '@/routes/admin/settings/connections';
import { check, start } from '@/routes/admin/settings/google';

export type ConnectionName =
    | 'mail'
    | 's3'
    | 'sftp'
    | 'smb'
    | 'google'
    | 'telegram'
    | 'discord'
    | 'webhook';

type Value = string | number | boolean | string[] | null;

/** A server the panel signs in to (docs/adr/0081) or a chat it writes to (docs/adr/0082); secrets never come with it. */
export type ConnectionProps = {
    connection: ConnectionName;
    values: Record<string, Value>;
    /** The secrets saved in the panel. */
    secrets: string[];
    source: 'panel' | 'env' | 'unreadable' | 'none';
    /** Events a chat can get; empty for servers. */
    events: { value: string; label: string; default: boolean }[];
    /** The Google account in use and a sign-in under way (docs/adr/0083). */
    google: {
        account: string | null;
        pending: {
            code: string;
            url: string;
            interval: number;
            until: string;
        } | null;
    } | null;
};

export type ConnectionField = {
    key: string;
    label: string;
    hint?: string;
    type:
        | 'text'
        | 'number'
        | 'password'
        | 'textarea'
        | 'select'
        | 'checkbox'
        | 'checkboxes';
    placeholder?: string;
    options?: { value: string; label: string }[];
};

const HEADINGS = {
    mail: {
        title: 'Mail server',
        description:
            'Password resets, notifications and backups by email leave the panel through this server.',
        back: 'notifications',
    },
    s3: {
        title: 'S3-compatible storage',
        description:
            "Copies of the panel's own backups go to this bucket. The archives are encrypted before they leave.",
        back: 'backups',
    },
    sftp: {
        title: 'SFTP server',
        description:
            "Copies of the panel's own backups go to this server. The archives are encrypted before they leave.",
        back: 'backups',
    },
    smb: {
        title: 'Windows or NAS share (SMB)',
        description:
            "Copies of the panel's own backups go to this share. The archives are encrypted before they leave.",
        back: 'backups',
    },
    google: {
        title: 'Google Drive',
        description:
            "Copies of the panel's own backups, encrypted, and copies of server backups can go to this account.",
        back: 'backups',
    },
    telegram: {
        title: 'Telegram',
        description:
            'A bot writes the events you choose into a Telegram chat or group.',
        back: 'notifications',
    },
    discord: {
        title: 'Discord',
        description:
            'The events you choose are written into a Discord channel through its webhook.',
        back: 'notifications',
    },
    webhook: {
        title: 'Webhook',
        description:
            'The events you choose are sent as JSON to a receiver of your own, signed with a secret.',
        back: 'notifications',
    },
} as const;

/** Languages the panel is translated into, each in its own name. */
const LANGUAGES = [
    ['en', 'English'],
    ['tr', 'Türkçe'],
];

const CHATS: ConnectionName[] = ['telegram', 'discord', 'webhook'];

const text = (value: Value | undefined, fallback = '') =>
    value === null || value === undefined || value === ''
        ? fallback
        : String(value);

/** What the form starts with; secrets always start empty. */
function initial(
    props: Readonly<ConnectionProps>,
): Record<string, string | number | boolean | string[]> {
    const { connection, values } = props;

    if (CHATS.includes(connection)) {
        return {
            ...(connection === 'telegram'
                ? {
                      bot_token: '',
                      chat_id: text(values.chat_id),
                      thread_id: text(values.thread_id),
                  }
                : connection === 'discord'
                  ? { webhook_url: '' }
                  : { url: '', signing_secret: '' }),
            locale: text(values.locale, getActiveLanguage()),
            events: Array.isArray(values.events)
                ? [...values.events]
                : props.events
                      .filter((event) => event.default)
                      .map((event) => event.value),
            activity: text(values.activity, 'none'),
        };
    }

    if (connection === 'google') {
        return { client_id: text(values.client_id), client_secret: '' };
    }

    if (connection === 'smb') {
        return {
            host: text(values.host),
            share: text(values.share),
            base: text(values.base),
            domain: text(values.domain),
            username: text(values.username),
            password: '',
        };
    }

    if (connection === 'mail') {
        const known = ['smtp', 'sendmail', 'log'].includes(text(values.mailer));

        return {
            mailer: known ? text(values.mailer) : 'smtp',
            host: text(values.host),
            port: Number(text(values.port, '587')),
            encryption: text(values.encryption, 'starttls'),
            username: text(values.username),
            password: '',
            from_address: text(values.from_address),
            from_name: text(values.from_name),
        };
    }

    if (connection === 's3') {
        return {
            endpoint: text(values.endpoint),
            region: text(values.region, 'us-east-1'),
            bucket: text(values.bucket),
            prefix: text(values.prefix),
            key: text(values.key),
            secret: '',
            path_style: values.path_style !== false,
        };
    }

    return {
        host: text(values.host),
        port: Number(text(values.port, '22')),
        username: text(values.username),
        password: '',
        private_key: '',
        root: text(values.root, 'proxmotion'),
        host_fingerprint: text(values.host_fingerprint),
    };
}

export function useConnection(props: Readonly<ConnectionProps>) {
    const form = useForm(initial(props));
    useUnsavedChanges(() => form.isDirty);

    const isChat = computed(() => CHATS.includes(props.connection));
    const heading = computed(() => HEADINGS[props.connection]);
    const back = computed(() => edit(heading.value.back));
    setLayoutProps({
        breadcrumbs: [
            { title: 'Panel settings', href: edit(heading.value.back) },
            {
                title: heading.value.title,
                href: connectionPage(props.connection),
            },
        ],
    });
    const secretHint = (key: string, hint?: string) =>
        props.secrets.includes(key)
            ? isChat.value
                ? 'Saved. Leave it empty to keep it.'
                : 'Saved. Leave it empty to keep it while the server and account stay the same.'
            : hint;

    const toggle = (key: string, value: string, on: boolean) => {
        const rest = (form[key] as string[]).filter((item) => item !== value);
        form[key] = on ? [...rest, value] : rest;
    };

    const fields = computed<ConnectionField[]>(() => {
        if (props.connection === 'mail') {
            const from: ConnectionField[] = [
                {
                    key: 'from_address',
                    label: 'Sender address',
                    type: 'text',
                    placeholder: 'panel@example.com',
                    hint: 'An address this server may send from.',
                },
                { key: 'from_name', label: 'Sender name', type: 'text' },
            ];
            const mailer: ConnectionField = {
                key: 'mailer',
                label: 'Send mail through',
                type: 'select',
                options: [
                    { value: 'smtp', label: trans('An SMTP server') },
                    {
                        value: 'sendmail',
                        label: trans('Sendmail on this server'),
                    },
                    {
                        value: 'log',
                        label: trans('Nothing: write it to the log'),
                    },
                ],
            };

            if (form.mailer === 'log') return [mailer];
            if (form.mailer === 'sendmail') return [mailer, ...from];

            return [
                mailer,
                {
                    key: 'encryption',
                    label: 'Encryption',
                    type: 'select',
                    options: [
                        {
                            value: 'starttls',
                            label: trans('STARTTLS (usually port 587)'),
                        },
                        {
                            value: 'tls',
                            label: trans('TLS (usually port 465)'),
                        },
                        {
                            value: 'auto',
                            label: trans('Only when the server offers it'),
                        },
                    ],
                },
                {
                    key: 'host',
                    label: 'Server',
                    type: 'text',
                    placeholder: 'smtp.example.com',
                },
                { key: 'port', label: 'Port', type: 'number' },
                {
                    key: 'username',
                    label: 'User name',
                    type: 'text',
                    hint: 'Leave it empty when the server asks for none.',
                },
                {
                    key: 'password',
                    label: 'Password',
                    type: 'password',
                    hint: secretHint('password'),
                },
                ...from,
            ];
        }

        if (isChat.value) {
            const service: ConnectionField[] =
                props.connection === 'telegram'
                    ? [
                          {
                              key: 'bot_token',
                              label: 'Bot token',
                              type: 'password',
                              hint: secretHint(
                                  'bot_token',
                                  'Create a bot with @BotFather in Telegram; it answers with the token.',
                              ),
                          },
                          {
                              key: 'chat_id',
                              label: 'Chat ID',
                              type: 'text',
                              placeholder: '-1001234567890',
                              hint: 'The number of the chat or group, or @name of a public channel. The bot must be a member.',
                          },
                          {
                              key: 'thread_id',
                              label: 'Topic ID',
                              type: 'text',
                              hint: 'Only for groups with topics.',
                          },
                      ]
                    : props.connection === 'webhook'
                      ? [
                            {
                                key: 'url',
                                label: 'Webhook address',
                                type: 'password',
                                hint: props.secrets.includes('url')
                                    ? 'Saved. Leave both empty to keep them; a new address needs its secret too.'
                                    : 'An HTTPS address that answers with a 2xx status.',
                            },
                            {
                                key: 'signing_secret',
                                label: 'Signing secret',
                                type: 'password',
                                hint: 'At least 24 characters. The receiver checks the Proxmotion-Signature header with it.',
                            },
                        ]
                      : [
                            {
                                key: 'webhook_url',
                                label: 'Webhook address',
                                type: 'password',
                                hint: secretHint(
                                    'webhook_url',
                                    'In Discord: channel settings, Integrations, Webhooks, Copy webhook URL.',
                                ),
                            },
                        ];

            return [
                ...service,
                {
                    key: 'locale',
                    label: 'Language of the messages',
                    type: 'select',
                    options: LANGUAGES.map(([value, label]) => ({
                        value,
                        label,
                    })),
                },
                {
                    key: 'activity',
                    label: 'Activity log',
                    type: 'select',
                    options: [
                        { value: 'none', label: trans('Do not send') },
                        {
                            value: 'security',
                            label: trans(
                                'Sign-ins, access, settings and the panel itself',
                            ),
                        },
                        { value: 'all', label: trans('Every entry') },
                    ],
                    hint: 'New entries are collected and sent once a minute: time, action, record and who did it.',
                },
                {
                    key: 'events',
                    label: 'Events',
                    type: 'checkboxes',
                    options: props.events.map(({ value, label }) => ({
                        value,
                        label: trans(label),
                    })),
                },
            ];
        }

        if (props.connection === 'google') {
            return [
                {
                    key: 'client_id',
                    label: 'Client ID',
                    type: 'text',
                    placeholder: '1234567890-abc.apps.googleusercontent.com',
                    hint: 'In the Google Cloud console: switch on the Google Drive API, then create an OAuth client of the type TVs and Limited Input devices.',
                },
                {
                    key: 'client_secret',
                    label: 'Client secret',
                    type: 'password',
                    hint: secretHint('client_secret'),
                },
            ];
        }

        if (props.connection === 'smb') {
            return [
                {
                    key: 'host',
                    label: 'Server',
                    type: 'text',
                    placeholder: 'nas.example.com',
                    hint: 'A Windows server or a NAS such as QNAP or Synology, on port 445.',
                },
                {
                    key: 'share',
                    label: 'Share',
                    type: 'text',
                    placeholder: 'backups',
                },
                {
                    key: 'base',
                    label: 'Folder',
                    type: 'text',
                    hint: 'It has to exist on the share. Leave it empty for the share itself.',
                },
                {
                    key: 'domain',
                    label: 'Domain',
                    type: 'text',
                    hint: 'Only for accounts of a Windows domain.',
                },
                { key: 'username', label: 'User name', type: 'text' },
                {
                    key: 'password',
                    label: 'Password',
                    type: 'password',
                    hint: secretHint('password'),
                },
            ];
        }

        if (props.connection === 's3') {
            return [
                {
                    key: 'endpoint',
                    label: 'Endpoint',
                    type: 'text',
                    placeholder: 'https://s3.example.com',
                    hint: 'Leave it empty for Amazon S3.',
                },
                { key: 'region', label: 'Region', type: 'text' },
                { key: 'bucket', label: 'Bucket', type: 'text' },
                {
                    key: 'prefix',
                    label: 'Folder',
                    type: 'text',
                    placeholder: 'proxmotion',
                },
                { key: 'key', label: 'Access key', type: 'text' },
                {
                    key: 'secret',
                    label: 'Secret key',
                    type: 'password',
                    hint: secretHint('secret'),
                },
                {
                    key: 'path_style',
                    label: 'Bucket name in the path (most S3-compatible servers)',
                    type: 'checkbox',
                },
            ];
        }

        return [
            {
                key: 'host',
                label: 'Server',
                type: 'text',
                placeholder: 'backup.example.com',
            },
            { key: 'port', label: 'Port', type: 'number' },
            { key: 'username', label: 'User name', type: 'text' },
            {
                key: 'root',
                label: 'Folder',
                type: 'text',
                hint: 'It has to exist on the server, and the account must be able to write to it.',
            },
            {
                key: 'host_fingerprint',
                label: 'Host key fingerprint',
                type: 'text',
                placeholder: 'SHA256:…',
                hint: 'From ssh-keygen -lf on the server, so that copies never go to another one.',
            },
            {
                key: 'password',
                label: 'Password',
                type: 'password',
                hint: secretHint('password', 'Or a private key below.'),
            },
            {
                key: 'private_key',
                label: 'Private key',
                type: 'textarea',
                placeholder: '-----BEGIN OPENSSH PRIVATE KEY-----',
                hint: secretHint(
                    'private_key',
                    'Without a passphrase. Saving a new one replaces a saved password.',
                ),
            },
        ];
    });

    const submit = () => {
        if (form.processing) return;
        form.transform((data) =>
            Object.fromEntries(fields.value.map(({ key }) => [key, data[key]])),
        ).submit(update(props.connection), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults(initial(props));
                form.reset();
            },
        });
    };

    const { pending, visit } = usePendingVisit();
    /** Send a test mail to oneself, or write a test file to the backup target. */
    const sendTest = () =>
        visit(
            'test',
            props.connection === 'mail' ? testEmail() : test(props.connection),
            { preserveScroll: true, preserveState: true },
        );
    /** Get a code to enter on the page of Google. */
    const signIn = () =>
        visit('google', start(), { preserveScroll: true, preserveState: true });
    // The code is entered in another tab: ask until it was, or has expired.
    const waiting = computed(() => props.google?.pending ?? null);
    let asking = false;
    const timer = setInterval(() => {
        if (!waiting.value || asking || pending.value) return;
        asking = true;
        router.post(
            check().url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                // Never cancels a page the Owner is going to meanwhile.
                async: true,
                showProgress: false,
                onFinish: () => (asking = false),
            },
        );
    }, 6000);
    onUnmounted(() => clearInterval(timer));
    const forget = () =>
        visit('forget', destroy(props.connection), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults(initial(props));
                form.reset();
            },
        });

    return {
        form,
        heading,
        back,
        fields,
        isChat,
        toggle,
        submit,
        pending,
        sendTest,
        signIn,
        forget,
    };
}
