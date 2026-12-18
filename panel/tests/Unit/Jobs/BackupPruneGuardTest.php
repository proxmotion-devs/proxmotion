<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use App\Jobs\DeleteBackupVolume;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Tests\TestCase;

class BackupPruneGuardTest extends TestCase
{
    public function test_delete_backup_volume_is_unique_per_backup(): void
    {
        $job = new DeleteBackupVolume(99);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('99', $job->uniqueId());
        $this->assertSame(1800, $job->uniqueFor);
    }

    public function test_backups_prune_schedule_prevents_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($item) => str_contains((string) $item->command, 'backups:prune'));

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
    }
}
