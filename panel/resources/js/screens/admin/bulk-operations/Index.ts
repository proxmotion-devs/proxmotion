import { useDateTime } from '@/composables/useDateTime';
import { usePagination } from '@/composables/usePagination';
import type { Paginated } from '@/types/admin';
import { bulkStatusLabels, bulkTitle } from './labels';
import type { BulkOperationSummary } from './labels';

export type Props = {
    operations: Paginated<
        BulkOperationSummary & {
            total: number;
            succeeded: number;
            failed: number;
        }
    >;
};

export function useIndex(props: Readonly<Props>) {
    const { formatDateTime } = useDateTime();
    return {
        formatDateTime,
        title: bulkTitle,
        statusLabels: bulkStatusLabels,
        pagination: usePagination(() => props.operations),
    };
}
