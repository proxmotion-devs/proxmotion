<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Servers\GuestScripts;
use App\Enums\GuestScriptEvent;
use App\Models\Server;
use App\Models\Task;
use App\Proxmox\Exceptions\ProxmoxException;

/**
 * Writes into a running guest what the panel keeps there: its addresses,
 * hostname and SSH keys (docs/adr/0051 §5). Needed after a snapshot
 * rollback, which brings back the guest's disk of that time: at once when
 * the server runs, else at its next start through the panel
 * (servers.guest_refresh_pending, read by PowerPipeline). When the
 * rollback or restore grew the disk, the partition and file system follow
 * (servers.disk_resize_pending), as they would right after an upgrade.
 */
final readonly class GuestRefresh
{
    public function __construct(private GuestScripts $scripts) {}

    /**
     * The flag is cleared once the address script ran; when the agent did
     * not answer, the next start tries again.
     */
    public function run(Task $task, Server $server, bool $waitForAgent = true): void
    {
        $refreshed = $this->scripts->run($task, $server, GuestScriptEvent::AddressesChanged, waitForAgent: $waitForAgent);
        $this->scripts->run($task, $server, GuestScriptEvent::HostnameChanged);

        try {
            if ($this->scripts->run($task, $server, GuestScriptEvent::SshKeysChanged)) {
                $task->completeStep(GuestScriptEvent::SshKeysChanged->step());
            }
        } catch (ProxmoxException $e) {
            // The script failed, or the agent refused it or stopped answering (the keys
            // are critical, so GuestScripts throws): the operation still ends, and the
            // keys can be sent again.
            $task->completeStep(GuestScriptEvent::SshKeysChanged->step(), 'The SSH keys could not be written: '.$e->getMessage());
        }

        if ($server->disk_resize_pending
            && ($this->scripts->run($task, $server, GuestScriptEvent::DiskResized) || ! $this->scripts->has($server, GuestScriptEvent::DiskResized))) {
            $server->forceFill(['disk_resize_pending' => false])->save();
        }

        if ($refreshed || ! $this->scripts->has($server, GuestScriptEvent::AddressesChanged)) {
            $server->forceFill(['guest_refresh_pending' => false])->save();
        }
    }
}
