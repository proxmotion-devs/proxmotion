<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ProvisioningBatch;
use App\Provisioning\BulkProvisioning;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AdvanceProvisioningBatch implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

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
}
