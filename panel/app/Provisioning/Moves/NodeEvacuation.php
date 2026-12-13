<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Support\Facades\Lang;

/**
 * Moves chosen servers off a node, e.g. before its updates: one move per
 * server to another node of its cluster (docs/adr/0037), each refused on its
 * own with the reason a single move would give.
 */
final readonly class NodeEvacuation
{
    public function __construct(private ServerMover $mover) {}

    /**
     * @param  list<string>  $uuids
     * @return list<array{uuid: string, hostname: string|null, move: string|null, reason: string|null}>
     */
    public function queue(Node $from, array $uuids, MoveTarget $target, User $admin, ?string $ip): array
    {
        AuditLog::record('node.evacuation_requested', $admin, properties: [
            'node' => $from->name,
            'target' => $target->node?->name,
            'storage' => $target->storage,
            'servers' => $uuids,
        ], ipAddress: $ip);

        $servers = Server::query()->whereIn('uuid', $uuids)->where('node_id', $from->id)->get()->keyBy('uuid');
        $results = [];

        foreach ($uuids as $uuid) {
            $server = $servers->get($uuid);
            $move = null;
            $reason = null;

            if ($server === null) {
                $reason = Lang::string('The server is not on this node.');
            } else {
                try {
                    $move = $this->mover->request($server, $target, $admin, $ip)->uuid;
                } catch (ProvisioningException $e) {
                    $reason = $e->translatedMessage();
                } catch (ProxmoxException $e) {
                    $reason = $e->getMessage();
                }
            }

            $results[] = ['uuid' => $uuid, 'hostname' => $server?->hostname, 'move' => $move, 'reason' => $reason];
        }

        return $results;
    }
}
