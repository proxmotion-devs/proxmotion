import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import type { ReinstallLimitState } from '@/types/admin';
import { reinstallLimit as send } from '@/routes/admin/servers';
import { reset as resetLimit } from '@/routes/admin/servers/reinstall-limit';
export type ServerReinstallLimitProps = {
    limit: ReinstallLimitState;
    server: string;
};
export function useServerReinstallLimit(
    props: Readonly<ServerReinstallLimitProps>,
) {
    const server = props.server;
    const blocked = () => props.server !== server;

    const { formatDateTime } = useDateTime();

    const describe = (count: number | null, days: number | null): string =>
        count === null || days === null
            ? trans('unlimited')
            : count === 0
              ? trans('none')
              : trans(':count in :days days', {
                    count: String(count),
                    days: String(days),
                });

    const summary = computed(() => {
        const { limit, period_days: days, used } = props.limit;

        if (limit === null || days === null) {
            return trans(
                'The billing system may reinstall this server without a limit.',
            );
        }

        if (limit === 0) {
            return trans('The billing system may not reinstall this server.');
        }

        return trans(
            ':used of :limit reinstalls used in the last :days days.',
            {
                used: String(used ?? 0),
                limit: String(limit),
                days: String(days),
            },
        );
    });

    const sourceLabel = computed(() =>
        props.limit.source === 'server'
            ? trans('Set for this server')
            : props.limit.has_package
              ? trans("The package's limit")
              : trans('No package: unlimited'),
    );

    const open = ref(false);
    const form = useForm({
        custom: 'package' as 'package' | 'server',
        reinstall_limit: '' as OptionalNumber,
        reinstall_period_days: 30 as OptionalNumber,
    });

    const modeOptions = computed(() => [
        {
            value: 'package' as const,
            label: props.limit.has_package
                ? trans("Use the package's limit (:limit)", {
                      limit: describe(
                          props.limit.package_limit,
                          props.limit.package_period_days,
                      ),
                  })
                : trans('No package: unlimited'),
        },
        {
            value: 'server' as const,
            label: trans('Set a limit for this server'),
        },
    ]);

    const openDialog = () => {
        form.clearErrors();
        form.defaults({
            custom: props.limit.source,
            reinstall_limit: props.limit.server_limit ?? '',
            reinstall_period_days: props.limit.server_period_days ?? 30,
        });
        form.reset();
        open.value = true;
    };

    const submit = () => {
        if (!open.value || blocked() || form.processing) return;
        form.transform((data) => ({
            custom: data.custom === 'server',
            reinstall_limit:
                data.custom === 'server'
                    ? optionalNumber(data.reinstall_limit)
                    : null,
            reinstall_period_days:
                data.custom === 'server' && data.reinstall_limit !== ''
                    ? optionalNumber(data.reinstall_period_days)
                    : null,
        })).submit(send(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    const resetting = ref(false);
    const reset = () => {
        if (blocked() || resetting.value || form.processing) return;
        resetting.value = true;
        router.visit(resetLimit(server), {
            preserveScroll: true,
            onFinish: () => {
                resetting.value = false;
            },
        });
    };

    return {
        summary,
        sourceLabel,
        open,
        form,
        modeOptions,
        openDialog,
        submit,
        formatDateTime,
        reset,
        resetting,
    };
}
