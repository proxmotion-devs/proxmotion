<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Domain\Networking\ReverseDns\ForwardDns;
use App\Domain\Networking\ReverseDns\ReverseDns;
use App\Enums\NetworkModel;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskDetails;
use App\Provisioning\TaskRunner;
use Illuminate\Support\Facades\DB;

/**
 * Renames a server (docs/adr/0012). The panel's hostname changes at once,
 * PTRs equal to the old hostname follow it, and a change_hostname task
 * renames the system inside the server through the guest agent. The Proxmox
 * VM keeps its name: renaming it would make cloud-init see a new instance.
 */
final readonly class HostnameChanger
{
    public function __construct(
        private TaskRunner $tasks,
        private ReverseDns $reverseDns,
        private ForwardDns $forwardDns,
    ) {}

    /**
     * @param  string  $hostname  validated with the Hostname rule
     * @param  bool  $reboot  restart a Windows server so the new name takes effect now
     *
     * @throws ProvisioningException
     */
    public function request(Server $server, string $hostname, bool $reboot, User|ApiToken $actor, ?string $ipAddress): Task
    {
        if ($server->status !== ServerStatus::Active) {
            throw ProvisioningException::notWhile($server);
        }

        $hostname = strtolower(rtrim(trim($hostname), '.'));
        $previous = $server->hostname;

        if ($hostname === $previous) {
            throw new ProvisioningException('The server is already called :hostname.', ['hostname' => $hostname]);
        }

        // Only PTRs that simply were the server's name follow it; chosen ones stay. The
        // new name must pass what a PTR set by hand must (RdnsRequest), or the old PTR
        // stays: a public address, a name with a dot, and the pool's forward check.
        // Looked up before the transaction, which DNS answers should not hold open.
        $following = $server->ipAddresses()->with('pool.dnsProvider')->get()
            ->filter(fn (IpAddress $address): bool => $address->ptr !== null
                && strcasecmp(rtrim($address->ptr, '.'), $previous) === 0
                && $address->pool->network_model !== NetworkModel::Nat
                && str_contains($hostname, '.')
                && (! $address->pool->rdns_require_forward || $this->forwardDns->resolvesTo($hostname, $address->address)));

        $task = DB::transaction(function () use ($server, $hostname, $previous, $reboot, $actor, $ipAddress, $following) {
            $before = TaskDetails::snapshot($server);
            $server->forceFill(['hostname' => $hostname])->save();

            foreach ($following as $address) {
                $this->reverseDns->update($address, $hostname, $actor, $ipAddress);
            }

            // Refuses while another task runs or the server is no longer active, which rolls the rename back.
            return $this->tasks->start($server, TaskType::ChangeHostname, $actor, input: ['previous_hostname' => $previous, 'reboot' => $reboot], allowedFrom: [ServerStatus::Active], before: $before);
        });

        AuditLog::record('server.hostname_changed', $actor, $server, ['from' => $previous, 'to' => $hostname], $ipAddress);

        return $task;
    }
}
