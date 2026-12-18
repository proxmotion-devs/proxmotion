import { usePendingVisit } from '@/lib/pendingVisit';
import { retry } from '@/routes/admin/servers';
export function useServerRetry(
    props: Readonly<{ server: string; canRetry: boolean }>,
) {
    const { busy, pending, visit } = usePendingVisit();
    function retryServer() {
        if (props.canRetry) visit('retry', retry(props.server));
    }
    return { busy, pending, retryServer };
}
