<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Usage\LiveStats;
use App\Domain\Usage\UsageInterruptions;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Repair graph samples only. The next real collection already accounts for all traffic. */
final class RecoverUsage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public int $timeout = 600;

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

        $now = now()->toImmutable();
        $oldest = $now->subDays(UsageInterruptions::DAYS);
        $cut = $now->subDay()->getTimestamp();
        $slots = DB::table('usage_interruptions')->where('server_id', $server->id)
            ->where('cluster_id', $server->cluster_id)->where('node_id', $server->node_id)
            ->where('vmid', $server->vmid)->where('recovered', false)
            ->where(fn ($q) => $q->where('slot', '>=', $oldest)->orWhere('ends_at', '>', $oldest))
            ->where('slot', '<', $now->startOfMinute())->orderBy('slot')->get();
        if ($slots->isEmpty()) {
            return;
        }

        // Delayed jobs may arrive together after a worker restart.
        if ($this->job !== null && ! Cache::add("usage:repair:{$server->cluster_id}", true, UsageInterruptions::SPACING)) {
            return;
        }
        $lock = Cache::lock("usage:repair-running:{$server->cluster_id}", 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $ids = $slots->pluck('id')->all();
            DB::table('usage_interruptions')->whereIntegerInRaw('id', $ids)
                ->whereNull('retry_at')->update(['retry_at' => $now->addMinutes(15)]);
            DB::table('usage_interruptions')->whereIntegerInRaw('id', $ids)
                ->where('retry_at', '<=', $now)->update(['retry_at' => $now->addHours(6)]);

            $boundary = self::boundary($server);
            $wanted = [];
            foreach ($slots as $slot) {
                $start = CarbonImmutable::parse($slot->slot)->getTimestamp();
                $end = $slot->ends_at ? CarbonImmutable::parse($slot->ends_at)->getTimestamp() : $start + 300;
                for ($t = max($start, $oldest->ceilMinutes(5)->getTimestamp()); $t < $end; $t += 300) {
                    if ($t > $boundary) {
                        $wanted[$t] = (int) $slot->memory_mib;
                    }
                }
            }
            $recent = $wanted !== [] && max(array_keys($wanted)) >= $cut;
            $older = false;
            foreach ($wanted as $start => $memory) {
                if ($start % 1800 === 0 && $start + 1800 <= $cut
                    && isset($wanted[$start + 300], $wanted[$start + 600], $wanted[$start + 900], $wanted[$start + 1200], $wanted[$start + 1500])) {
                    $older = true;
                    break;
                }
            }
            if (! $recent && ! $older) {
                return;
            }

            $qemu = $clients->forCluster($server->cluster)->qemu($server->node->name);
            $config = $ownership->assertQemu($qemu, $server);
            if ($config === null || ! VmOwnership::namesServer($config, $server)) {
                return;
            }
            $minutes = $recent ? $qemu->rrd($server->vmid, day: true) : [];
            $month = $older ? $qemu->rrd($server->vmid, month: true) : [];

            DB::transaction(function () use ($server, $ids, $wanted, $minutes, $month, $cut, $rollups, $boundary): void {
                $fresh = Server::query()->lockForUpdate()->find($server->id);
                if (! $fresh || ! LiveStats::available($fresh) || $fresh->cluster_id !== $server->cluster_id
                    || $fresh->node_id !== $server->node_id || $fresh->vmid !== $server->vmid
                    || $fresh->uuid !== $server->uuid || self::boundary($fresh) !== $boundary) {
                    return;
                }
                $done = $this->recent($rollups, $minutes, $wanted, $cut, $boundary);
                $halves = [];
                foreach ($month as $point) {
                    // RRD timestamps end a 30-minute average. Never include a mixed
                    // interval or expand a single average into six invented readings.
                    $start = $point->time - 1800;
                    if ($start <= $boundary || $point->time > $cut || $start % 1800 !== 0) {
                        continue;
                    }
                    for ($t = $start; $t < $point->time; $t += 300) {
                        if (! isset($wanted[$t])) {
                            continue 2;
                        }
                    }
                    $values = self::figures($point, $wanted[$start]);
                    if (array_filter($values, is_numeric(...)) !== []) {
                        $halves[$start] = $values;
                    }
                }
                foreach ($rollups->recoverHours($server->id, $halves) as $start) {
                    for ($t = $start; $t < $start + 1800; $t += 300) {
                        $done[$t] = true;
                    }
                }
                if ($done !== []) {
                    UsageInterruptions::complete($ids, $done);
                }
            });
        } catch (ProxmoxException|ForeignVm) {
            // Keep the gap. Subsequent collections retry with backoff.
            return;
        } finally {
            $lock->release();
        }
    }

    private static function boundary(Server $server): int
    {
        $last = $server->tasks()->whereIn('type', [TaskType::Move, TaskType::Reinstall, TaskType::Create, TaskType::Adopt])
            ->latest('id')->first();
        if (! $server->created_at || ($last && ! $last->finished_at)) {
            return PHP_INT_MAX;
        }

        return max($server->created_at->getTimestamp(), $server->provisioned_at?->getTimestamp() ?? 0,
            $last?->finished_at?->getTimestamp() ?? 0);
    }

    /**
     * @param  list<RrdPoint>  $points
     * @param  array<int, int>  $wanted
     * @return array<int, bool> recovered times, false for minute resolution
     */
    private function recent(UsageRollups $rollups, array $points, array $wanted, int $cut, int $boundary): array
    {
        if ($points === []) {
            return [];
        }
        $taken = [];
        foreach (UsageSample::query()->where('server_id', $this->serverId)
            ->where('sampled_at', '>=', CarbonImmutable::createFromTimestampUTC($cut - 150))->get(['sampled_at']) as $sample) {
            $taken[(int) round($sample->sampled_at->getTimestamp() / 300) * 300] = true;
        }
        $done = $rows = $hours = [];
        $previous = null;
        foreach ($points as $point) {
            $time = $point->time;
            $continuous = $previous === $time - 60;
            $previous = $time;
            if (! $continuous || $time - 60 <= $boundary || $time < $cut || ! isset($wanted[$time])) {
                continue;
            }
            if (isset($taken[$time])) {
                // A sample (an earlier recovery's, or a late collection's) already fills
                // this slot: count it as recovered rather than leave it open for ever.
                $done[$time] = false;

                continue;
            }
            $values = self::figures($point, $wanted[$time]);
            if (array_filter($values, is_numeric(...)) === []) {
                continue;
            }
            $at = CarbonImmutable::createFromTimestampUTC($time);
            $rows[] = ['server_id' => $this->serverId, 'sampled_at' => $at, 'status' => 'rrd', ...$values];
            $hours[$time - $time % 3600] = $at;
            $done[$time] = false;
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            UsageSample::query()->insert($chunk);
        }
        if ($hours !== []) {
            $rollups->roll([$this->serverId], $hours[array_key_last($hours)], $hours[array_key_first($hours)]);
        }

        return $done;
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

    public function failed(Throwable $exception): void
    {
        Log::warning('Usage recovery failed.', [
            'server_id' => $this->serverId,
            'error' => $exception->getMessage(),
        ]);
    }
}
