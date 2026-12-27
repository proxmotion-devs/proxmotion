<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\BulkOperation;
use App\Provisioning\Bulk\BulkOperations;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AdvanceBulkOperation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 300;

    public function __construct(public int $operationId) {}

    public function uniqueId(): string
    {
        return (string) $this->operationId;
    }

    public function handle(BulkOperations $operations): void
    {
        $operation = BulkOperation::query()->find($this->operationId);

        if ($operation !== null) {
            $operations->advance($operation);
        }
    }

    /** The next scheduled run continues; a server it was starting is looked up again. */
    public function failed(Throwable $exception): void
    {
        Log::warning('Bulk operation advance failed.', ['operation_id' => $this->operationId, 'error' => $exception->getMessage()]);
    }
}
