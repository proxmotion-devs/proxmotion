<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessScope;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Role;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TaskIndexTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $values */
    private function task(Server $server, array $values = []): Task
    {
        $task = new Task;
        $task->forceFill([
            'server_id' => $server->id, 'node_id' => $server->node_id, 'type' => TaskType::Start,
            'status' => TaskStatus::Succeeded, 'steps' => [], ...$values,
        ])->save();

        return $task;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function listed(User $user, array $query): array
    {
        $uuids = [];
        $this->actingAs($user)->get(route('admin.tasks.index', $query))->assertOk()
            ->assertInertia(function (Assert $page) use (&$uuids): void {
                $page->component('admin/tasks/Index');
                $uuids = array_column($page->toArray()['props']['tasks']['data'], 'uuid');
            });

        return $uuids;
    }

    public function test_tasks_are_filtered(): void
    {
        $admin = User::factory()->withTwoFactor()->create();
        $one = Server::factory()->create(['hostname' => 'alpha_1.example.com', 'vmid' => 4711]);
        $two = Server::factory()->create(['hostname' => 'beta.example.com', 'external_id' => '88']);
        $mine = $this->task($one, ['user_id' => $admin->id, 'type' => TaskType::Move]);
        $failed = $this->task($two, ['status' => TaskStatus::Failed, 'error' => 'No.']);
        $running = $this->task($two, ['status' => TaskStatus::Running]);
        $running->forceFill(['created_at' => now()->subDays(20)])->save();

        $all = [$running->uuid, $failed->uuid, $mine->uuid];
        $this->assertSame($all, $this->listed($admin, []));
        $this->assertSame([$running->uuid], $this->listed($admin, ['state' => 'active']));
        $this->assertSame([$failed->uuid], $this->listed($admin, ['state' => 'failed']));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['type' => 'move']));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['actor' => 'staff']));
        $this->assertSame([$running->uuid, $failed->uuid], $this->listed($admin, ['actor' => 'panel']));
        $this->assertSame([$failed->uuid, $mine->uuid], $this->listed($admin, ['days' => 7]));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['cluster' => $one->cluster->uuid]));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['server' => $one->uuid]));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['search' => '4711']));
        $this->assertSame([$running->uuid, $failed->uuid], $this->listed($admin, ['search' => '88']));
        $this->assertSame([$mine->uuid], $this->listed($admin, ['search' => 'a_1']));
        $this->assertSame([], $this->listed($admin, ['search' => '%']));
        $this->assertSame([], $this->listed($admin, ['search' => "' or 1=1 --"]));

        $this->actingAs($admin)->get(route('admin.tasks.index', ['type' => 'nonsense']))->assertSessionHasErrors('type');
    }

    public function test_only_tasks_of_servers_in_scope_are_listed(): void
    {
        $inside = Server::factory()->create();
        $outside = Server::factory()->create();
        $seen = $this->task($inside);
        $this->task($outside);
        $user = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $inside->node_id, 'effect' => AccessScope::INCLUDE]);

        $this->assertSame([$seen->uuid], $this->listed($user, []));
        $this->assertSame([], $this->listed($user, ['server' => $outside->uuid]));
        $this->assertSame([], $this->listed($user, ['cluster' => $outside->cluster->uuid]));
    }

    public function test_the_list_takes_the_same_queries_for_many_tasks(): void
    {
        $admin = User::factory()->withTwoFactor()->create();
        $count = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->listed($admin, []);

            return count(DB::getQueryLog());
        };
        $this->task(Server::factory()->create());
        $count();
        $few = $count();

        foreach (range(1, 12) as $i) {
            $this->task(Server::factory()->create());
        }

        $this->assertSame($few, $count());
    }
}
