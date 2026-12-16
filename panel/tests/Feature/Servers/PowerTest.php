<?php

namespace Tests\Feature\Servers;

use App\Domain\Servers\ServerPower;
use App\Domain\Settings\PanelSettings;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class PowerTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addVm(100, 'web1.example.com')->install();
        $this->server = Server::factory()->for($this->node)->create(['vmid' => 100]);
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function power(string $action): TestResponse
    {
        return $this->actingAs($this->admin)
            ->from(route('admin.servers.show', $this->server))
            ->post(route('admin.servers.power', ['server' => $this->server, 'action' => $action]));
    }

    public function test_admins_can_stop_and_start_a_server()
    {
        $this->power('stop')->assertRedirect(route('admin.servers.show', $this->server));
        $this->assertSame('stopped', $this->proxmox->vms[100]['status']);

        $this->power('start');
        $this->assertSame('running', $this->proxmox->vms[100]['status']);

        $this->assertSame(['stop', 'start'], Task::query()->orderBy('id')->pluck('type')->map->value->all());
        $this->assertSame(2, Task::query()->where('status', TaskStatus::Succeeded)->count());
        $this->assertSame($this->admin->id, Task::query()->firstOrFail()->user_id);
        $this->assertSame(ServerStatus::Active, $this->server->refresh()->status, 'Power actions never change the server status.');
    }

    public function test_a_shutdown_asks_the_guest_and_cuts_the_power_after_the_timeout()
    {
        PanelSettings::save(['shutdown_timeout_seconds' => 300]);

        $this->power('shutdown');

        $write = collect($this->proxmox->writes)->firstWhere('path', '/nodes/pve1/qemu/100/status/shutdown');
        $this->assertNotNull($write);
        $this->assertEquals(1, $write['data']['forceStop']);
        $this->assertEquals(300, $write['data']['timeout']);
        $this->assertSame('stopped', $this->proxmox->vms[100]['status']);
    }

    public function test_starting_a_paused_vm_resumes_it()
    {
        $this->proxmox->vms[100]['paused'] = true;

        $this->power('start');

        $this->assertContains('POST /nodes/pve1/qemu/100/status/resume', $this->proxmox->writePaths());
        $this->assertNotContains('POST /nodes/pve1/qemu/100/status/start', $this->proxmox->writePaths());
        $this->assertFalse($this->proxmox->vms[100]['paused']);
    }

    public function test_actions_do_nothing_when_the_vm_is_already_in_that_state()
    {
        $this->power('start');

        $this->assertNotContains('POST /nodes/pve1/qemu/100/status/start', $this->proxmox->writePaths());
        $this->assertSame(TaskStatus::Succeeded, Task::query()->sole()->status);
    }

    public function test_rebooting_a_stopped_server_starts_it()
    {
        $this->proxmox->vms[100]['status'] = 'stopped';

        $this->power('reboot');

        $this->assertContains('POST /nodes/pve1/qemu/100/status/start', $this->proxmox->writePaths());
        $this->assertSame('running', $this->proxmox->vms[100]['status']);
    }

    public function test_a_guest_that_ignores_a_reboot_is_stopped_and_started_again()
    {
        PanelSettings::save(['shutdown_timeout_seconds' => 45]);
        $this->proxmox->vms[100]['pid'] = 1234;
        $this->proxmox->ignoresReboot = [100];

        $this->power('reboot');

        $task = Task::query()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('The guest did not shut down within 45 seconds, so it was stopped and started again.', collect($task->steps)->firstWhere('key', 'reboot')['message'] ?? null);
        $reboot = collect($this->proxmox->writes)->firstWhere('path', '/nodes/pve1/qemu/100/status/reboot');
        $this->assertEquals(45, $reboot['data']['timeout'], 'The shutdown timeout of the panel applies to reboots too.');
        $paths = $this->proxmox->writePaths();
        $this->assertSame(['POST /nodes/pve1/qemu/100/status/reboot', 'POST /nodes/pve1/qemu/100/status/stop', 'POST /nodes/pve1/qemu/100/status/start'], array_values(array_filter($paths, fn (string $path) => str_contains($path, '/status/'))));
        $this->assertSame('running', $this->proxmox->vms[100]['status']);
        $this->assertNotSame(1234, $this->proxmox->vms[100]['pid']);
    }

    public function test_a_reboot_that_fails_for_another_reason_never_stops_the_vm()
    {
        $this->proxmox->ignoresReboot = [100];
        $this->proxmox->rebootFailure = 'VM is locked (backup)';

        $this->power('reboot');

        $task = Task::query()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('VM is locked (backup)', (string) $task->error);
        $this->assertNotContains('POST /nodes/pve1/qemu/100/status/stop', $this->proxmox->writePaths());
        $this->assertSame('running', $this->proxmox->vms[100]['status']);
    }

    public function test_a_reboot_of_a_vm_managed_by_proxmox_ha_waits_for_the_new_process()
    {
        Sleep::fake();
        $this->proxmox->vms[100]['pid'] = 1234;
        $this->proxmox->pending[100] = ['cores' => 4];
        $this->server->forceFill(['reboot_required' => true])->save();
        // The reboot task only hands the request to the HA manager: the old VM still runs for a while.
        $this->proxmox->haReboots[100] = 3;

        $this->power('reboot');

        $task = Task::query()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertNull(collect($task->steps)->firstWhere('key', 'reboot')['message'] ?? null);
        $this->assertNotSame(1234, $this->proxmox->vms[100]['pid']);
        $this->assertSame(4, $this->proxmox->vms[100]['config']['cores']);
        $this->assertFalse($this->server->refresh()->reboot_required, 'Cleared only once the VM really restarted.');
    }

    public function test_a_reboot_that_never_restarts_the_vm_says_so()
    {
        Sleep::fake(syncWithCarbon: true);
        $this->proxmox->vms[100]['pid'] = 1234;
        $this->proxmox->haReboots[100] = 1000;

        $this->power('reboot');

        $task = Task::query()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame('The server was shut down but had not started again after 60 seconds.', collect($task->steps)->firstWhere('key', 'reboot')['message'] ?? null);
        $this->assertSame(1234, $this->proxmox->vms[100]['pid']);
    }

    /**
     * Without process ids only the uptime tells a restart; from an uptime of 0
     * a VM that restarted at once and one that did not grow alike, so the stop
     * the HA manager makes in between tells it.
     */
    public function test_a_fast_reboot_from_an_uptime_of_zero_is_seen_without_process_ids()
    {
        Sleep::fake(syncWithCarbon: true);
        $this->proxmox->reportsPid = false;
        $this->proxmox->tracksUptime = true;
        $this->proxmox->vms[100]['booted_at'] = Carbon::now()->getTimestamp();
        $this->proxmox->pending[100] = ['cores' => 4];
        $this->server->forceFill(['reboot_required' => true])->save();
        $this->proxmox->haReboots[100] = 1;
        $this->proxmox->haRebootDowntime[100] = 1;

        $this->power('reboot');

        $task = Task::query()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertNull(collect($task->steps)->firstWhere('key', 'reboot')['message'] ?? null);
        $this->assertSame(4, $this->proxmox->vms[100]['config']['cores']);
        $this->assertFalse($this->server->refresh()->reboot_required);
    }

    public function test_a_vm_whose_uptime_fell_has_restarted()
    {
        Sleep::fake(syncWithCarbon: true);
        $this->proxmox->reportsPid = false;
        $this->proxmox->tracksUptime = true;
        $this->proxmox->vms[100]['booted_at'] = Carbon::now()->getTimestamp() - 500;
        $this->proxmox->haReboots[100] = 1;

        $this->power('reboot');

        $this->assertNull(collect(Task::query()->sole()->steps)->firstWhere('key', 'reboot')['message'] ?? null);
    }

    public function test_a_vm_without_process_ids_that_keeps_running_is_not_taken_for_restarted()
    {
        Sleep::fake(syncWithCarbon: true);
        $this->proxmox->reportsPid = false;
        $this->proxmox->tracksUptime = true;
        $this->proxmox->vms[100]['booted_at'] = Carbon::now()->getTimestamp();
        $this->server->forceFill(['reboot_required' => true])->save();
        $this->proxmox->haReboots[100] = 1000;

        $this->power('reboot');

        $this->assertSame('The server was shut down but had not started again after 60 seconds.', collect(Task::query()->sole()->steps)->firstWhere('key', 'reboot')['message'] ?? null);
        $this->assertTrue($this->server->refresh()->reboot_required);
    }

    public function test_power_actions_are_audited()
    {
        $this->power('reboot');

        $log = AuditLog::query()->sole();
        $this->assertSame('server.power', $log->action);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame('reboot', $log->properties['action'] ?? null);
        $this->assertTrue($log->subject?->is($this->server));
    }

    public function test_suspended_servers_cannot_be_powered_on()
    {
        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();
        $this->proxmox->vms[100]['status'] = 'stopped';

        $this->power('start')->assertRedirect(route('admin.servers.show', $this->server));

        $this->assertSame('stopped', $this->proxmox->vms[100]['status']);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_unknown_actions_are_not_found()
    {
        $this->power('hibernate')->assertNotFound();
    }

    public function test_only_one_task_runs_at_a_time()
    {
        $task = new Task;
        $task->forceFill(['server_id' => $this->server->id, 'type' => TaskType::Create, 'status' => TaskStatus::Running, 'steps' => []])->save();

        $this->power('stop')->assertRedirect(route('admin.servers.show', $this->server));

        $this->assertSame(1, Task::query()->count());
        $this->assertSame('running', $this->proxmox->vms[100]['status']);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_the_page_loads_power_state_and_guest_agent_reachability_after_rendering()
    {
        $this->proxmox->agentDown[100] = true;

        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('power')
                ->missing('agent')
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('power', 'running')
                    ->where('agent', false)));
    }

    public function test_the_server_list_loads_power_states_after_rendering_with_one_request_per_cluster()
    {
        $this->proxmox->addVm(101, 'web2.example.com', status: 'stopped');
        $stopped = Server::factory()->for($this->node)->create(['vmid' => 101]);
        // No VM 102 in Proxmox: its state is unknown.
        $missing = Server::factory()->for($this->node)->create(['vmid' => 102]);

        $this->actingAs($this->admin)
            ->get(route('admin.servers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('power')
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where("power.{$this->server->uuid}", 'running')
                    ->where("power.{$stopped->uuid}", 'stopped')
                    ->where("power.{$missing->uuid}", null)));

        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?: '', '/cluster/resources')));
    }

    public function test_the_server_list_tolerates_a_cluster_secret_encrypted_with_another_key()
    {
        $otherKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $this->cluster->newQuery()->whereKey($this->cluster->id)
            ->update(['token_secret' => $otherKey->encrypt('test-token-secret')]);

        $this->actingAs($this->admin)
            ->get(route('admin.servers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where("power.{$this->server->uuid}", null)));

        Http::assertNothingSent();
    }

    public function test_the_guest_agent_of_a_vm_stopped_in_proxmox_is_not_asked()
    {
        $this->proxmox->vms[100]['status'] = 'stopped';

        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('power', 'stopped')
                    ->where('agent', null)));

        $this->assertNotContains('POST /nodes/pve1/qemu/100/agent/ping', $this->proxmox->writePaths());
    }

    /**
     * @param  array{state: string, node: string|null}  $vm
     */
    private function assertLiveState(?string $power, array $vm, ?bool $agent): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('power', $power)
                    ->where('vm', $vm)
                    ->where('agent', $agent)));
    }

    public function test_the_page_says_when_proxmox_has_no_vm_for_the_server()
    {
        unset($this->proxmox->vms[100]);

        $this->assertLiveState(null, ['state' => 'missing', 'node' => null], null);

        $this->assertNotContains('POST /nodes/pve1/qemu/100/agent/ping', $this->proxmox->writePaths());
        $this->assertSame(ServerStatus::Active, $this->server->refresh()->status, 'Drift is only reported, never acted on (ADR 0005).');
    }

    public function test_a_vm_migrated_to_another_node_in_proxmox_is_not_reported_as_missing()
    {
        $this->proxmox->vms[100]['node'] = 'pve2';
        $this->proxmox->strictNode = [100];

        $this->assertLiveState(null, ['state' => 'elsewhere', 'node' => 'pve2'], null);
    }

    public function test_a_vm_ha_restarted_on_another_node_is_not_reported_stopped()
    {
        // The server's node went down and HA started the VM on pve2. Proxmox still answers
        // status/current for the dead node, with "stopped" (PVE 9.3.1, 2026-12-16).
        $this->proxmox->vms[100]['node'] = 'pve2';
        $this->proxmox->offlineNodes = ['pve1'];

        $this->assertLiveState(null, ['state' => 'elsewhere', 'node' => 'pve2'], null);
        $this->assertNotContains('POST /nodes/pve1/qemu/100/agent/ping', $this->proxmox->writePaths());
    }

    public function test_the_power_state_of_a_vm_on_a_node_that_is_down_is_unknown()
    {
        $this->proxmox->offlineNodes = ['pve1'];

        $this->assertLiveState(null, ['state' => 'present', 'node' => null], null);
    }

    public function test_a_stopped_vm_on_its_node_is_still_reported_stopped()
    {
        $this->proxmox->vms[100]['status'] = 'stopped';

        $this->assertLiveState('stopped', ['state' => 'present', 'node' => null], null);
    }

    public function test_a_move_the_panel_has_not_recorded_is_not_reported_as_missing()
    {
        unset($this->proxmox->vms[100]);
        // Proxmox moved the VM, then a later step failed (Finish the move, docs/adr/0037 §7).
        (new ServerMove)->forceFill([
            'server_id' => $this->server->id,
            'kind' => ServerMoveKind::Node,
            'status' => ServerMoveStatus::Failed,
            'source_location_id' => $this->server->location_id,
            'source_cluster_id' => $this->server->cluster_id,
            'source_node_id' => $this->server->node_id,
            'source_vmid' => 100,
            'target_location_id' => $this->server->location_id,
            'target_cluster_id' => $this->server->cluster_id,
            'target_node_id' => $this->server->node_id,
            'target_vmid' => 100,
            'migrated_at' => now(),
        ])->save();

        $this->assertLiveState(null, ['state' => 'moving', 'node' => null], null);
    }

    public function test_the_guest_agent_is_not_asked_while_the_power_state_is_unknown()
    {
        // QemuResource::status() says "unknown" when Proxmox leaves the field out.
        $this->proxmox->vms[100]['status'] = 'unknown';

        $this->assertLiveState(null, ['state' => 'present', 'node' => null], null);

        $this->assertNotContains('POST /nodes/pve1/qemu/100/agent/ping', $this->proxmox->writePaths());
    }

    public function test_the_api_reports_an_unknown_power_state_for_a_missing_vm()
    {
        unset($this->proxmox->vms[100]);

        $this->assertNull(app(ServerPower::class)->state($this->server));
    }
}
