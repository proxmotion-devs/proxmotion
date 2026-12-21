<?php

declare(strict_types=1);

namespace App\Provisioning\Exceptions;

use RuntimeException;

/**
 * A VM under the server's VMID that the panel did not create for it
 * (docs/adr/0032 §7): the panel never deletes, changes or opens such a VM.
 */
final class ForeignVm extends RuntimeException
{
    public static function at(int $vmid): self
    {
        return new self("VM {$vmid} was not created by Proxmotion for this server, so it is not deleted. Check it on Proxmox and delete it there if it is not needed, then try again.");
    }

    /** Any other operation on a VM that is not the server's (App\Provisioning\VmOwnership). */
    public static function refused(int $vmid): self
    {
        return new self("VM {$vmid} was not created by Proxmotion for this server (its notes or MAC address belong to another VM), so the panel left it alone. Check the VMID on Proxmox.");
    }

    /** A VM that is not in the cluster's resource pool (docs/adr/0071 §2). */
    public static function outsidePool(int $vmid, string $pool): self
    {
        return new self("VM {$vmid} is not in the resource pool {$pool}, so the panel left it alone. Put it back into the pool on Proxmox if it is this server's.");
    }
}
