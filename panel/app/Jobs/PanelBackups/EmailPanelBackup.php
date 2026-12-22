<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\BackupEmail;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

final class EmailPanelBackup implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $uuid, public string $delivery, public string $recipientHash) {}

    public function retryUntil(): CarbonInterface
    {
        return now()->addMinutes(30);
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->delivery))->expireAfter($this->timeout + 30)->releaseAfter(60)];
    }

    public function handle(BackupEmail $email): void
    {
        try {
            $email->deliver($this->uuid, $this->delivery, $this->recipientHash);
        } catch (Throwable) {
            // Neither the worker log nor failed_jobs may receive an SMTP reply or its trace.
            throw new RuntimeException(BackupEmail::FAILED);
        }
    }

    public function failed(?Throwable $error): void
    {
        app(BackupEmail::class)->fail($this->uuid, $this->delivery, BackupEmail::FAILED, $error);
    }
}
