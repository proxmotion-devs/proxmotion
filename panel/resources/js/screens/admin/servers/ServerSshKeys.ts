import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch, onScopeDispose } from 'vue';
import { sshKeys as sshKeysRoute } from '@/routes/admin/servers';
import { guest as guestRoute } from '@/routes/admin/servers/ssh-keys';
import type {
    GuestSshKey,
    GuestSshKeys,
    ServerSshKeys,
    SshKey,
} from '@/types/admin';

export type ServerSshKeysProps = {
    server: string;
    sshKeys: ServerSshKeys;
    /** A change_ssh_keys task is queued or running. */
    changing?: boolean;
    disabled?: boolean;
};
/** A change_ssh_keys task writes the updated keys into the
 * server and the list changes once that succeeded. *Read from the server*
 * shows the keys really inside it (§11): managed keys it lacks, and keys
 * only it has, which the panel can take over.
 */
export function useServerSshKeys(props: Readonly<ServerSshKeysProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    // Key types as people know them; security keys (FIDO) get a note.
    const TYPES: Record<string, { name: string; securityKey: boolean }> = {
        'ssh-ed25519': { name: 'Ed25519', securityKey: false },
        'ssh-rsa': { name: 'RSA', securityKey: false },
        'ecdsa-sha2-nistp256': { name: 'ECDSA P-256', securityKey: false },
        'ecdsa-sha2-nistp384': { name: 'ECDSA P-384', securityKey: false },
        'ecdsa-sha2-nistp521': { name: 'ECDSA P-521', securityKey: false },
        'sk-ssh-ed25519@openssh.com': { name: 'Ed25519', securityKey: true },
        'sk-ecdsa-sha2-nistp256@openssh.com': {
            name: 'ECDSA P-256',
            securityKey: true,
        },
    };
    const typeOf = (key: SshKey) =>
        TYPES[key.type] ?? { name: key.type, securityKey: false };

    const keys = computed(() => props.sshKeys.keys);
    const full = computed(() => keys.value.length >= props.sshKeys.max);

    // The filter appears once the list is long enough to need one.
    const FILTER_FROM = 6;
    const filter = ref('');
    const shown = computed(() => {
        const needle = filter.value.trim().toLowerCase();

        return keys.value
            .map((key, index) => ({ key, position: index + 1 }))
            .filter(
                ({ key }) =>
                    needle === '' ||
                    [key.comment, key.type, key.fingerprint].some((value) =>
                        value.toLowerCase().includes(needle),
                    ),
            );
    });

    const form = useForm({ ssh_keys: [] as string[] });

    const adding = ref(false);
    const newKeys = ref('');

    const openAdd = () => {
        form.clearErrors();
        newKeys.value = '';
        adding.value = true;
    };

    const pending = () => blocked() || props.changing || form.processing;
    const add = () => {
        if (pending() || full.value || !newKeys.value.trim()) return;
        form.ssh_keys = [
            ...keys.value.map((key) => key.public_key),
            newKeys.value,
        ];
        form.submit(sshKeysRoute(props.server), {
            preserveScroll: true,
            onSuccess: () => (adding.value = false),
        });
    };

    const deleting = ref<SshKey | null>(null);
    const deleteOpen = computed({
        get: () => deleting.value !== null,
        set: (open: boolean) => {
            if (!open) {
                deleting.value = null;
            }
        },
    });

    const startDelete = (key: SshKey) => {
        form.clearErrors();
        deleting.value = key;
    };

    const remove = () => {
        const key = deleting.value;

        if (
            pending() ||
            !key ||
            !keys.value.some((k) => k.fingerprint === key.fingerprint)
        ) {
            return;
        }

        form.ssh_keys = keys.value
            .filter((other) => other.fingerprint !== key.fingerprint)
            .map((other) => other.public_key);
        form.submit(sshKeysRoute(props.server), {
            preserveScroll: true,
            // On an error the dialog stays open and shows it.
            onSuccess: () => (deleting.value = null),
        });
    };

    // The panel's refusal: about the list, or about one of its keys (ssh_keys.N).
    const error = computed(() => {
        const errors = form.errors as Record<string, string>;

        return (
            errors.ssh_keys ??
            Object.entries(errors).find(([field]) =>
                field.startsWith('ssh_keys.'),
            )?.[1] ??
            null
        );
    });

    // What reading the server found; stale (and dropped) once the list changes.
    const found = ref<GuestSshKeys | null>(null);
    const reading = ref(false);
    const readError = ref<string | null>(null);

    let request: AbortController | undefined;
    function invalidate() {
        request?.abort();
        request = undefined;
        reading.value = false;
        found.value = null;
        readError.value = null;
        deleting.value = null;
        adding.value = false;
        newKeys.value = '';
    }
    watch(
        [
            () => props.sshKeys,
            () => props.server,
            () => props.changing,
            blocked,
        ],
        invalidate,
        { flush: 'sync' },
    );
    onScopeDispose(invalidate);

    const readFromServer = async () => {
        if (pending() || reading.value) return;
        const controller = new AbortController();
        request = controller;
        reading.value = true;
        readError.value = null;

        try {
            const response = await fetch(guestRoute.url(props.server), {
                signal: controller.signal,
                headers: { Accept: 'application/json' },
            });
            const body = await response.json().catch(() => ({}));

            if (controller.signal.aborted) return;
            if (response.ok) {
                found.value = body as GuestSshKeys;
            } else {
                readError.value =
                    body.message ??
                    trans('The keys inside the server could not be read.');
            }
        } catch {
            if (controller.signal.aborted) return;
            readError.value = trans(
                'The keys inside the server could not be read.',
            );
        } finally {
            if (request === controller) {
                request = undefined;
                reading.value = false;
            }
        }
    };

    const missing = computed(() => new Set(found.value?.missing ?? []));
    const unmanaged = computed(
        () => found.value?.keys.filter((key) => !key.managed) ?? [],
    );

    // The panel takes over keys found inside: the script finds them there and changes nothing.
    const manage = (selected: GuestSshKey[]) => {
        if (
            pending() ||
            !selected.length ||
            keys.value.length + selected.length > props.sshKeys.max ||
            selected.some((key) => !unmanaged.value.includes(key))
        )
            return;
        form.clearErrors();
        form.ssh_keys = [
            ...keys.value.map((key) => key.public_key),
            ...selected.map((key) => key.public_key),
        ];
        form.submit(sshKeysRoute(props.server), { preserveScroll: true });
    };

    return {
        typeOf,
        keys,
        full,
        FILTER_FROM,
        filter,
        shown,
        form,
        adding,
        newKeys,
        openAdd,
        add,
        deleting,
        deleteOpen,
        startDelete,
        remove,
        error,
        found,
        reading,
        readError,
        readFromServer,
        missing,
        unmanaged,
        manage,
    };
}
