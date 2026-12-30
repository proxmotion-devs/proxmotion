<?php

namespace Tests\Feature\Provisioning;

use App\Domain\Servers\ServerReinstaller;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Pipelines\CreateServerPipeline;
use App\Provisioning\ServerCreator;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\TaskFailer;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Creating and reinstalling run in stages (docs/adr/0032): a stage that has to
 * wait ends the job, which queues the next run with a delay, so the worker is
 * free in the meantime. Here jobs are run one by one as a worker would.
 */
class StagedTaskTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private const VMID = 100;

    private FakeProxmoxCluster $proxmox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
    }

    /**
     * The queued run of a task with the given dispatch number.
     */
    private function pushed(int $dispatch): RunServerTask
    {
        return Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->dispatch === $dispatch)->sole();
    }

    /**
     * Run a queued job like a worker: the task is read again, and the job is
     * not on the sync queue, so it queues its next run instead of sleeping.
     */
    private function work(RunServerTask $job): void
    {
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
    }

    private function queuedCreate(): Server
    {
        Queue::fake([RunServerTask::class]);

        return app(ServerCreator::class)->create($this->order());
    }

    private function step(Task $task, string $key): ?array
    {
        return collect($task->steps)->firstWhere('key', $key);
    }

    public function test_a_lost_connection_while_a_clone_runs_is_tried_again()
    {
        $this->proxmox->runningPolls['qmclone'] = 1;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));

        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 10;
        $this->work($this->pushed(1));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Running, $task->status, (string) $task->error);
        $this->assertSame('clone', $task->stage);
        $this->assertSame(2, $task->dispatch);
        $this->assertSame(ServerStatus::Provisioning, $server->refresh()->status);

        $this->proxmox->timeouts = [];

        for ($dispatch = 2; $task->refresh()->status === TaskStatus::Running; $dispatch++) {
            $this->work($this->pushed($dispatch));
        }

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $clones = array_filter($this->proxmox->writePaths(), fn (string $path) => str_ends_with($path, '/clone'));
        $this->assertCount(1, $clones, 'The clone is started once.');
    }

    public function test_clones_onto_one_storage_wait_for_a_free_slot()
    {
        $this->proxmox->runningPolls['qmclone'] = 100;
        Queue::fake([RunServerTask::class]);
        $servers = collect(range(1, CreateServerPipeline::CLONES_PER_STORAGE + 1))
            ->map(fn (int $n) => app(ServerCreator::class)->create($this->order(['hostname' => "web{$n}.example.com"])));

        foreach ($servers as $server) {
            $task = $server->tasks()->sole();
            $this->work(Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task) && $job->dispatch === 0)->sole());
        }

        $clones = array_filter($this->proxmox->writePaths(), fn (string $path) => str_ends_with($path, '/clone'));
        $this->assertCount(CreateServerPipeline::CLONES_PER_STORAGE, $clones);
        $waiting = $servers->last()->tasks()->sole();
        $this->assertSame(TaskStatus::Running, $waiting->status, (string) $waiting->error);
        $this->assertSame('clone', $waiting->stage);
        $this->assertNull($waiting->stageValue('upid'));
        $this->assertSame(1, $waiting->dispatch, 'It waits for a slot in a later run.');

        // A slot frees once a clone ends; the waiting one starts then.
        $this->proxmox->runningPolls['qmclone'] = 0;
        $first = $servers->first()->tasks()->sole();
        $this->work(Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($first) && $job->dispatch === 1)->sole());
        $this->work(Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($waiting) && $job->dispatch === 1)->sole());

        $this->assertNotNull($waiting->refresh()->stageValue('upid') ?? (collect($waiting->steps)->firstWhere('key', 'clone') ? 'done' : null));
        $clones = array_filter($this->proxmox->writePaths(), fn (string $path) => str_ends_with($path, '/clone'));
        $this->assertCount(CreateServerPipeline::CLONES_PER_STORAGE + 1, $clones);
    }

    public function test_a_clone_proxmox_could_not_start_a_worker_for_is_sent_again()
    {
        $this->proxmox->workerStartFailures = 1;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Running, $task->status, (string) $task->error);
        $this->assertSame(1, $task->stageValue('lock_retries'));

        for ($dispatch = 1; $task->refresh()->status === TaskStatus::Running; $dispatch++) {
            $this->work($this->pushed($dispatch));
        }

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertStringNotContainsString('Full clone', (string) collect($task->steps)->firstWhere('key', 'clone')['message']);
    }

    public function test_a_volume_left_by_a_failed_clone_is_named()
    {
        $this->proxmox->failClone = "clone failed: lvcreate 'pve/vm-100-cloudinit' error:   Logical Volume \"vm-100-cloudinit\" already exists in volume group \"pve\"";
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));
        $task = $server->tasks()->sole();

        for ($dispatch = 1; $task->refresh()->status === TaskStatus::Running; $dispatch++) {
            $this->work($this->pushed($dispatch));
        }

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('vm-100-cloudinit', (string) $task->error);
        $this->assertStringContainsString('pvesm free', (string) $task->error);
    }

    public function test_a_clone_request_that_may_have_reached_proxmox_is_not_sent_again()
    {
        $this->proxmox->timeouts['POST #^/nodes/[^/]+/qemu/\d+/clone$#'] = 1;
        $server = $this->queuedCreate();

        $this->work($this->pushed(0));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('the request may have been received', (string) $task->error);
        Queue::assertPushed(RunServerTask::class, 1);
    }

    public function test_proxmox_unreachable_past_the_deadline_ends_the_task()
    {
        $this->proxmox->runningPolls['qmclone'] = 50;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));

        Carbon::setTestNow(Carbon::now()->addMinutes(121));
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 10;
        $this->work($this->pushed(1));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The task did not finish within 120 minutes.', $task->error);
    }

    public function test_a_clone_that_outlasts_a_run_is_checked_again_in_later_runs()
    {
        $this->proxmox->runningPolls['qmclone'] = 2;
        $server = $this->queuedCreate();

        $this->work($this->pushed(0));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Running, $task->status);
        $this->assertSame('clone', $task->stage);
        $this->assertSame(1, $task->dispatch);
        $this->assertStringStartsWith('UPID:', (string) $task->stageValue('upid'));
        $this->assertNotNull($task->heartbeat_at);
        $this->assertTrue($task->deadline_at->equalTo($task->started_at->copy()->addMinutes(120)));
        $this->assertSame(ServerStatus::Provisioning, $server->refresh()->status);
        Queue::assertPushed(RunServerTask::class, fn (RunServerTask $job) => $job->dispatch === 1 && $job->delay === 2);

        $this->work($this->pushed(1));
        $this->assertSame('clone', $task->refresh()->stage);
        $this->assertSame(2, $task->dispatch);

        $this->work($this->pushed(2));

        $task->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertNull($task->stage);
        $this->assertNull($task->stage_state);
        $this->assertSame('done', $this->step($task, 'clone')['status']);
        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $clones = array_filter($this->proxmox->polledTasks, fn (string $upid) => str_contains($upid, ':qmclone:'));
        $this->assertCount(3, $clones, 'One clone, checked once per run.');
        Queue::assertPushed(RunServerTask::class, 3);
    }

    public function test_a_reinstall_waits_for_the_deletion_in_a_later_run_and_keeps_the_mac_address()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $vm = &$this->proxmox->vms[$server->vmid];
        $vm['config']['net0'] = (string) preg_replace('/=[0-9A-F:]{17}/i', '=BC:24:11:AA:BB:CC', (string) $vm['config']['net0']);
        unset($vm);
        // Legacy servers may have no persisted card identity yet.
        $server->forceFill(['network_cards' => null, 'mac_address' => null])->save();

        Queue::fake([RunServerTask::class]);
        $this->proxmox->runningPolls['qmdestroy'] = 1;
        $task = app(ServerReinstaller::class)->request($server->refresh(), $server->osTemplate, [], User::factory()->create(), null);

        $this->work($this->pushed(0));

        $task->refresh();
        $this->assertSame('destroy', $task->stage);
        $this->assertStringContainsString('BC:24:11:AA:BB:CC', (string) $task->input['previous_net0']);
        $this->assertSame(ServerStatus::Reinstalling, $server->refresh()->status);

        $this->work($this->pushed(1));

        $task->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(['stop', 'destroy', 'clone'], array_slice(array_column($task->steps, 'key'), 0, 3));
        $this->assertStringContainsString('BC:24:11:AA:BB:CC', (string) $this->proxmox->vms[$server->vmid]['config']['net0']);
        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
    }

    public function test_replaced_runs_do_nothing_and_their_failure_leaves_the_task_alone()
    {
        $this->proxmox->runningPolls['qmclone'] = 5;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));
        $polls = count($this->proxmox->polledTasks);

        // A copy of the first run (the queue handed it out twice): the task is no longer queued.
        $this->work($this->pushed(0));
        $this->pushed(0)->failed(new RuntimeException('lost'));

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Running, $task->status);
        $this->assertSame(1, $task->dispatch);
        $this->assertCount($polls, $this->proxmox->polledTasks);
        Queue::assertPushed(RunServerTask::class, 2);

        // The latest run failing outside handle() ends the task.
        $this->pushed(1)->failed(new RuntimeException('lost'));

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
    }

    public function test_a_task_an_administrator_ended_is_not_continued()
    {
        $this->proxmox->runningPolls['qmclone'] = 1;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));
        $task = $server->tasks()->sole();
        $polls = count($this->proxmox->polledTasks);

        app(TaskFailer::class)->fail($task, 'Marked as failed by an administrator.');
        $this->work($this->pushed(1));

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('Marked as failed by an administrator.', $task->error);
        $this->assertCount($polls, $this->proxmox->polledTasks);
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        Queue::assertPushed(RunServerTask::class, 2);
    }

    public function test_a_task_past_its_deadline_fails()
    {
        config(['proxmotion.provisioning.deadline_minutes' => 1]);
        $this->proxmox->agentDown[self::VMID] = true;
        Sleep::fake(syncWithCarbon: true);

        $server = app(ServerCreator::class)->create($this->order());

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The task did not finish within 1 minutes.', $task->error);
        $this->assertSame('wait_agent', $task->stage);
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
    }

    public function test_a_run_stops_after_its_time_budget_and_queues_the_rest_at_once()
    {
        $server = $this->queuedCreate();
        $task = $server->tasks()->sole();
        $pipeline = new class implements StagedPipeline
        {
            /** @var list<string> */
            public array $ran = [];

            public function stages(): array
            {
                return ['first', 'second', 'third'];
            }

            public function runStage(Task $task, string $stage): ?int
            {
                $this->ran[] = $stage;
                Carbon::setTestNow(Carbon::now()->addSeconds(StageRunner::RUN_BUDGET_SECONDS));

                return null;
            }
        };

        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();

        $this->assertSame(0, app(StageRunner::class)->advance($task, $pipeline));
        $this->assertSame(['first'], $pipeline->ran);
        $this->assertSame('second', $task->stage);

        $this->assertSame(0, app(StageRunner::class)->advance($task, $pipeline));
        $this->assertNull(app(StageRunner::class)->advance($task, $pipeline));
        $this->assertSame(['first', 'second', 'third'], $pipeline->ran);
        $this->assertNull($task->stage);
    }

    public function test_a_task_cancelled_during_a_stage_never_goes_on_to_the_next()
    {
        $server = $this->queuedCreate();
        $task = $server->tasks()->sole();
        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();
        $pipeline = new class implements StagedPipeline
        {
            /** @var list<string> */
            public array $ran = [];

            public function stages(): array
            {
                return ['backup', 'record', 'prune'];
            }

            public function runStage(Task $task, string $stage): ?int
            {
                $this->ran[] = $stage;
                // An administrator cancels it while its Proxmox task is checked.
                Task::query()->whereKey($task->id)->update(['status' => TaskStatus::Failed, 'finished_at' => now()]);

                return null;
            }
        };

        $this->assertNull(app(StageRunner::class)->advance($task, $pipeline));
        $this->assertSame(['backup'], $pipeline->ran, 'Recording and pruning never run for a cancelled task.');
        $this->assertSame('backup', $task->fresh()->stage);
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
    }

    public function test_a_running_task_can_be_ended_only_without_progress_or_past_its_deadline()
    {
        $server = $this->queuedCreate();
        $task = $server->tasks()->sole();
        $failer = app(TaskFailer::class);
        $task->forceFill([
            'status' => TaskStatus::Running,
            'started_at' => now()->subHours(2),
            'heartbeat_at' => now()->subMinute(),
            'deadline_at' => now()->addMinutes(10),
        ])->save();

        $this->assertFalse($failer->canAbandon($task), 'A long task that still makes progress.');

        $task->forceFill(['heartbeat_at' => now()->subSeconds(RunServerTask::TIMEOUT + 60)])->save();
        $this->assertTrue($failer->canAbandon($task), 'No progress for longer than a job may run.');

        $task->forceFill(['heartbeat_at' => now()->subMinute(), 'deadline_at' => now()->subMinute()])->save();
        $this->assertTrue($failer->canAbandon($task), 'Past its deadline.');
    }

    public function test_an_unpublished_first_job_is_dispatched_after_its_grace_period(): void
    {
        $this->proxmox->runningPolls['qmclone'] = 5;
        $server = $this->queuedCreate();
        $task = $server->tasks()->sole();
        $this->assertNotNull($task->dispatch_due_at);
        Queue::fake([RunServerTask::class]);

        $task->forceFill(['dispatch_due_at' => now()->subMinutes(2)])->save();
        $this->artisan('tasks:redispatch')->assertSuccessful();
        $this->artisan('tasks:redispatch')->assertSuccessful();
        Queue::assertPushed(RunServerTask::class, 1);

        $this->work($this->pushed(0));
        $this->assertSame(TaskStatus::Running, $task->refresh()->status);
        $this->assertSame(1, $task->dispatch);
    }

    public function test_an_unpublished_continuation_is_dispatched_after_its_grace_period(): void
    {
        $this->proxmox->runningPolls['qmclone'] = 5;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));
        $task = $server->tasks()->sole();
        $this->assertNotNull($task->dispatch_due_at);

        // Lost delivery after the task row advanced, while a duplicate may still arrive later.
        Queue::fake([RunServerTask::class]);
        $this->artisan('tasks:redispatch')->assertSuccessful();
        Queue::assertNothingPushed();

        $task->forceFill(['dispatch_due_at' => now()->subMinutes(2)])->save();
        $this->artisan('tasks:redispatch')->assertSuccessful();
        $this->work($this->pushed(1));
        $this->artisan('tasks:redispatch')->assertSuccessful();

        $this->assertSame(2, $task->refresh()->dispatch);
        $this->assertSame(1, $task->claimed_dispatch);
        Queue::assertPushed(RunServerTask::class, 2);
    }

    public function test_duplicate_continuation_for_the_same_dispatch_runs_only_once()
    {
        $this->proxmox->runningPolls['qmclone'] = 5;
        $server = $this->queuedCreate();
        $this->work($this->pushed(0));

        $task = $server->tasks()->sole();
        $this->assertSame(1, $task->dispatch);
        $this->assertSame(0, $task->claimed_dispatch);

        // Two workers receive the same continuation (dispatch 1): only the first claims and polls.
        $first = $this->pushed(1);
        $duplicate = $this->pushed(1);
        $pollsBefore = count($this->proxmox->polledTasks);

        $this->work($first);
        $this->work($duplicate);

        $task->refresh();
        $this->assertSame(TaskStatus::Running, $task->status);
        $this->assertSame(2, $task->dispatch, 'Dispatch advances from 1 to 2, never to 3.');
        $this->assertSame(1, $task->claimed_dispatch);
        $this->assertCount($pollsBefore + 1, $this->proxmox->polledTasks, 'Only one worker polled Proxmox.');
        Queue::assertPushed(RunServerTask::class, 3);
    }

    public function test_a_queue_that_is_away_does_not_fail_a_request_whose_task_is_saved(): void
    {
        $server = Server::factory()->for($this->node)->create(['vmid' => 4100]);
        config(['queue.default' => 'nowhere']);

        $task = app(TaskRunner::class)->start($server, TaskType::Start);

        $this->assertSame(TaskStatus::Queued, $task->refresh()->status);
        Queue::fake([RunServerTask::class]);
        $this->travel(2)->minutes();
        $this->artisan('tasks:redispatch')->assertSuccessful();
        Queue::assertPushed(RunServerTask::class, 1);
    }
}
