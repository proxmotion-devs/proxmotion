<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Location;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->withTwoFactor()->create());
    }

    public function test_it_says_which_setup_steps_are_done(): void
    {
        Location::factory()->create();

        $this->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('setup.locations', true)
                ->where('setup.clusters', false)
                ->where('setup.billing_systems', false));
    }

    public function test_it_counts_the_servers_by_what_they_are_doing(): void
    {
        Server::factory()->count(2)->create();
        Server::factory()->create(['status' => ServerStatus::Suspended]);
        Server::factory()->create(['status' => ServerStatus::Provisioning]);
        Server::factory()->create(['status' => ServerStatus::Reinstalling]);
        Server::factory()->create(['status' => ServerStatus::Error]);
        Server::factory()->create(['status' => ServerStatus::Terminating]);
        Server::factory()->create(['status' => ServerStatus::Terminated]);

        // A server being terminated is neither live nor work in progress.
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->where('scopedServers', ['total' => 6, 'active' => 2, 'suspended' => 1, 'busy' => 2, 'terminating' => 1, 'error' => 1]));
    }

    public function test_the_alerts_name_the_tasks_that_failed_in_the_last_24_hours(): void
    {
        $server = Server::factory()->create();
        $this->task($server, TaskStatus::Failed, now()->subHours(2), 'The guest agent did not answer.');
        $this->task($server, TaskStatus::Failed, now()->subDays(2), 'Too old to be listed.');
        $this->task($server, TaskStatus::Succeeded, now()->subHour());

        $this->get(route('admin.servers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts', 1)
                ->where('alerts.0.key', 'failed-tasks')
                ->where('alerts.0.level', 'critical')
                ->where('alerts.0.count', 1)
                ->where('alerts.0.dismissed', false)
                ->where('alerts.0.subjects.0.name', $server->hostname)
                ->where('alerts.0.subjects.0.detail', 'The guest agent did not answer.'));
    }

    public function test_pages_outside_the_admin_panel_get_no_alerts(): void
    {
        $this->task(Server::factory()->create(), TaskStatus::Failed, now()->subHour());

        $this->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('alerts', []));
    }

    public function test_an_ignored_alert_stays_ignored_until_what_it_counts_changes(): void
    {
        $server = Server::factory()->create();
        $this->task($server, TaskStatus::Failed, now()->subHour());

        $this->from(route('admin.servers.index'))
            ->post(route('admin.dashboard.attention.dismiss', 'failed-tasks'))
            ->assertRedirect(route('admin.servers.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('alerts.0.dismissed', true));

        // Another administrator still sees it.
        $this->actingAs(User::factory()->withTwoFactor()->create())->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('alerts.0.dismissed', false));
        $this->actingAs(User::query()->firstOrFail());

        // A new failure brings it back.
        $this->task($server, TaskStatus::Failed, now()->subMinute());
        $this->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('alerts.0.dismissed', false)->where('alerts.0.count', 2));

        // Ignored again, then shown again by hand.
        $this->post(route('admin.dashboard.attention.dismiss', 'failed-tasks'));
        $this->from(route('admin.dashboard'))
            ->delete(route('admin.dashboard.attention.restore', 'failed-tasks'))->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('alerts.0.dismissed', false));
    }

    public function test_nothing_to_ignore_and_unknown_items_are_refused(): void
    {
        $this->from(route('admin.dashboard'))
            ->post(route('admin.dashboard.attention.dismiss', 'failed-tasks'))->assertRedirect(route('admin.dashboard'));
        $this->assertDatabaseCount('dashboard_dismissals', 0);

        $this->post('/admin/dashboard/attention/nonsense')->assertNotFound();
    }

    private function task(Server $server, TaskStatus $status, \DateTimeInterface $finishedAt, ?string $error = null): Task
    {
        $task = new Task;
        $task->forceFill([
            'server_id' => $server->id,
            'type' => TaskType::Reinstall,
            'status' => $status,
            'steps' => [],
            'error' => $error,
            'finished_at' => $finishedAt,
        ])->save();

        return $task;
    }
}
