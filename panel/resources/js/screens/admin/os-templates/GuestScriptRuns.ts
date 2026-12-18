import { computed, ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { show } from '@/routes/admin/guest-script-logs';
import type { GuestScriptRun, GuestScriptRunDetail } from '@/types/admin';
import { watch, onScopeDispose } from 'vue';
export function useGuestScriptRuns() {
    const { formatDateTime } = useDateTime();

    // English keys, translated in the template.
    const statusLabels: Record<GuestScriptRun['status'], string> = {
        running: 'Running',
        succeeded: 'Succeeded',
        failed: 'Failed',
    };
    const statusTones = {
        running: 'progress',
        succeeded: 'success',
        failed: 'danger',
    } as const;
    const kindLabels: Record<GuestScriptRun['kind'], string> = {
        operation: 'Operation',
        trial: 'Trial',
        manual: 'Run by hand',
    };
    const sourceLabels: Record<GuestScriptRun['source'], string> = {
        default: 'Default',
        published: 'Published',
        draft: 'Draft',
    };

    const open = ref(false);
    const detail = ref<GuestScriptRunDetail | null>(null);
    const loading = ref(false);
    const failed = ref(false);

    // Each details() counts up, so an older answer never replaces a newer run's.
    let request = 0;
    function clear() {
        request++;
        detail.value = null;
        loading.value = false;
    }
    watch(
        open,
        (value) => {
            if (!value) clear();
        },
        { flush: 'sync' },
    );
    onScopeDispose(clear);

    const details = async (run: GuestScriptRun) => {
        const current = ++request;
        open.value = true;
        detail.value = null;
        failed.value = false;
        loading.value = true;

        try {
            const response = await fetch(show.url(run.uuid), {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const body = (await response.json()) as GuestScriptRunDetail;

            if (current === request) {
                detail.value = body;
            }
        } catch {
            if (current === request) {
                failed.value = true;
            }
        } finally {
            if (current === request) {
                loading.value = false;
            }
        }
    };

    const duration = (run: GuestScriptRun): string | null => {
        if (!run.started_at || !run.finished_at) {
            return null;
        }

        const seconds = Math.max(
            0,
            Math.round(
                (Date.parse(run.finished_at) - Date.parse(run.started_at)) /
                    1000,
            ),
        );

        return seconds < 60
            ? `${seconds} s`
            : `${Math.floor(seconds / 60)} min ${seconds % 60} s`;
    };

    const inputsText = computed(() =>
        detail.value ? JSON.stringify(detail.value.inputs, null, 2) : '',
    );

    return {
        statusLabels,
        statusTones,
        kindLabels,
        sourceLabels,
        open,
        detail,
        loading,
        failed,
        details,
        duration,
        inputsText,
        formatDateTime,
    };
}
