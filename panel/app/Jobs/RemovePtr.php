<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\OperationErrors;
use App\Domain\Networking\ReverseDns\PtrName;
use App\Domain\Networking\ReverseDns\ReverseDnsDrivers;
use App\Models\IpAddress;
use App\Models\IpPool;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Remove the PTR of a released address, so the next customer does not
 * inherit the previous customer's name.
 */
class RemovePtr implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $timeout = 60;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function __construct(
        public int $poolId,
        public string $address,
    ) {}

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [PtrName::queueLock($this->poolId, $this->address)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(ReverseDnsDrivers $drivers): void
    {
        $pool = IpPool::query()->with('dnsProvider')->find($this->poolId);
        $driver = $drivers->for($pool?->dnsProvider);

        if ($pool === null || $pool->reverse_zone === null || ! $driver->publishes()) {
            return;
        }

        $current = IpAddress::query()
            ->where('ip_pool_id', $this->poolId)
            ->where('address', $this->address)
            ->first(['id', 'ptr']);

        // Reassigned and given a new PTR since this removal was queued: leave it alone.
        if ($current !== null && $current->ptr !== null) {
            return;
        }

        $driver->remove($pool->reverse_zone, PtrName::for($this->address));
        app(OperationErrors::class)->dnsPublished($pool, $this->address);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Removing PTR failed.', [
            'pool_id' => $this->poolId,
            'address' => $this->address,
            'error' => $exception?->getMessage(),
        ]);
        app(OperationErrors::class)->dnsFailed(IpPool::query()->find($this->poolId), $this->address, $exception);
    }
}
