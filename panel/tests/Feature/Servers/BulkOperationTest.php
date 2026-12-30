<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Domain\Access\AccessScope;
use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationKind;
use App\Enums\BulkOperationStatus;
use App\Enums\Permission;
use App\Enums\PowerAction;
use App\Enums\ServerMoveStatus;
use App\Enums\TaskStatus;
use App\Jobs\AdvanceBulkOperation;
use App\Jobs\RunServerTask;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\BulkOperationItem;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Bulk\BulkOperations;
use App\Provisioning\Bulk\BulkPlanner;
use App\Provisioning\Bulk\BulkSpec;
use App\Provisioning\ServerCreator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/** Operations on many servers (docs/adr/0093). */
class BulkOperationTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private User $admin;

    private Node $pve1;

    private Node $pve2;

    /** @var Collection<int, Server> */
    private Collection $servers;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000);
        $this->proxmox->nodes = ['pve1', 'pve2'];
        FakeProxmoxCluster::installAll(['pve1.example.com' => $this->proxmox]);

        $this->servers = new Collection;

        foreach (['a', 'b', 'c'] as $name) {
            $this->servers->push(app(ServerCreator::class)->create($this->order(['hostname' => "{$name}.example.com"]))->refresh());
        }

        $this->addNode('pve2');
        $this->pve1 = Node::query()->where('name', 'pve1')->sole();
        $this->pve2 = Node::query()->where('name', 'pve2')->sole();
    }

    private function submit(BulkSpec $spec, int $concurrency = 2, ?Collection $servers = null): BulkOperation
    {
        return app(BulkOperations::class)->submit($this->admin, (string) Str::uuid(), $spec, $servers ?? $this->servers, $concurrency, '127.0.0.1');
    }

    private function advance(BulkOperation $operation): BulkOperation
    {
        app(BulkOperations::class)->advance($operation);

        return $operation->refresh();
    }

    /** @return list<string> */
    private function statuses(BulkOperation $operation): array
    {
        return array_values($operation->items()->orderBy('position')->get()->map(fn (BulkOperationItem $item) => $item->status->value)->all());
    }

    private function item(BulkOperation $operation, int $position): BulkOperationItem
    {
        return $operation->items()->where('position', $position)->sole();
    }

    public function test_servers_are_worked_on_only_as_many_at_once_as_chosen()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot));

        $this->advance($operation);
        $this->assertSame(['running', 'running', 'pending'], $this->statuses($operation));

        // Nothing changes while they run.
        $this->advance($operation);
        $this->assertSame(['running', 'running', 'pending'], $this->statuses($operation));

        $this->item($operation, 1)->task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->item($operation, 2)->task->forceFill(['status' => TaskStatus::Failed, 'error' => 'It broke.'])->save();
        $this->advance($operation);
        $this->assertSame(['succeeded', 'failed', 'running'], $this->statuses($operation));
        $this->assertSame('It broke.', $this->item($operation, 2)->error);
        $this->assertSame(BulkOperationStatus::Running, $operation->status);

        $this->item($operation, 3)->task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->advance($operation);
        $this->assertSame(BulkOperationStatus::Finished, $operation->status);
        $this->assertNotNull($operation->finished_at);
        $this->assertSame(3, Task::query()->where('type', 'reboot')->count());
    }

    public function test_a_pause_starts_nothing_more_and_a_cancel_leaves_running_ones_alone()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot), 1);
        $this->advance($operation);
        $operations = app(BulkOperations::class);

        $this->assertTrue($operations->setPaused($operation, true, $this->admin, null));
        $this->assertFalse($operations->setPaused($operation, true, $this->admin, null));
        $this->item($operation, 1)->task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->advance($operation->refresh());
        $this->assertSame(['succeeded', 'pending', 'pending'], $this->statuses($operation));

        $operations->setPaused($operation, false, $this->admin, null);
        $this->advance($operation->refresh());
        $this->assertSame(['succeeded', 'running', 'pending'], $this->statuses($operation));

        $this->assertTrue($operations->cancel($operation, $this->admin, null));
        $this->advance($operation->refresh());
        $this->assertSame(['succeeded', 'running', 'cancelled'], $this->statuses($operation));
        $this->assertNull($operation->finished_at);

        $this->item($operation, 2)->task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->advance($operation);
        $this->assertSame(BulkOperationStatus::Cancelled, $operation->status);
        $this->assertNotNull($operation->finished_at);

        // What was cancelled can still be done.
        $this->assertSame(1, $operations->retry($operation, null, $this->admin, null));
        $this->advance($operation->refresh());
        $this->assertSame(['succeeded', 'succeeded', 'running'], $this->statuses($operation));
    }

    public function test_a_node_is_emptied_onto_the_others_and_each_server_is_checked_there()
    {
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Move, sourceNode: $this->pve1), 3);
        $this->assertSame([$this->pve2->id], $operation->items()->pluck('target_node_id')->unique()->values()->all());

        $this->advance($operation);
        $this->advance($operation);

        $this->assertSame(['succeeded', 'succeeded', 'succeeded'], $this->statuses($operation));
        $this->assertSame(0, Server::query()->where('node_id', $this->pve1->id)->count());
        $this->assertSame(3, ServerMove::query()->where('status', ServerMoveStatus::Succeeded)->count());
        foreach ($this->servers as $server) {
            $this->assertSame($server->vmid, $server->fresh()?->vmid);
        }
    }

    public function test_a_plan_counts_the_servers_planned_before()
    {
        // Room for one more server of 2 GiB.
        $this->pve2->forceFill(['memory_bytes' => (int) ($this->servers[0]->memory_mib * 1.5) * 1024 ** 2, 'memory_overcommit' => 1])->save();

        $plan = app(BulkPlanner::class)->plan(new BulkSpec(BulkOperationKind::Move, target: $this->pve2->refresh()), $this->servers);

        $this->assertCount(1, array_filter($plan, fn ($item) => $item->refusal === null));
        $this->assertCount(2, array_filter($plan, fn ($item) => $item->refusal === 'The chosen node does not have enough free CPU, memory or server slots for this server.'));
    }

    public function test_an_unsettled_move_keeps_its_slot_until_proxmox_has_answered()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Move, target: $this->pve2), 1);
        $this->advance($operation);
        $item = $this->item($operation, 1);
        $item->task->forceFill(['status' => TaskStatus::Failed, 'error' => 'The connection was cut.'])->save();
        $item->move->forceFill(['status' => ServerMoveStatus::Failed, 'settling_at' => now()])->save();

        $this->advance($operation);
        $this->assertSame(['settling', 'pending', 'pending'], $this->statuses($operation));

        $item->move->forceFill(['settling_at' => null])->save();
        $this->advance($operation);
        $this->assertSame(['failed', 'running', 'pending'], $this->statuses($operation));
        $this->assertSame('The connection was cut.', $this->item($operation, 1)->error);
    }

    public function test_a_task_that_ended_without_the_server_arriving_is_no_success()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Move, target: $this->pve2), 1);
        $this->advance($operation);
        $this->item($operation, 1)->task->forceFill(['status' => TaskStatus::Succeeded])->save();

        $this->advance($operation);

        $this->assertSame(BulkItemStatus::Failed, $this->item($operation, 1)->status);
        $this->assertStringContainsString('not recorded where it should be', (string) $this->item($operation, 1)->error);
    }

    public function test_a_task_queued_by_a_worker_that_died_is_found_again()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot), 1);
        $this->advance($operation);
        $task = $this->item($operation, 1)->task_id;
        $this->item($operation, 1)->forceFill(['task_id' => null])->save();

        $this->advance($operation);
        $this->assertSame($task, $this->item($operation, 1)->task_id);
        $this->assertSame(1, Task::query()->where('type', 'reboot')->count());

        // Without a task it goes back into the queue and is started once.
        Task::query()->whereKey($task)->delete();
        $this->advance($operation);
        $this->assertSame(['running', 'pending', 'pending'], $this->statuses($operation));
        $this->assertSame(1, Task::query()->where('type', 'reboot')->count());
    }

    public function test_a_busy_server_is_tried_again_later()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot), 1);
        $busy = $this->servers[0]->tasks()->latest('id')->firstOrFail();
        $busy->forceFill(['status' => TaskStatus::Running])->save();

        $this->advance($operation);
        $this->assertSame(['pending', 'running', 'pending'], $this->statuses($operation));
        $this->assertNotNull($this->item($operation, 1)->retry_at);

        $busy->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->item($operation, 2)->task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->travel(31)->seconds();
        $this->advance($operation);
        $this->assertSame(['running', 'succeeded', 'pending'], $this->statuses($operation));
    }

    public function test_it_stops_when_the_administrator_loses_the_right()
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot));
        $this->admin->forceFill(['disabled_at' => now()])->save();

        $this->advance($operation);

        $this->assertSame(['failed', 'failed', 'failed'], $this->statuses($operation));
        $this->assertSame(0, Task::query()->where('type', 'reboot')->count());
    }

    public function test_disks_move_to_another_storage_and_the_storage_is_empty()
    {
        $this->pve1->storages()->forceCreate([
            'name' => 'second', 'type' => 'lvmthin', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 500 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        $operation = $this->submit(new BulkSpec(BulkOperationKind::MoveDisk, storage: 'second', sourceNode: $this->pve1, sourceStorage: 'local-lvm'), 3);
        $this->advance($operation);
        $this->advance($operation);

        $this->assertSame(['succeeded', 'succeeded', 'succeeded'], $this->statuses($operation));
        $this->assertSame(3, Server::query()->where('storage_id', Storage::query()->where('name', 'second')->sole()->id)->count());
    }

    public function test_the_page_shows_the_plan_and_starts_it_once()
    {
        Queue::fake([AdvanceBulkOperation::class]);
        $uuids = $this->servers->pluck('uuid')->all();

        $this->actingAs($this->admin)
            ->get(route('admin.bulk-operations.create', ['kind' => 'move', 'node' => $this->pve1->uuid]))
            ->assertInertia(fn ($page) => $page->component('admin/bulk-operations/Create')
                ->has('plan', 3)
                ->where('plan.0.hostname', 'a.example.com')
                ->where('plan.0.target', 'pve2')
                ->where('source.node', 'pve1'));

        $form = ['kind' => 'move', 'node' => $this->pve1->uuid, 'servers' => $uuids, 'concurrency' => 2, 'maintenance' => true, 'request_uuid' => (string) Str::uuid()];
        $this->post(route('admin.bulk-operations.store'), $form)->assertSessionHasErrors('confirmation');
        $this->assertFalse($this->pve1->refresh()->is_maintenance);

        $this->post(route('admin.bulk-operations.store'), [...$form, 'confirmation' => 'I CONFIRM']);
        $this->post(route('admin.bulk-operations.store'), [...$form, 'confirmation' => 'I CONFIRM']);
        $operation = BulkOperation::query()->sole();
        $this->assertTrue($this->pve1->refresh()->is_maintenance);
        $this->assertSame(1, AuditLog::query()->where('action', 'server.bulk_started')->count());

        // Opened again since: the same form does not close the node a second time.
        $this->pve1->update(['is_maintenance' => false]);
        $this->post(route('admin.bulk-operations.store'), [...$form, 'confirmation' => 'I CONFIRM']);
        $this->assertFalse($this->pve1->refresh()->is_maintenance);

        $this->get(route('admin.bulk-operations.show', $operation))
            ->assertInertia(fn ($page) => $page->has('items', 3)->where('remaining.total', 3)->where('operation.can_manage', true));
        $this->get(route('admin.bulk-operations.index'))
            ->assertInertia(fn ($page) => $page->where('operations.data.0.total', 3));
    }

    public function test_every_kind_asks_for_its_own_permission()
    {
        $support = User::factory()->withTwoFactor()->withPermissions([Permission::ServersView, Permission::ServersPowerStart])->create();
        $query = ['servers' => $this->servers->pluck('uuid')->implode(',')];

        $this->actingAs($support)->get(route('admin.bulk-operations.create', [...$query, 'kind' => 'power', 'action' => 'start']))->assertOk();
        $this->get(route('admin.bulk-operations.create', [...$query, 'kind' => 'power', 'action' => 'reboot']))->assertForbidden();
        $this->get(route('admin.bulk-operations.create', [...$query, 'kind' => 'move']))->assertForbidden();

        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot));
        $this->post(route('admin.bulk-operations.cancel', $operation))->assertForbidden();
    }

    public function test_an_operation_with_a_server_outside_the_scope_looks_missing()
    {
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot));
        // An Owner is never limited to a scope.
        $this->admin->forceFill(['role_id' => Role::named('System administrator')->id, 'scope_all' => false])->save();
        DB::table('user_scopes')->insert(['user_id' => $this->admin->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $this->pve2->id, 'effect' => AccessScope::INCLUDE]);

        $this->actingAs($this->admin)->get(route('admin.bulk-operations.show', $operation))->assertNotFound();
        $this->get(route('admin.bulk-operations.index'))->assertInertia(fn ($page) => $page->has('operations.data', 0));
    }

    public function test_a_form_sent_again_after_another_administrator_retried_starts_nothing(): void
    {
        Queue::fake([RunServerTask::class]);
        $operations = app(BulkOperations::class);
        $uuid = (string) Str::uuid();
        $spec = new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot);
        $operation = $operations->submit($this->admin, $uuid, $spec, $this->servers, 3, null);
        $this->advance($operation);
        $this->item($operation, 1)->task->forceFill(['status' => TaskStatus::Failed, 'error' => 'It broke.'])->save();
        $this->advance($operation);
        $other = User::factory()->withTwoFactor()->create();
        $this->assertSame(1, $operations->retry($operation, null, $other, null));

        $this->assertTrue($operations->submit($this->admin, $uuid, $spec, $this->servers, 3, null)->is($operation));
        $this->assertSame($other->id, $operation->refresh()->user_id);
        $this->assertSame(1, BulkOperation::query()->count());
    }

    public function test_a_pause_that_comes_while_the_next_server_is_chosen_starts_nothing(): void
    {
        Queue::fake([RunServerTask::class]);
        $operation = $this->submit(new BulkSpec(BulkOperationKind::Power, PowerAction::Reboot));
        $paused = false;
        BulkOperationItem::retrieved(function () use ($operation, &$paused): void {
            if (! $paused) {
                $paused = true;
                app(BulkOperations::class)->setPaused($operation, true, $this->admin, null);
            }
        });

        $this->advance($operation);

        $this->assertTrue($paused);
        $this->assertSame(['pending', 'pending', 'pending'], $this->statuses($operation));
        $this->assertFalse(Task::query()->where('type', 'reboot')->exists());
    }
}
