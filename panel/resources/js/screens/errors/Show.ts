import { login } from '@/routes';
import { dashboard } from '@/routes/admin';
import { router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, watch } from 'vue';

/** How often a page in maintenance looks whether the panel is back. */
const CHECK_MS = 5_000;

export type Props = {
    status: 403 | 404 | 500 | 503;
    /** The number a server error is found under on the Errors page. */
    reference?: string | null;
    /** In maintenance: an upgrade failed and waits for an administrator. */
    stopped?: boolean;
};

export function useShow(props: Readonly<Props>) {
    // English keys, translated by the layout and below.
    const texts = {
        403: {
            title: 'This is not allowed',
            description:
                'The panel refused this request. If it should be possible, check the state of what you opened.',
        },
        404: {
            title: 'Page not found',
            description:
                'This page or record does not exist, or it was deleted in the meantime.',
        },
        500: {
            title: 'Something went wrong',
            description:
                'The panel could not finish this request. The error was logged; try again, and look at the panel log if it keeps happening.',
        },
        503: {
            title: 'The panel is being updated',
            description:
                'It is in maintenance mode for a moment. This page works again once the update has finished.',
        },
    } as const;

    const stopped = {
        title: 'The update stopped',
        description:
            'The panel stays closed until an administrator finishes or undoes the update on the server.',
    } as const;

    const text = computed(() =>
        props.status === 503 && props.stopped
            ? stopped
            : (texts[props.status] ?? texts[500]),
    );
    const signedIn = computed(() => Boolean(usePage().props.auth?.user));

    setLayoutProps({
        title: text.value.title,
        description: text.value.description,
    });
    const canRetry = computed(
        () => props.status === 500 || props.status === 503,
    );
    const retry = () => {
        if (props.status === 503) {
            // The answer in maintenance may come from the new release
            // already: only a full load brings its scripts too.
            window.location.reload();
        } else if (canRetry.value) {
            router.reload();
        }
    };

    // Asks another page: this one may be a link that works only once.
    let checks: ReturnType<typeof setInterval> | undefined;
    const check = async () => {
        try {
            const answer = await fetch(login().url, {
                cache: 'no-store',
                redirect: 'manual',
            });

            if (answer.status < 500 && checks !== undefined) {
                clearInterval(checks);
                checks = undefined;
                retry();
            }
        } catch {
            // Not back yet.
        }
    };
    watch(
        () => props.status,
        (status) => {
            clearInterval(checks);
            checks =
                status === 503
                    ? setInterval(() => void check(), CHECK_MS)
                    : undefined;
        },
        { immediate: true },
    );
    onBeforeUnmount(() => {
        clearInterval(checks);
        checks = undefined;
    });
    const recovery = computed(() => (signedIn.value ? dashboard() : null));
    return { text, signedIn, canRetry, retry, recovery };
}
