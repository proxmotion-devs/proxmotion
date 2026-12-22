import { useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref, watchEffect } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { usePermissions } from '@/composables/usePanelContext';
import { usePendingVisit } from '@/lib/pendingVisit';
import { serverNow } from '@/lib/serverClock';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { update } from '@/routes/admin/maintenance';

function useMaintenanceState() {
    const page = usePage();
    const { can } = usePermissions();
    const state = computed(() => page.props.customerMaintenance);
    const expired = ref(false);

    // A page may stay open past the end without another Inertia visit.
    onMounted(() => {
        watchEffect((cleanup) => {
            const until = state.value?.until;
            expired.value = false;
            if (!until) return;
            const deadline = Date.parse(until);
            let timer: ReturnType<typeof setTimeout>;
            function check() {
                const remaining = deadline - serverNow();
                if (remaining <= 0) {
                    expired.value = true;
                    return;
                }
                timer = setTimeout(check, Math.min(remaining, 86400000));
            }
            check();
            cleanup(() => clearTimeout(timer));
        });
    });

    return {
        state,
        active: computed(() => state.value?.active === true && !expired.value),
        canManage: computed(() => can('maintenance.manage')),
        zone: computed(() => page.props.timezone ?? 'UTC'),
    };
}

export function useMaintenanceBanner() {
    const { state, active, canManage, zone } = useMaintenanceState();
    const { formatDateTime } = useDateTime();
    const { visit, pending } = usePendingVisit();
    const end = () =>
        visit('end', update(), {
            data: { active: false },
            preserveState: true,
        });
    const duration = computed(() =>
        state.value?.until
            ? trans('Ends :time (:zone)', {
                  time: formatDateTime(state.value.until),
                  zone: zone.value,
              })
            : trans('No end time set'),
    );

    return { active, canManage, duration, end, pending };
}

export function useMaintenanceControl() {
    const { state, active, canManage, zone } = useMaintenanceState();
    const open = ref(false);
    const form = useForm({ active: true, message: '', until: '' });
    useUnsavedChanges(() => form.isDirty);
    const explanation = computed(() =>
        trans(
            'Customers can still view servers, retrieve passwords and cancel app operations. They cannot start changes, open new consoles or request backup downloads. Billing, staff operations and queued work continue.',
        ),
    );
    function start() {
        if (form.processing || active.value || !canManage.value) return;
        form.submit(update(), {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
                form.reset();
            },
        });
    }

    return { state, active, canManage, zone, explanation, open, form, start };
}
