<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\MaintenanceRefused;
use App\Domain\Infrastructure\NodeMaintenance;
use App\Domain\Settings\PanelSettings;
use App\Enums\BulkOperationStatus;
use App\Enums\MaintenanceWindowStatus;
use App\Enums\NodeStatus;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Jobs\AdvanceBulkOperation;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\MaintenanceWindow;
use App\Models\Node;
use App\Models\Notice;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\ServerCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/** Planned maintenance of nodes (docs/adr/0100). */
class NodeMaintenanceTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private User $admin;

    private FakeProxmoxCluster $proxmox;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->travelTo('2027-01-10 12:00:00');
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000);
        $this->proxmox->nodes = ['pve1', 'pve2'];
        FakeProxmoxCluster::installAll(['pve1.example.com' => $this->proxmox]);
    }

    /** @param array<string, mixed> $values */
    private function plan(array $values = []): MaintenanceWindow
    {
        $this->actingAs($this->admin)->post(route('admin.maintenance-windows.store'), $this->input($values))->assertSessionHasNoErrors()->assertRedirect();

        return MaintenanceWindow::query()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function input(array $values = []): array
    {
        return [
            'node' => $this->node->uuid, 'starts_at' => '2027-01-10T13:00', 'ends_at' => '2027-01-10T15:00', 'reason' => 'Kernel update',
            'evacuate' => false, 'concurrency' => 2, 'auto_finish' => false, ...$values,
        ];
    }

    private function tick(): void
    {
        $this->artisan('nodes:maintenance')->assertSuccessful();
    }

    private function synced(): void
    {
        $this->node->cluster->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->node->forceFill(['bridges_read_at' => now()])->save();
    }

    /** @return array<string, string> state by check */
    private function checks(MaintenanceWindow $window): array
    {
        return array_column(app(NodeMaintenance::class)->checks($window->refresh()->unsetRelations()), 'state', 'key');
    }

    public function test_a_window_begins_at_its_time_and_the_node_takes_servers_again_after_it(): void
    {
        PanelSettings::save(['timezone' => 'Europe/Istanbul']);
        $window = $this->plan(['starts_at' => '2027-01-10T16:00', 'ends_at' => '2027-01-10T18:00']);
        $this->assertSame('2027-01-10T13:00:00+00:00', $window->starts_at->toIso8601String());

        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Scheduled, $window->refresh()->status);
        $this->assertFalse($this->node->refresh()->is_maintenance);

        $this->travelTo('2027-01-10 13:00:30');
        $this->tick();
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Active, $window->refresh()->status);
        $this->assertTrue($this->node->refresh()->is_maintenance);
        $this->assertSame(1, Notice::query()->where('event', NotificationEvent::NodeMaintenance)->count());

        // Nothing was read since: it cannot end without a confirmation.
        $this->post(route('admin.maintenance-windows.finish', $window))->assertSessionHasErrors('maintenance');
        $this->assertTrue($this->node->refresh()->is_maintenance);

        $this->travelTo('2027-01-10 14:00:00');
        $this->synced();
        $this->post(route('admin.maintenance-windows.finish', $window))->assertSessionHasNoErrors();
        $this->assertSame(MaintenanceWindowStatus::Finished, $window->refresh()->status);
        $this->assertFalse($this->node->refresh()->is_maintenance);
        $this->assertSame('ok', $window->checks[0]['state'] ?? null);
        $this->assertSame(
            ['node.maintenance_scheduled', 'node.maintenance_started', 'node.maintenance_finished'],
            AuditLog::query()->where('action', 'like', 'node.maintenance%')->orderBy('id')->pluck('action')->all(),
        );

        // Twice is refused and changes nothing.
        $this->post(route('admin.maintenance-windows.finish', $window))->assertSessionHasErrors('maintenance');
    }

    public function test_without_a_beginning_it_begins_at_once_and_a_node_in_maintenance_stays_there(): void
    {
        $this->node->update(['is_maintenance' => true]);
        $window = $this->plan(['starts_at' => null]);
        $this->assertSame(MaintenanceWindowStatus::Active, $window->status);

        $this->synced();
        app(NodeMaintenance::class)->finish($window, $this->admin, false);
        $this->assertTrue($this->node->refresh()->is_maintenance);
    }

    public function test_the_checks_compare_the_node_with_how_it_was(): void
    {
        $server = app(ServerCreator::class)->create($this->order(['hostname' => 'b.example.com']));
        $window = $this->plan(['starts_at' => null]);
        $this->travel(5)->minutes();
        $this->synced();
        $this->assertSame(['ok'], array_values(array_unique($this->checks($window))));

        Storage::query()->where('node_id', $this->node->id)->update(['is_available' => false]);
        $this->node->bridges()->update(['is_active' => false]);
        $this->node->forceFill(['status' => NodeStatus::Offline, 'system' => ['kernel' => '7.0.14-34-pve', 'kernels' => ['7.0.14-36-pve', '7.0.14-34-pve']]])->save();
        $checks = $this->checks($window);
        $this->assertSame('failed', $checks['node']);
        $this->assertSame('failed', $checks['storages']);
        $this->assertSame('failed', $checks['bridges']);
        $this->assertSame('warning', $checks['kernel']);

        $this->assertSame('ok', $checks['tasks']);
        $server->tasks()->latest('id')->firstOrFail()->forceFill(['status' => TaskStatus::Running])->save();
        $this->assertSame('warning', $this->checks($window)['tasks']);

        $this->travel(11)->minutes();
        $this->assertSame('failed', $this->checks($window)['sync']);

        // With a confirmation it ends, and what failed stays on record.
        $this->actingAs($this->admin)->post(route('admin.maintenance-windows.finish', $window), ['despite_failures' => true])->assertSessionHasNoErrors();
        $this->assertContains('failed', array_column($window->refresh()->checks ?? [], 'state'));
    }

    public function test_it_ends_by_itself_only_when_asked_and_every_check_passes(): void
    {
        $window = $this->plan(['starts_at' => null, 'auto_finish' => true]);
        $this->travelTo('2027-01-10 15:01:00');
        $this->tick();
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Active, $window->refresh()->status);
        $this->assertSame(1, Notice::query()->where('subject', 'Maintenance of node :node did not end in time')->count());

        $this->synced();
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Finished, $window->refresh()->status);

        // Without it somebody has to end it.
        $second = $this->plan(['starts_at' => null, 'ends_at' => '2027-01-10T15:30']);
        $this->travelTo('2027-01-10 15:31:00');
        $this->synced();
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Active, $second->refresh()->status);
        $this->assertTrue($this->node->refresh()->is_maintenance);
    }

    public function test_windows_of_a_node_do_not_overlap_and_a_planned_one_can_be_cancelled(): void
    {
        $window = $this->plan();
        $this->post(route('admin.maintenance-windows.store'), $this->input(['starts_at' => '2027-01-10T14:59', 'ends_at' => '2027-01-10T16:00']))->assertSessionHasErrors('maintenance');
        $this->plan(['starts_at' => '2027-01-10T15:00', 'ends_at' => '2027-01-10T16:00']);

        $this->delete(route('admin.maintenance-windows.destroy', $window))->assertSessionHasNoErrors();
        $this->assertSame(MaintenanceWindowStatus::Cancelled, $window->refresh()->status);
        $this->travelTo('2027-01-10 13:05:00');
        $this->tick();
        $this->assertFalse($this->node->refresh()->is_maintenance);

        $active = $this->plan(['starts_at' => null, 'ends_at' => '2027-01-10T14:00']);
        $this->delete(route('admin.maintenance-windows.destroy', $active))->assertSessionHasErrors('maintenance');

        // The next one waits while the first goes on past its end.
        $this->travelTo('2027-01-10 15:05:00');
        $this->tick();
        $this->assertSame(1, MaintenanceWindow::query()->where('status', MaintenanceWindowStatus::Active)->count());
    }

    public function test_a_window_the_panel_slept_through_does_not_begin(): void
    {
        $window = $this->plan();
        $this->travelTo('2027-01-10 15:00:00');
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Cancelled, $window->refresh()->status);
        $this->assertSame('The panel was not running during this window.', $window->note['key'] ?? null);
        $this->assertFalse($this->node->refresh()->is_maintenance);
        $this->assertSame(1, Notice::query()->where('subject', 'Maintenance of node :node did not begin')->count());
    }

    public function test_the_servers_are_moved_once_and_it_ends_after_them(): void
    {
        $server = app(ServerCreator::class)->create($this->order(['hostname' => 'a.example.com']))->refresh();
        $this->addNode('pve2');
        Queue::fake([AdvanceBulkOperation::class]);

        $window = $this->plan(['starts_at' => null, 'evacuate' => true]);
        $this->tick();

        $operation = BulkOperation::query()->sole();
        $this->assertSame($operation->id, $window->refresh()->bulk_operation_id);
        $this->assertSame([$server->id], $operation->items()->pluck('server_id')->all());
        $this->assertSame(2, $operation->concurrency);

        $this->synced();
        $this->expectException(MaintenanceRefused::class);

        try {
            app(NodeMaintenance::class)->finish($window, $this->admin, true);
        } finally {
            $operation->forceFill(['status' => BulkOperationStatus::Cancelled, 'finished_at' => now()])->save();
            app(NodeMaintenance::class)->finish($window->refresh()->unsetRelations(), $this->admin, false);
            $this->assertFalse($this->node->refresh()->is_maintenance);
        }
    }

    public function test_the_servers_stay_when_who_planned_it_may_no_longer_move_them(): void
    {
        app(ServerCreator::class)->create($this->order(['hostname' => 'a.example.com']));
        $window = $this->plan(['evacuate' => true]);
        $this->admin->forceFill(['disabled_at' => now()])->save();
        $this->travelTo('2027-01-10 13:00:00');
        $this->tick();

        $this->assertSame(MaintenanceWindowStatus::Active, $window->refresh()->status);
        $this->assertSame(0, BulkOperation::query()->count());
        $this->assertNotNull($window->note);
    }

    public function test_input_permissions_and_scope(): void
    {
        $this->actingAs($this->admin);
        $url = route('admin.maintenance-windows.store');
        $this->post($url, $this->input(['starts_at' => '2027-01-10T11:00']))->assertSessionHasErrors('starts_at');
        $this->post($url, $this->input(['ends_at' => '2027-01-10T12:30']))->assertSessionHasErrors('ends_at');
        $this->post($url, $this->input(['concurrency' => 11, 'node' => fake()->uuid()]))->assertSessionHasErrors(['concurrency', 'node']);
        $window = $this->plan();
        $this->get(route('admin.maintenance-windows.index', ['node' => $this->node->uuid]))->assertInertia(fn (Assert $page) => $page
            ->component('admin/maintenance-windows/Index')->has('open', 1)->where('open.0.node.name', 'pve1')->has('history.data', 0));

        $viewer = User::factory()->withTwoFactor()->withPermissions([Permission::NodesView])->create();
        $this->actingAs($viewer)->get(route('admin.maintenance-windows.index'))->assertOk();
        $this->post($url, $this->input())->assertForbidden();
        $this->delete(route('admin.maintenance-windows.destroy', $window))->assertForbidden();

        $manager = User::factory()->withTwoFactor()->withPermissions([Permission::NodesView, Permission::NodesManage])->create();
        $this->actingAs($manager)->post($url, $this->input(['evacuate' => true, 'starts_at' => '2027-01-11T10:00', 'ends_at' => '2027-01-11T11:00']))->assertForbidden();

        $manager->forceFill(['scope_all' => false])->save();
        $this->get(route('admin.maintenance-windows.index'))->assertInertia(fn (Assert $page) => $page->has('open', 0)->has('nodes', 0));
        $this->delete(route('admin.maintenance-windows.destroy', $window))->assertNotFound();
        $this->post($url, $this->input())->assertSessionHasErrors('node');
    }

    public function test_nothing_is_moved_for_a_window_that_ends_while_the_moves_are_planned(): void
    {
        app(ServerCreator::class)->create($this->order(['hostname' => 'a.example.com']));
        $this->addNode('pve2');
        Queue::fake([AdvanceBulkOperation::class]);
        $window = $this->plan(['evacuate' => true]);
        BulkOperation::creating(function () use ($window): void {
            MaintenanceWindow::query()->whereKey($window->id)->update(['status' => MaintenanceWindowStatus::Finished, 'finished_at' => now()]);
        });

        $this->travelTo('2027-01-10 13:00:30');
        $this->tick();

        $this->assertSame(0, BulkOperation::query()->count());
        $this->assertNull($window->refresh()->bulk_operation_id);
        Queue::assertNotPushed(AdvanceBulkOperation::class);
    }

    public function test_the_placement_settings_do_not_end_a_window(): void
    {
        $window = $this->plan(['starts_at' => null]);
        $settings = ['is_maintenance' => false, 'cpu_overcommit' => 4, 'memory_overcommit' => 1, 'disk_overcommit' => 1];

        $this->patch(route('admin.nodes.update', $this->node), $settings)->assertSessionHasErrors('is_maintenance');
        $this->assertTrue($this->node->refresh()->is_maintenance);
        $this->patch(route('admin.nodes.update', $this->node), [...$settings, 'is_maintenance' => true])->assertSessionHasNoErrors();

        $this->post(route('admin.maintenance-windows.finish', $window), ['despite_failures' => true])->assertSessionHasNoErrors();
        $this->patch(route('admin.nodes.update', $this->node), $settings)->assertSessionHasNoErrors();
    }

    public function test_a_window_that_begins_as_another_ends_finds_the_node_as_it_was_before_both(): void
    {
        $second = $this->plan(['starts_at' => '2027-01-10T13:00', 'ends_at' => '2027-01-10T15:00']);
        $first = $this->plan(['starts_at' => null, 'ends_at' => '2027-01-10T13:00']);
        $this->travelTo('2027-01-10 13:01:00');
        // The scheduler looks at the second one the moment the first one is saved as finished.
        $begun = false;
        MaintenanceWindow::retrieved(function (MaintenanceWindow $window) use ($first, $second, &$begun): void {
            if (! $begun && $window->is($first) && $window->status === MaintenanceWindowStatus::Finished) {
                $begun = true;
                DB::afterCommit(fn () => app(NodeMaintenance::class)->advance($second));
            }
        });

        app(NodeMaintenance::class)->finish($first->refresh(), $this->admin, true);
        $this->tick();

        $this->assertSame(MaintenanceWindowStatus::Active, $second->refresh()->status);
        $this->assertTrue($this->node->refresh()->is_maintenance);
        app(NodeMaintenance::class)->finish($second, $this->admin, true);
        $this->assertFalse($this->node->refresh()->is_maintenance);
    }

    public function test_a_warning_or_bridges_nobody_read_keep_a_window_from_ending_by_itself(): void
    {
        $window = $this->plan(['starts_at' => null, 'auto_finish' => true]);
        $this->travelTo('2027-01-10 15:01:00');
        $this->node->cluster->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->assertSame('failed', $this->checks($window)['bridges'], 'The bridges are as they were before.');

        $this->synced();
        $this->node->forceFill(['system' => ['kernel' => '7.0.14-34-pve', 'kernels' => ['7.0.14-36-pve', '7.0.14-34-pve']]])->save();
        $this->tick();
        $this->assertSame(MaintenanceWindowStatus::Active, $window->refresh()->status);

        // Someone who saw the warning may end it.
        $this->post(route('admin.maintenance-windows.finish', $window))->assertSessionHasNoErrors();
        $this->assertSame(MaintenanceWindowStatus::Finished, $window->refresh()->status);
    }

    public function test_settings_saved_while_a_window_begins_do_not_open_the_node(): void
    {
        $this->node->update(['is_maintenance' => true]);
        $window = $this->plan();
        $settings = ['is_maintenance' => false, 'cpu_overcommit' => 4, 'memory_overcommit' => 1, 'disk_overcommit' => 1];
        // The form has been checked; the window begins before it is saved.
        $asked = 0;
        MaintenanceWindow::query()->getConnection()->listen(function ($query) use ($window, &$asked): void {
            if (str_contains($query->sql, 'exists') && str_contains($query->sql, 'maintenance_windows') && ++$asked === 1) {
                MaintenanceWindow::query()->whereKey($window->id)->toBase()->update(['status' => MaintenanceWindowStatus::Active->value]);
            }
        });

        $this->patch(route('admin.nodes.update', $this->node), $settings)->assertSessionHasErrors('is_maintenance');
        $this->assertGreaterThan(1, $asked);
        $this->assertTrue($this->node->refresh()->is_maintenance);
    }

    public function test_a_node_removed_during_a_window_comes_back_without_maintenance(): void
    {
        $window = $this->plan(['starts_at' => null]);
        $this->node->delete();
        app(NodeMaintenance::class)->finish($window->refresh(), $this->admin, true);
        $this->assertFalse(Node::withTrashed()->findOrFail($this->node->id)->is_maintenance);
    }
}
