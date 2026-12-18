<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Usage\LiveStats;
use App\Domain\Usage\UsageRollups;
use App\Enums\TaskType;
use App\Models\Server;
use App\Models\UsageSample;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\RrdPoint;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Repair graph samples only. The next real collection already accounts for all traffic. */
final class RecoverUsage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 240;

    public int $tries = 1;

    public function __construct(public int $serverId) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(ProxmoxClientFactory $clients, VmOwnership $ownership, UsageRollups $rollups): void
    {
        $server = Server::query()->find($this->serverId);
        if (! $server || ! LiveStats::available($server) || ! $server->created_at) {
            return;
        }

        $slots = DB::table('usage_interruptions')->where('server_id', $server->id)
            ->where('cluster_id', $server->cluster_id)->where('node_id', $server->node_id)
            ->where('vmid', $server->vmid)->where('recovered', false)
            ->where('slot', '>', now()->subDay())->where('slot', '<', now()->startOfMinute())
            ->orderBy('slot')->get();
        if ($slots->isEmpty()) {
            return;
        }

        try {
            $qemu = $clients->forCluster($server->cluster)->qemu($server->node->name);
            $config = $ownership->assertQemu($qemu, $server);
            // A MAC alone is not sufficient evidence for historical data.
            if ($config === null || ! VmOwnership::namesServer($config, $server)) {
                return;
            }
            $points = [];
            foreach ($qemu->rrd($server->vmid, day: true) as $point) {
                $points[$point->time] = $point;
            }
        } catch (ProxmoxException|ForeignVm) {
            // Still unavailable or not ours. Future successful collections can retry.
            return;
        }

        DB::transaction(function () use ($server, $slots, $points, $rollups): void {
            $fresh = Server::query()->lockForUpdate()->find($server->id);
            if (! $fresh || ! LiveStats::available($fresh) || $fresh->cluster_id !== $server->cluster_id
                || $fresh->node_id !== $server->node_id || $fresh->vmid !== $server->vmid
                || $fresh->uuid !== $server->uuid || ! $fresh->created_at) {
                return;
            }

            // Never cross a placement change, even a move away and back to this VMID.
            $move = $fresh->tasks()->where('type', TaskType::Move)->latest('id')->first();
            if ($move && ! $move->finished_at) {
                return;
            }
            $boundary = max($fresh->created_at->getTimestamp(), $fresh->provisioned_at?->getTimestamp() ?? 0,
                $move?->finished_at?->getTimestamp() ?? 0);
            $hours = [];
            foreach ($slots as $slot) {
                $at = CarbonImmutable::parse($slot->slot);
                $time = $at->getTimestamp();
                // Require the whole minute to belong to this server. No nearest-neighbour substitution.
                $point = $points[$time] ?? null;
                if ($time - 60 <= $boundary || ! $point || ! isset($points[$time - 60])) {
                    continue;
                }
                $values = self::figures($point, (int) $slot->memory_mib);
                if (array_filter($values, is_numeric(...)) === []) {
                    continue;
                }
                if (UsageSample::query()->where('server_id', $fresh->id)
                    ->whereBetween('sampled_at', [$at->subSeconds(150), $at->addSeconds(150)])->exists()) {
                    continue;
                }
                $claimed = DB::table('usage_interruptions')->where('id', $slot->id)
                    ->where('recovered', false)->update(['recovered' => true]);
                if ($claimed) {
                    UsageSample::query()->insert(['server_id' => $fresh->id, 'sampled_at' => $at, 'status' => 'rrd', ...$values]);
                    $hours[$at->getTimestamp() - $at->minute * 60] = $at;
                }
            }

            foreach ($hours as $hour) {
                $rollups->roll([$fresh->id], $hour);
            }
        });
    }

    /** @return array<string, float|null> */
    private static function figures(RrdPoint $point, int $memoryMib): array
    {
        return [
            'cpu_percent' => $point->cpu === null ? null : round($point->cpu * 100, 1),
            'memory_percent' => $point->memoryBytes === null || $memoryMib <= 0 ? null : round($point->memoryBytes / ($memoryMib * 1048576) * 100, 1),
            'net_in_rate' => $point->netIn,
            'net_out_rate' => $point->netOut,
            'disk_read_rate' => $point->diskRead,
            'disk_write_rate' => $point->diskWrite,
        ];
    }
}
