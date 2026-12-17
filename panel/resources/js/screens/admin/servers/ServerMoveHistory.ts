import { usePendingVisit } from '@/lib/pendingVisit';
import { useDateTime } from '@/composables/useDateTime';
import type {
    ServerMove,
    ServerMoveKind,
    ServerMoveStatus,
    StatusTone,
} from '@/types/admin';
import { finish } from '@/routes/admin/servers/moves';
export type ServerMoveHistoryProps = {
    moves: ServerMove[];
    server: string;
    disabled?: boolean;
};
export function useServerMoveHistory(props: Readonly<ServerMoveHistoryProps>) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const { formatDateTime } = useDateTime();

    // English keys, translated in the template.
    const kindLabels: Record<ServerMoveKind, string> = {
        node: 'To another node',
        cluster: 'To another cluster',
        location: 'To another location',
    };
    const statusLabels: Record<ServerMoveStatus, string> = {
        queued: 'Queued',
        running: 'Running',
        succeeded: 'Succeeded',
        failed: 'Failed',
    };
    const statusTone: Record<ServerMoveStatus, StatusTone> = {
        queued: 'neutral',
        running: 'progress',
        succeeded: 'success',
        failed: 'danger',
    };

    const { pending, busy, visit } = usePendingVisit();
    const finishMove = (move: ServerMove) =>
        !blocked() &&
        props.moves.some(
            (item) => item.uuid === move.uuid && item.can_finish,
        ) &&
        visit(move.uuid, finish([server, move.uuid]));

    return {
        kindLabels,
        statusLabels,
        statusTone,
        finishMove,
        formatDateTime,
        pending,
        busy,
    };
}
