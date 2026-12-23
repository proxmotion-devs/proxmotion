<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Models\Task;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Proxmox\ProxmoxClientFactory;

/**
 * Lowers the speed of a server's network cards while it is over its traffic
 * quota, or gives it back its own (docs/adr/0087). Only `rate` of the
 * server's own cards changes, on a running VM at once. Safe to run again.
 */
final readonly class PortSpeedPipeline
{
    public function __construct(private ProxmoxClientFactory $clients) {}

    public function run(Task $task): void
    {
        $server = $task->server;
        $throttled = is_numeric($task->input['speed_mbps'] ?? null) ? (int) $task->input['speed_mbps'] : null;
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);
        $client->taskWaiter()->waitForVm($server->node->name, $server->vmid);

        // Saved once Proxmox has it: until then the next collection asks for it again.
        $before = $server->throttled_mbps;
        $server->throttled_mbps = $throttled;
        $speed = $server->effectivePortSpeed();
        $server->throttled_mbps = $before;

        // An adopted server may have no recorded address, hence no recorded card.
        $cards = array_keys((new NetworkCards)->cards($server)) ?: [0];
        $qemu->setInterfaceRate($server->vmid, $cards, $speed === null ? null : NetworkConfig::rate($speed));

        $pending = array_intersect(array_keys($qemu->pendingChanges($server->vmid)), array_map(fn (int $card) => 'net'.$card, $cards));

        $server->forceFill([
            'throttled_mbps' => $throttled,
            // Without network hotplug the new speed waits for a restart.
            ...($pending === [] ? [] : ['reboot_required' => true]),
        ])->save();
        $task->completeStep('port_speed', $pending === [] ? null : 'The new speed takes effect when the server is restarted.');
    }
}
