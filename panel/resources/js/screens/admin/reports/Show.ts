import { router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { usePermissions } from '@/composables/usePanelContext';
import { REPORTS } from '@/lib/reports';
import type { ReportKey } from '@/lib/reports';
import { csv, show } from '@/routes/admin/reports';
import type {
    ReportFilter,
    ReportTable as ReportTableData,
} from '@/types/admin';

export type Props = {
    report: ReportKey;
    filters: Record<string, string | number | null>;
    filterOptions: Record<string, ReportFilter>;
    tables: ReportTableData[];
};

export function useShow(props: Readonly<Props>) {
    const { can } = usePermissions();
    const page = computed(
        () =>
            REPORTS.find((report) => report.key === props.report) ?? REPORTS[0],
    );

    // '' stands for a filter's "all" choice.
    const chosen = reactive<Record<string, string | number | null>>(
        Object.fromEntries(
            Object.entries(props.filters).map(([key, value]) => [
                key,
                value ?? '',
            ]),
        ),
    );

    const query = computed(() =>
        Object.fromEntries(
            Object.entries(props.filters).filter(
                ([, value]) => value !== null && value !== '',
            ),
        ),
    );

    const options = (filter: ReportFilter) => [
        ...(filter.all === null ? [] : [{ value: '', label: filter.all }]),
        ...filter.options,
    ];

    watch(chosen, () =>
        router.get(
            show(props.report, {
                query: Object.fromEntries(
                    Object.entries(chosen).filter(
                        ([, value]) => value !== null && value !== '',
                    ),
                ),
            }),
            {},
            { preserveScroll: true, preserveState: true },
        ),
    );
    const csvHref = (table: ReportTableData) =>
        csv({ report: props.report, table: table.key }, { query: query.value })
            .url;
    return {
        page,
        chosen,
        query,
        options,
        csvHref,
        reports: REPORTS.filter(
            (report) => report.key !== 'energy' || can('energy.view'),
        ),
        destination: (key: ReportKey) => show(key),
    };
}
