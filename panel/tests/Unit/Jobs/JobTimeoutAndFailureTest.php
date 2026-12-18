<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use App\Jobs\AdvanceProvisioningBatch;
use App\Jobs\RecoverUsage;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class JobTimeoutAndFailureTest extends TestCase
{
    public function test_advance_provisioning_batch_sets_explicit_timeout_tries_and_logs_failures(): void
    {
        $job = new AdvanceProvisioningBatch(42);

        $this->assertSame(3, $job->tries);
        $this->assertSame(120, $job->timeout);

        Log::shouldReceive('warning')
            ->once()
            ->with('Bulk provisioning batch advance failed.', [
                'batch_id' => 42,
                'error' => 'Simulated failure',
            ]);

        $job->failed(new RuntimeException('Simulated failure'));
    }

    public function test_recover_usage_sets_explicit_timeout_and_logs_failures(): void
    {
        $job = new RecoverUsage(7);

        $this->assertSame(1, $job->tries);
        $this->assertSame(600, $job->timeout);

        Log::shouldReceive('warning')
            ->once()
            ->with('Usage recovery failed.', [
                'server_id' => 7,
                'error' => 'Timed out',
            ]);

        $job->failed(new RuntimeException('Timed out'));
    }
}
