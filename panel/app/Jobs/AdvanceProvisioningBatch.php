<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ProvisioningBatch;
use App\Provisioning\BulkProvisioning;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AdvanceProvisioningBatch implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 120;

    public function __construct(public int $batchId) {}

    public function uniqueId(): string
    {
        return (string) $this->batchId;
    }

    public function handle(BulkProvisioning $provisioning): void
    {
        $batch = ProvisioningBatch::query()->find($this->batchId);

        if ($batch !== null) {
            $provisioning->advance($batch);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('Bulk provisioning batch advance failed.', [
            'batch_id' => $this->batchId,
            'error' => $exception->getMessage(),
        ]);
    }
}
