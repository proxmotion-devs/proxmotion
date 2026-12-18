import { draftConfirmation, useDraftRun } from './confirmation';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref, watch } from 'vue';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import {
    destroy,
    discard,
    draft as saveDraft,
    move,
    publish,
    run,
} from '@/routes/admin/os-templates/custom-scripts';
import type {
    CustomScript,
    GuestScriptEvent,
    GuestScriptRun,
    OsPlatform,
    ScriptServerOption,
} from '@/types/admin';
import { fields } from '../infrastructure';

export type CustomScriptCardProps = {
    template: { uuid: string; platform: OsPlatform };
    script: CustomScript;
    runs: GuestScriptRun[];
    servers: ScriptServerOption[];
    eventTitles: Record<GuestScriptEvent, string>;
    canTrace: boolean;
    maxBytes: number;
    first: boolean;
    last: boolean;
};
export function useCustomScript(
    props: Readonly<CustomScriptCardProps>,
    started: (after: string | null) => void,
) {
    const route = [props.template.uuid, props.script.uuid] as [string, string];

    // The editor shows the draft when there is one, otherwise what runs now.
    const shown = () => props.script.draft ?? props.script.content ?? '';
    const form = useForm({ script: shown() });
    useUnsavedChanges(() => form.isDirty);

    // After a reload the editor follows what was saved, published or discarded.
    watch([() => props.script.draft, () => props.script.content], () => {
        form.defaults({ script: shown() });
        form.reset();
    });

    const tryOn = reactive({
        server: props.servers[0]?.value ?? null,
        trace: false,
    });

    const visit = (action: Parameters<typeof router.visit>[0]) =>
        router.visit(action, { preserveScroll: true });

    const save = () => {
        if (!form.processing && form.isDirty)
            form.submit(saveDraft(route), { preserveScroll: true });
    };
    const publishDraft = () => {
        if (!form.isDirty) visit(publish(route));
    };
    const discardDraft = () => visit(discard(route));
    const moveTo = (direction: 'up' | 'down') =>
        router.visit(move(route), {
            data: { direction },
            preserveScroll: true,
        });

    // A draft runs on a server that is not a test server only with its hostname typed again.
    const { draftRun, requestConfirmation, clear } = useDraftRun();
    const draftRunOpen = computed({
        get: () => draftRun.value !== null,
        set: (value: boolean) => {
            if (!value) {
                clear();
            }
        },
    });

    const tryScript = () => {
        const after = props.runs[0]?.uuid ?? null;
        const action = run(route);
        const data = {
            server: tryOn.server,
            draft: props.script.draft !== null,
            trace: props.canTrace && tryOn.trace,
        };
        const server = props.servers.find((item) => item.value === data.server);

        if (!server || form.isDirty) return;
        if (data.draft && !server.test) {
            const hostname = server.hostname;
            const draft = props.script.draft;
            const templateId = props.template.uuid;
            requestConfirmation(
                draftConfirmation(server.hostname, action, data, () =>
                    started(after),
                ),
                () =>
                    props.template.uuid === templateId &&
                    props.script.uuid === route[1] &&
                    props.script.draft === draft &&
                    !form.isDirty &&
                    tryOn.server === data.server &&
                    props.servers.some(
                        (s) =>
                            s.value === data.server &&
                            s.hostname === hostname &&
                            !s.test,
                    ),
            );

            return;
        }

        router.visit(action, {
            data,
            preserveScroll: true,
            onSuccess: () => started(after),
        });
    };

    // Questions before a script changes what runs on every server of the template.
    const asking = ref<{
        title: string;
        description: string;
        confirmLabel: string;
        destructive: boolean;
        go: () => void;
    } | null>(null);
    const askingOpen = computed({
        get: () => asking.value !== null,
        set: (value: boolean) => {
            if (!value) {
                asking.value = null;
            }
        },
    });
    const askPublish = (go: () => void) =>
        (asking.value = {
            title: 'Publish the draft?',
            description: trans(
                'From now on it runs instead of the script that runs now, on every server of this template.',
            ),
            confirmLabel: 'Publish',
            destructive: false,
            go,
        });
    const askDiscard = (go: () => void) =>
        (asking.value = {
            title: 'Discard the draft?',
            description: trans(
                'The draft is deleted. Servers keep running the script that runs now.',
            ),
            confirmLabel: 'Discard draft',
            destructive: true,
            go,
        });

    const bytes = (text: string) => new TextEncoder().encode(text).length;

    const remove = (finish: () => void) =>
        router.visit(destroy(route), {
            preserveScroll: true,
            onFinish: finish,
        });
    return {
        form: fields(form, ['script', 'isDirty']),
        tryOn,
        moveTo,
        draftRun,
        draftRunOpen,
        tryScript,
        asking,
        askingOpen,
        askPublish,
        askDiscard,
        bytes,
        remove,
        save,
        publishDraft,
        discardDraft,
    };
}
