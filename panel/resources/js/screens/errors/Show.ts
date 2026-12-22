import { dashboard } from '@/routes/admin';
import { router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export type Props = {
    status: 403 | 404 | 500 | 503;
    /** The number a server error is found under on the Errors page. */
    reference?: string | null;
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

    const text = computed(() => texts[props.status] ?? texts[500]);
    const signedIn = computed(() => Boolean(usePage().props.auth?.user));

    setLayoutProps({
        title: text.value.title,
        description: text.value.description,
    });
    const canRetry = computed(
        () => props.status === 500 || props.status === 503,
    );
    const retry = () => {
        if (canRetry.value) router.reload();
    };
    const recovery = computed(() => (signedIn.value ? dashboard() : null));
    return { text, signedIn, canRetry, retry, recovery };
}
