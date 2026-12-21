<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Models\ApiToken;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What an audit entry keeps of its actor and its subject when it is written
 * (docs/adr/0067 §5.1), so it stays readable once they change or are gone.
 * Never secrets: names, uuids, the role's name, addresses and placement ids.
 */
final class AuditSnapshot
{
    /**
     * @return array{actor_uuid: string|null, actor_name: string|null, actor_email: string|null, actor_role: string|null, billing_system_id: int|null}
     */
    public static function actor(User|ApiToken|null $actor): array
    {
        if ($actor instanceof User) {
            return [
                'actor_uuid' => $actor->uuid,
                'actor_name' => Str::limit($actor->name, 188),
                'actor_email' => Str::limit($actor->email, 188),
                'actor_role' => $actor->role === null ? null : Str::limit($actor->role->name, 188),
                'billing_system_id' => null,
            ];
        }

        if ($actor instanceof ApiToken) {
            return [
                'actor_uuid' => $actor->uuid,
                'actor_name' => Str::limit($actor->name, 188),
                'actor_email' => null,
                'actor_role' => null,
                'billing_system_id' => $actor->billing_system_id,
            ];
        }

        return ['actor_uuid' => null, 'actor_name' => null, 'actor_email' => null, 'actor_role' => null, 'billing_system_id' => null];
    }

    /**
     * @return array{subject_uuid: string|null, subject_label: string|null, subject_vmid: int|null, subject_addresses: list<string>|null, location_id: int|null, cluster_id: int|null, node_id: int|null, task_id: int|null, server_billing_system_id: int|null}
     */
    public static function subject(?Model $subject): array
    {
        $snapshot = [
            'subject_uuid' => null, 'subject_label' => null, 'subject_vmid' => null, 'subject_addresses' => null,
            'location_id' => null, 'cluster_id' => null, 'node_id' => null, 'task_id' => null, 'server_billing_system_id' => null,
        ];

        if ($subject === null) {
            return $snapshot;
        }

        $uuid = $subject->getAttribute('uuid');
        $snapshot['subject_uuid'] = is_string($uuid) ? $uuid : null;
        $snapshot['subject_label'] = self::label($subject);

        if ($subject instanceof Task) {
            $snapshot['task_id'] = $subject->id;
        }

        $server = self::serverOf($subject);

        if ($server !== null) {
            $snapshot['subject_vmid'] = $server->vmid;
            $addresses = $server->ipAddresses()->orderByDesc('is_primary')->orderBy('id')->limit(16)->pluck('address')->all();
            $snapshot['subject_addresses'] = $addresses === [] ? null : array_values(array_map('strval', $addresses));
            $snapshot['server_billing_system_id'] = $server->billing_system_id;

            if (! $subject instanceof Server) {
                $snapshot['subject_label'] ??= $server->hostname;
            }
        }

        [$snapshot['location_id'], $snapshot['cluster_id'], $snapshot['node_id']] = self::placement($subject, $server);

        return $snapshot;
    }

    private static function label(Model $subject): ?string
    {
        $label = match (true) {
            $subject instanceof Server => $subject->hostname,
            default => $subject->getAttribute('name') ?? $subject->getAttribute('label') ?? $subject->getAttribute('hostname'),
        };

        return is_string($label) && $label !== '' ? Str::limit($label, 250) : null;
    }

    private static function serverOf(Model $subject): ?Server
    {
        if ($subject instanceof Server) {
            return $subject;
        }

        $id = $subject->getAttribute('server_id');

        return is_numeric($id) ? Server::query()->find((int) $id) : null;
    }

    /**
     * @return array{int|null, int|null, int|null}
     */
    private static function placement(Model $subject, ?Server $server): array
    {
        $node = match (true) {
            $subject instanceof Node => $subject,
            $server !== null => self::node($server->node_id),
            default => self::node($subject->getAttribute('node_id')),
        };

        if ($node !== null) {
            $cluster = Cluster::query()->find($node->cluster_id);

            return [$cluster?->location_id, $node->cluster_id, $node->id];
        }

        $cluster = $subject instanceof Cluster ? $subject : self::cluster($subject->getAttribute('cluster_id'));

        if ($cluster !== null) {
            return [$cluster->location_id, $cluster->id, null];
        }

        $location = $subject instanceof Location ? $subject->id : $subject->getAttribute('location_id');

        return [is_numeric($location) ? (int) $location : null, null, null];
    }

    private static function node(mixed $id): ?Node
    {
        return is_numeric($id) ? Node::withTrashed()->find((int) $id) : null;
    }

    private static function cluster(mixed $id): ?Cluster
    {
        return is_numeric($id) ? Cluster::query()->find((int) $id) : null;
    }
}
