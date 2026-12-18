import { type Ref, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { formatPercent } from '@/lib/format';
import { show } from '@/routes/admin/app-logs';
import type { AppLogChunk } from '@/types/admin';

export type AppLogProps = {
    heading: string;
    /** The logs to choose from (install attempts), newest first. */
    logs: { value: string; label: string }[];
};
/**
 * What an app script printed inside the server (docs/adr/0021). While the
 * script runs, the dialog asks for the new output every few seconds and
 * keeps the view at the end unless the administrator scrolled up.
 */
export function useAppLog(props: Readonly<AppLogProps>, open: Ref<boolean>) {
    const POLL_MS = 2000;

    const selected = ref<string | null>(null);
    const text = ref('');
    const cursor = ref<number | null>(null);
    const live = ref(false);
    const step = ref<string | null>(null);
    const progress = ref(0);
    const loading = ref(false);
    const failed = ref(false);
    const view = ref<HTMLElement | null>(null);
    let timer: ReturnType<typeof setTimeout> | null = null;
    // Answers for a log that is no longer shown are dropped.
    let generation = 0;
    let controller: AbortController | undefined;

    const stop = () => {
        controller?.abort();
        controller = undefined;
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    };

    const atEnd = () =>
        view.value === null ||
        view.value.scrollHeight -
            view.value.scrollTop -
            view.value.clientHeight <
            40;

    const load = async () => {
        const log = selected.value;

        if (log === null) {
            return;
        }

        const current = generation;
        controller = new AbortController();
        const follow = atEnd();
        loading.value = true;

        let stopRetry = false;

        try {
            const response = await fetch(
                show.url(log, {
                    query:
                        cursor.value === null ? {} : { cursor: cursor.value },
                }),
                {
                    signal: controller.signal,
                    headers: { Accept: 'application/json' },
                },
            );

            if (current !== generation) {
                return;
            }

            if (!response.ok) {
                if ([401, 403, 404, 422].includes(response.status)) {
                    stopRetry = true;
                }
                throw new Error(String(response.status));
            }

            const chunk = (await response.json()) as AppLogChunk;
            if (current !== generation) return;
            text.value = chunk.reset ? chunk.text : text.value + chunk.text;
            cursor.value = chunk.cursor;
            live.value = chunk.live;
            step.value = chunk.step;
            progress.value = chunk.progress;
            failed.value = false;

            if (follow) {
                await nextTick();
                if (current !== generation) return;
                view.value?.scrollTo({ top: view.value.scrollHeight });
            }
        } catch {
            if (current === generation) {
                failed.value = true;
            }
        } finally {
            if (current === generation) {
                loading.value = false;

                if (open.value && !stopRetry && (live.value || failed.value)) {
                    timer = setTimeout(load, POLL_MS);
                }
            }
        }
    };

    watch(
        [open, () => props.logs.map((log) => log.value).join(',')],
        () => {
            selected.value = open.value ? (props.logs[0]?.value ?? null) : null;
        },
        { immediate: true },
    );
    watch(
        [open, selected],
        () => {
            stop();
            generation++;
            text.value = '';
            cursor.value = null;
            live.value = false;
            failed.value = false;
            loading.value = false;
            step.value = null;
            progress.value = 0;
            if (open.value && selected.value !== null) void load();
        },
        { immediate: true },
    );
    onBeforeUnmount(() => {
        generation++;
        stop();
    });

    const download = () => {
        const url = URL.createObjectURL(
            new Blob([text.value], { type: 'text/plain;charset=utf-8' }),
        );
        const link = document.createElement('a');
        link.href = url;
        link.download = `${props.heading.replace(/[^\w.-]+/g, '-')}.log`;
        link.click();
        URL.revokeObjectURL(url);
    };

    return {
        selected,
        text,
        live,
        step,
        progress,
        loading,
        failed,
        view,
        download,
        formatPercent,
    };
}
