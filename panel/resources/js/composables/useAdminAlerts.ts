import { router, usePage } from '@inertiajs/vue3';
import { computed, reactive, readonly } from 'vue';
import { actionErrors } from '@/lib/actionErrors';
import { activeAlerts } from '@/lib/alerts';
import {
    dismiss as dismissAlert,
    restore as restoreAlert,
} from '@/routes/admin/dashboard/attention';
import type { AlertItem } from '@/types/dashboard';

export function useAdminAlerts() {
    const page = usePage();

    const alerts = computed(
        () => (page.props.alerts as AlertItem[] | undefined) ?? [],
    );
    const active = computed(() => activeAlerts(alerts.value));

    const ignored = computed(() =>
        alerts.value.filter((alert) => alert.dismissed),
    );
    const critical = computed(() =>
        active.value.some((alert) => alert.level === 'critical'),
    );
    const pending = reactive(new Set<string>());
    const errors = reactive(new Map<string, string>());
    const failed = reactive(new Set<string>());
    function change(item: AlertItem, restore: boolean) {
        const key = item.key;
        if (
            pending.has(key) ||
            !(restore ? ignored : active).value.some((a) => a.key === key)
        )
            return;

        const options = {
            preserveScroll: true,
            onStart: () => {
                pending.add(key);
                errors.delete(key);
                failed.delete(key);
            },
            ...actionErrors((message) => {
                errors.set(key, message);
                failed.add(key);
            }),
            onFinish: () => {
                pending.delete(key);
            },
        };
        if (restore) router.delete(restoreAlert(key).url, options);
        else router.post(dismissAlert(key).url, {}, options);
    }
    return {
        active,
        dismissed: ignored,
        critical,
        activeCount: computed(() => active.value.length),
        dismissedCount: computed(() => ignored.value.length),
        pending: readonly(pending),
        failed: readonly(failed),
        errors: readonly(errors),
        dismiss: (alert: AlertItem) => change(alert, false),
        restore: (alert: AlertItem) => change(alert, true),
    };
}
