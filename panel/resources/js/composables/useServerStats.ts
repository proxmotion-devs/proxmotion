import {
    computed,
    getCurrentInstance,
    inject,
    onMounted,
    ref,
    shallowRef,
    toValue,
    watch,
} from 'vue';
import type { InjectionKey, MaybeRefOrGetter } from 'vue';
import { echo, onConnection } from '@/lib/echo';
import { stats as statsRoute } from '@/routes/admin/servers';
import type {
    ServerDiskUsage,
    ServerStats,
    ServerStatsPoint,
} from '@/types/admin';

/** How often the page asks while the socket is connected: only to stay watched. */
export const WATCH_MS = 30_000;
/** How often the page asks without a socket (docs/adr/0036 §5). */
export const POLL_MS = 10_000;
/** The sparklines show the last hour. */
export const HISTORY_MS = 60 * 60 * 1000;
/**
 * How soon the page asks again while a running server's disk space is not known
 * yet: the panel asks the guest agent only after its answer (docs/adr/0036 §7).
 */
export const DISK_WAIT_MS = 2_000;
/** At most this many quick requests in a row, for a guest agent that hangs. */
export const DISK_WAITS = 5;

type Answer = {
    stats: ServerStats | null;
    disk?: ServerDiskUsage | null;
    history: ServerStatsPoint[];
};

/**
 * Live figures of one server: the last hour once, then each sample pushed on
 * the server's channel, or asked for every 10 seconds without a socket. Disk
 * space comes only with the answers to those requests (it is never pushed), so
 * while a running server's is not known yet the page asks again after 2 s.
 */
function openStream(serverUuid: string) {
    const stats = ref<ServerStats | null>(null);
    const disk = ref<ServerDiskUsage | null>(null);
    const history = ref<ServerStatsPoint[]>([]);
    /** Whether the socket is connected (figures are pushed). */
    const live = ref(false);
    /** False until the first answer, so the cards can say they are loading. */
    const loaded = ref(false);
    const failed = ref(false);

    let timer: ReturnType<typeof setTimeout> | null = null;
    const abort = new AbortController();
    let loading = false;
    /** Quick requests left while the disk space is not known yet. */
    let diskWaits = DISK_WAITS;
    let waitingForDisk = false;
    let stopListening: (() => void) | null = null;
    const channel = `admin.servers.${serverUuid}`;

    const add = (sample: ServerStats) => {
        if (
            abort.signal.aborted ||
            (stats.value !== null && sample.time <= stats.value.time)
        ) {
            return;
        }

        stats.value = sample;
        history.value = [
            ...history.value.filter(
                (point) => point.time > sample.time - HISTORY_MS,
            ),
            sample,
        ];
    };

    const schedule = () => {
        if (timer !== null) {
            clearTimeout(timer);
        }

        if (abort.signal.aborted || loading) {
            return;
        }

        if (waitingForDisk && diskWaits > 0) {
            diskWaits--;
            timer = setTimeout(load, DISK_WAIT_MS);
        } else {
            timer = setTimeout(load, live.value ? WATCH_MS : POLL_MS);
        }
    };

    async function load(withHistory = false): Promise<void> {
        if (abort.signal.aborted || loading) return;
        loading = true;
        try {
            const response = await fetch(
                statsRoute.url(serverUuid, {
                    query: withHistory ? { history: 1 } : {},
                }),
                {
                    signal: abort.signal,
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                },
            );

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as Answer;

            if (abort.signal.aborted) return;
            if (withHistory) {
                // A socket sample can arrive before the initial history response.
                const first = history.value[0]?.time ?? Infinity;
                history.value = [
                    ...answer.history.filter((point) => point.time < first),
                    ...history.value,
                ];
            }

            // Without figures the panel sends no disk space either: keep the last one.
            if (answer.stats !== null) {
                add(answer.stats);
                disk.value = answer.disk ?? null;
            }

            waitingForDisk =
                answer.stats?.status === 'running' && disk.value === null;

            if (!waitingForDisk) {
                diskWaits = DISK_WAITS;
            }

            failed.value = false;
        } catch {
            if (!abort.signal.aborted) failed.value = true;
        } finally {
            loading = false;
            if (!abort.signal.aborted) {
                loaded.value = true;
                schedule();
            }
        }
    }

    const connection = echo();

    if (connection !== null) {
        connection
            .private(channel)
            .listen('.stats.updated', (sample: ServerStats) => add(sample));

        // Back to polling while the socket is down, and back again once it reconnects.
        stopListening = onConnection(connection, (connected) => {
            if (!abort.signal.aborted && connected !== live.value) {
                live.value = connected;

                if (loaded.value) {
                    schedule();
                }
            }
        });
    }

    void load(true);
    function close() {
        abort.abort();

        if (timer !== null) {
            clearTimeout(timer);
        }

        stopListening?.();
        connection?.leave(channel);
    }

    return { stats, disk, history, live, loaded, failed, close, users: 0 };
}

type Stream = ReturnType<typeof openStream>;
const streamsKey: InjectionKey<Map<string, Stream>> = Symbol('server stats');

// Keep subscriptions local to this Vue app. An outgoing card must not leave
// a channel while another card in the same panel is still using it.
export function useServerStats(
    source: MaybeRefOrGetter<string | null | undefined>,
) {
    let streams = inject(streamsKey, null);
    if (!streams) {
        streams = new Map<string, Stream>();
        getCurrentInstance()!.appContext.app.provide(streamsKey, streams);
    }
    const current = shallowRef<Stream>();
    onMounted(() => {
        watch(
            () => toValue(source),
            (uuid, _, cleanup) => {
                if (!uuid) return;
                const stream = streams.get(uuid) ?? openStream(uuid);
                streams.set(uuid, stream);
                stream.users++;
                current.value = stream;
                cleanup(() => {
                    current.value = undefined;
                    if (--stream.users === 0) {
                        streams.delete(uuid);
                        stream.close();
                    }
                });
            },
            { immediate: true, flush: 'sync' },
        );
    });
    return {
        stats: computed(() => current.value?.stats.value ?? null),
        disk: computed(() => current.value?.disk.value ?? null),
        history: computed(() => current.value?.history.value ?? []),
        live: computed(() => current.value?.live.value ?? false),
        loaded: computed(() => current.value?.loaded.value ?? false),
        failed: computed(() => current.value?.failed.value ?? false),
    };
}
