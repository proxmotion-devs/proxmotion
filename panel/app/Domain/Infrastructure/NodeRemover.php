<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Networking\ProtectedAddresses;
use App\Enums\ServerStatus;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\ServerMove;
use App\Models\TemplateCopy;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Removes a node Proxmox no longer reports, or reports as offline, from the
 * panel (docs/adr/0057). Nothing is changed on Proxmox. The node is
 * soft-deleted: terminated servers and past moves keep pointing at it, and the
 * sync restores it once Proxmox reports it online again.
 */
final readonly class NodeRemover
{
    public function __construct(private ProtectedAddresses $protected) {}

    /**
     * @throws NodeNotRemovable
     */
    public function remove(Node $node, User $admin, ?string $ipAddress = null): void
    {
        $locationId = $node->cluster->location_id;

        try {
            Cache::lock('cluster-sync:'.$node->cluster_id, 60)->block(15, function () use ($node, $admin, $ipAddress, $locationId): void {
                Cache::lock("provisioning:location:{$locationId}", 30)->block(15, function () use ($node, $admin, $ipAddress): void {
                    DB::transaction(function () use ($node, $admin, $ipAddress): void {
                        $locked = Node::query()->whereKey($node->id)->lockForUpdate()->first();

                        if ($locked === null) {
                            throw new NodeNotRemovable('This node has already been removed.');
                        }

                        if (! $locked->isRemovable()) {
                            throw new NodeNotRemovable('This node is online. Only an offline node, or one Proxmox no longer reports, can be removed.');
                        }

                        $servers = $locked->servers()->where('status', '!=', ServerStatus::Terminated)->count();

                        if ($servers > 0) {
                            throw new NodeNotRemovable(':count servers are still on this node. Move or delete them first; if the node is gone for good, tick that on the delete dialog of each server.', ['count' => (string) $servers]);
                        }

                        if ($this->hasOpenMoves($locked)) {
                            throw new NodeNotRemovable('A move from or to this node is not finished yet.');
                        }

                        if (TemplateCopy::query()->busy()->where(fn ($query) => $query->where('source_node_id', $locked->id)->orWhere('target_node_id', $locked->id))->exists()) {
                            throw new NodeNotRemovable('A template copy from or to this node is not finished yet.');
                        }

                        $addresses = $this->nodeAddresses($locked);

                        AuditLog::record('node.removed', $admin, $locked, [
                            'name' => $locked->name,
                            'cluster' => $locked->cluster->name,
                            'addresses' => $addresses,
                            'api_hosts' => $this->dropApiHosts($locked, $addresses),
                        ], $ipAddress);

                        $this->discard($locked);
                    });
                });
            });
        } catch (LockTimeoutException) {
            throw new NodeNotRemovable('This cluster is currently busy. Try again in a moment.');
        }
    }

    /**
     * Take the node's addresses off the cluster's API hosts, or the panel would
     * keep asking a machine that is gone. The last host always stays, and so
     * does an address another node of the cluster has.
     *
     * @param  list<string>  $addresses
     * @return list<string> the hosts taken off
     */
    private function dropApiHosts(Node $node, array $addresses): array
    {
        $cluster = Cluster::query()->whereKey($node->cluster_id)->lockForUpdate()->first();

        if ($cluster === null) {
            return [];
        }

        $others = $cluster->nodes()->whereKeyNot($node->id)->with('bridges')->get()->flatMap(fn (Node $other): array => $this->apiNames($other, $this->nodeAddresses($other)))->all();
        $gone = array_diff($this->apiNames($node, $addresses), $others);
        $dropped = array_values(array_filter($cluster->hosts, fn (string $host): bool => in_array(self::hostKey($host), $gone, true)));
        $kept = array_values(array_diff($cluster->hosts, $dropped));

        if ($dropped === [] || $kept === []) {
            return [];
        }

        $cluster->update(['hosts' => $kept]);

        return $dropped;
    }

    /**
     * @param  list<string>  $addresses
     * @return list<string>
     */
    private function apiNames(Node $node, array $addresses): array
    {
        return array_values(array_unique(array_map(self::hostKey(...), array_filter([...$addresses, (string) $node->api_host]))));
    }

    /** One spelling per host: IPv6 addresses have several, names ignore case. */
    private static function hostKey(string $host): string
    {
        $packed = @inet_pton(trim($host, '[]'));

        return $packed === false ? mb_strtolower($host) : (string) inet_ntop($packed);
    }

    /**
     * Soft-delete the node with what only it offered, in the caller's transaction.
     */
    public function discard(Node $node): void
    {
        $locationId = $node->cluster->location_id;
        $addresses = $this->nodeAddresses($node);

        // Placement groups no longer offer it nor its storages: a removed
        // node's storage has no node to place on (and broke the create form).
        DB::table('placement_group_storage')->whereIn('storage_id', $node->storages()->select('id'))->delete();
        DB::table('node_placement_group')->where('node_id', $node->id)->delete();
        $node->storages()->update(['is_available' => false]);
        $node->bridges()->update(['is_active' => false]);
        // Its templates cannot be cloned without it; the sync records them again if
        // Proxmox lists the node again (and it is restored).
        ProxmoxTemplate::query()->where('node_id', $node->id)->delete();

        $node->delete();

        // Its addresses were reserved by the sync so no server gets them; once no
        // other node of the location has them, they are free again.
        $released = array_values(array_diff($addresses, $this->protected->nodeAddresses($locationId)));

        if ($released !== []) {
            IpAddress::query()
                ->whereIn('address', $released)
                ->whereHas('pool', fn ($query) => $query->where('location_id', $locationId))
                ->whereNull('server_id')
                ->where('is_reserved', true)
                ->where('notes', 'Proxmox node')
                ->update(['is_reserved' => false, 'notes' => null]);
        }
    }

    /**
     * Moves still running from or to the node, or ones Proxmox finished that a
     * new move task still has to finish (docs/adr/0037 §7).
     */
    private function hasOpenMoves(Node $node): bool
    {
        return ServerMove::query()
            ->where(fn ($query) => $query->where('source_node_id', $node->id)->orWhere('target_node_id', $node->id))
            ->unfinished()
            ->exists();
    }

    /**
     * The addresses on the node's bridges, as the sync reserved them.
     *
     * @return list<string>
     */
    private function nodeAddresses(Node $node): array
    {
        $addresses = [];

        $candidates = array_map(fn ($cidr) => explode('/', (string) $cidr)[0], $node->bridges->pluck('cidr')->filter()->all());
        // The sync also reserves the node's own and its API address.
        $candidates[] = (string) $node->address;
        $candidates[] = (string) $node->api_host;

        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = (string) inet_ntop((string) inet_pton($ip));
            }
        }

        return array_values(array_unique($addresses));
    }
}
