import { setLayoutProps, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { edit, testEmail } from '@/routes/admin/settings';
import { edit as connectionPage } from '@/routes/admin/settings/connections';
import { destroy, test, update } from '@/routes/admin/settings/connections';

export type ConnectionName = 'mail' | 's3' | 'sftp';

type Value = string | number | boolean | null;

/** A server the panel signs in to (docs/adr/0081); secrets never come with it. */
export type ConnectionProps = {
    connection: ConnectionName;
    values: Record<string, Value>;
    /** The secrets saved in the panel. */
    secrets: string[];
    source: 'panel' | 'env' | 'unreadable';
};

export type ConnectionField = {
    key: string;
    label: string;
    hint?: string;
    type: 'text' | 'number' | 'password' | 'textarea' | 'select' | 'checkbox';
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
} as const;

const text = (value: Value | undefined, fallback = '') =>
    value === null || value === undefined || value === ''
        ? fallback
        : String(value);

/** What the form starts with; secrets always start empty. */
function initial(
    props: Readonly<ConnectionProps>,
): Record<string, string | number | boolean> {
    const { connection, values } = props;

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
            ? 'Saved. Leave it empty to keep it while the server and account stay the same.'
            : hint;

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
    const forget = () =>
        visit('forget', destroy(props.connection), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults(initial(props));
                form.reset();
            },
        });

    return { form, heading, back, fields, submit, pending, sendTest, forget };
}
