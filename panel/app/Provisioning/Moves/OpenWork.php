<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Domain\Apps\AppInstallations;
use App\Enums\NetworkModel;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use Illuminate\Database\Eloquent\Collection;

/**
 * What keeps many servers from being moved, read at once for pages and plans
 * that list them (docs/adr/0093 §2). A move itself asks for its server again.
 */
final readonly class OpenWork
{
    /**
     * @param  array<int, true>  $tasks  ids of servers with a queued or running task
     * @param  array<int, true>  $scripts  ids of servers with an app script queued or running
     * @param  array<int, true>  $routed  ids of servers with addresses of routed pools
     */
    private function __construct(private array $tasks, private array $scripts, private array $routed) {}

    /** @param Collection<int, Server> $servers */
    public static function of(Collection $servers): self
    {
        $ids = array_values($servers->map(fn (Server $server): int => $server->id)->all());
        $servers->loadMissing('ipAddresses.pool');
        $routed = $servers->filter(fn (Server $server) => $server->ipAddresses->contains(fn ($address) => $address->pool->network_model === NetworkModel::Routed));

        return new self(
            array_fill_keys(Task::query()->whereIn('server_id', $ids)->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->distinct()->pluck('server_id')->map(intval(...))->all(), true),
            array_fill_keys(AppInstallations::withRunningScripts($ids), true),
            array_fill_keys($routed->map(fn (Server $server): int => $server->id)->all(), true),
        );
    }

    public function hasTask(Server $server): bool
    {
        return isset($this->tasks[$server->id]);
    }

    public function hasScript(Server $server): bool
    {
        return isset($this->scripts[$server->id]);
    }

    public function hasRoutedAddresses(Server $server): bool
    {
        return isset($this->routed[$server->id]);
    }
}
