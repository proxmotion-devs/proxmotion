<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationStatus;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Models\BulkOperation;
use App\Models\BulkOperationItem;
use App\Models\ProvisioningBatchItem;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Provisioning\TaskFailer;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What was waiting or under way when a backup was taken comes back with it
 * (docs/adr/0068 §7). It went on after the backup, so running it again could
 * reinstall a server a second time or create one twice: it ends here, and
 * administrators decide what still has to be done.
 */
final readonly class InterruptedWork
{
    public const string MESSAGE = 'The panel was restored from a backup taken while this was waiting or running. Check the server before you try again.';

    public function __construct(private TaskFailer $failer) {}

    /** @return int how many tasks ended */
    public function end(): int
    {
        // First, so that nothing starts the next server when a task ends.
        DB::transaction(function (): void {
            $operations = BulkOperation::query()->whereNull('finished_at')->pluck('id');
            BulkOperation::query()->whereKey($operations)->update(['status' => BulkOperationStatus::Cancelled]);
            BulkOperationItem::query()->whereIn('bulk_operation_id', $operations)->where('status', BulkItemStatus::Pending)
                ->update(['status' => BulkItemStatus::Cancelled, 'finished_at' => now()]);
            ProvisioningBatchItem::query()->whereNull('server_id')->whereNull('task_id')->whereNull('error')
                ->update(['error' => self::MESSAGE, 'waiting_for_cluster' => false]);
            // One that runs finds out from Proxmox how far it came.
            TemplateCopy::query()->where('status', TemplateCopyStatus::Queued)
                ->update(['status' => TemplateCopyStatus::Failed, 'error' => self::MESSAGE, 'finished_at' => now()]);
        });

        $ended = 0;

        foreach (Task::query()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->orderBy('id')->get() as $task) {
            try {
                $this->failer->interrupt($task, self::MESSAGE);
            } catch (Throwable $e) {
                // One of them must neither keep the panel closed nor run again.
                report($e);
                Task::query()->whereKey($task->id)->update(['status' => TaskStatus::Failed, 'error' => self::MESSAGE, 'secret' => null, 'finished_at' => now()]);
            }

            $ended++;
        }

        return $ended;
    }
}
