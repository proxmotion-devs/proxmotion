<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Enums\GuestType;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\DB;

/**
 * Power actions and the VM's current power state, for admins and customers.
 */
final readonly class ServerPower
{
    public function __construct(
        private TaskRunner $tasks,
        private ProxmoxClientFactory $clients,
    ) {}

    /**
     * Queue a power action and record who asked for it.
     *
     * @throws ProvisioningException when another task is still running for the server
     */
    public function request(Server $server, PowerAction $action, User|ApiToken $actor, ?string $ipAddress): Task
    {
        // Only an active server, checked again under its lock: one suspended or
        // terminated since the caller looked is left alone.
        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $action, $actor, $ipAddress): Task {
            $task = $this->tasks->start($server, $action->taskType(), $actor, allowedFrom: [ServerStatus::Active]);

            AuditLog::record('server.power', $actor, $server, ['action' => $action->value, 'hostname' => $server->hostname], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /** The VM is not on its node in Proxmox: deleted or moved outside the panel. */
    public const string MISSING = 'missing';

    /**
     * "running", "stopped" (or another Proxmox status), or null when Proxmox
     * cannot be asked right now. Only meaningful for active servers.
     */
    public function state(Server $server): ?string
    {
        $state = $this->liveState($server);

        return $state === self::MISSING ? null : $state;
    }

    /**
     * Like state(), but MISSING when Proxmox says the VM does not exist on the
     * server's node, or lists it on another node, so the admin page can say so
     * (the drift report follows at the next sync, ADR 0005).
     */
    public function liveState(Server $server): ?string
    {
        try {
            // Pages load the cluster with only a few columns; the connection needs all of them.
            $client = $this->clients->forCluster($server->cluster()->firstOrFail());
            $guest = $server->guest_type === GuestType::Lxc ? $client->lxc($server->node->name) : $client->qemu($server->node->name);
            $status = $guest->status($server->vmid)['status'] ?? null;

            if (! is_string($status)) {
                return null;
            }

            return $status === 'running' ? $status : $this->confirmed($client, $server, $status);
        } catch (ProxmoxRequestFailed $e) {
            return $this->isMissing($server, $e) ? self::MISSING : null;
        } catch (ProxmoxException) {
            return null;
        }
    }

    private function isMissing(Server $server, ProxmoxRequestFailed $e): bool
    {
        try {
            return $this->clients->forCluster($server->cluster()->firstOrFail())->cluster()->isMissingGuest($server->vmid, $e);
        } catch (ProxmoxException) {
            return false;
        }
    }

    /**
     * A VM that is not running is checked against /cluster/resources. When the
     * server's node is down, Proxmox answers status/current for it from the
     * node that got the request: "stopped", also for a VM that HA has started
     * on another node meanwhile (PVE 9.3.1, 2026-12-16). There the VM is on
     * another node (MISSING here, so the page says where it is) or "unknown".
     */
    private function confirmed(ProxmoxClient $client, Server $server, string $status): ?string
    {
        $vm = collect($client->cluster()->guests())
            ->first(fn (VmResource $guest) => $guest->type === $server->guest_type->value && ! $guest->template && $guest->vmid === $server->vmid);

        return match (true) {
            $vm === null => $status,
            $vm->node !== $server->node->name => self::MISSING,
            $vm->status === 'unknown' => null,
            default => $status,
        };
    }
}
