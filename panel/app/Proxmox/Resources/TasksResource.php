<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\Upid;
use App\Proxmox\ProxmoxClient;

final readonly class TasksResource
{
    /** Task types of console sessions (noVNC, xterm.js, SPICE). */
    public const array CONSOLE_TASK_TYPES = ['vncproxy', 'termproxy', 'spiceproxy'];

    public function __construct(private ProxmoxClient $client) {}

    /**
     * @return array{running: bool, exitStatus: string|null}
     */
    public function status(Upid $upid): array
    {
        $data = $this->client->get('/nodes/'.rawurlencode($upid->node).'/tasks/'.rawurlencode($upid->value).'/status');
        $data = is_array($data) ? $data : [];

        return [
            'running' => ($data['status'] ?? null) !== 'stopped',
            'exitStatus' => is_scalar($data['exitstatus'] ?? null) ? (string) $data['exitstatus'] : null,
        ];
    }

    /**
     * Stop a running task, such as a backup an administrator cancelled (docs/adr/0051 §4).
     */
    public function stop(Upid $upid): void
    {
        $this->client->delete('/nodes/'.rawurlencode($upid->node).'/tasks/'.rawurlencode($upid->value));
    }

    /**
     * Tasks still running for one guest (e.g. a shutdown started from the
     * Proxmox UI). They hold the VM lock until they finish.
     *
     * Console sessions are left out: they lock nothing and run for as long as
     * the console is open, so waiting for them failed every operation started
     * meanwhile.
     *
     * @return list<Upid>
     */
    public function activeForVm(string $node, int $vmid): array
    {
        $data = $this->client->get('/nodes/'.rawurlencode($node).'/tasks', ['vmid' => $vmid, 'source' => 'active']);
        $upids = [];

        foreach (is_array($data) ? $data : [] as $task) {
            if (is_array($task) && is_string($task['upid'] ?? null)) {
                $upid = Upid::parse($task['upid']);

                if (! in_array($upid->type, self::CONSOLE_TASK_TYPES, true)) {
                    $upids[] = $upid;
                }
            }
        }

        return $upids;
    }
}
