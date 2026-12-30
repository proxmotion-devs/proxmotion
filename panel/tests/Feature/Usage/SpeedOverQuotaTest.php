<?php

namespace Tests\Feature\Usage;

use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Enums\UsageAction;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Server;
use App\Models\UsageViolation;
use App\Models\User;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * A lower port speed over the traffic quota (docs/adr/0087).
 */
class SpeedOverQuotaTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private const string NET0 = 'virtio=BC:24:11:AA:BB:CC,bridge=vmbr0,firewall=1,mtu=1400,rate=125';

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private int $netOut = 0;

    private int $uptime = 3600;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->travelTo(Carbon::parse('2026-10-30 12:00:00'));
        $this->buildInfrastructure();
        config(['proxmotion.usage.traffic_action' => 'throttle']);
        $this->proxmox = (new FakeProxmoxCluster)->addVm(100, 'web1.example.com')->install();
        $this->proxmox->vms[100]['config']['net0'] = self::NET0;
        $this->server = Server::factory()->for($this->node)->create(['vmid' => 100, 'traffic_bytes' => 1000 ** 4, 'port_speed_mbps' => 1000]);
    }

    private function collect(int $sentBytes = 0): void
    {
        $this->netOut += $sentBytes;
        $this->uptime += 300;
        $this->proxmox->stats[100] = [
            'cpu' => 0.1, 'mem' => 1024 ** 3, 'maxmem' => 4 * 1024 ** 3, 'netin' => 0, 'netout' => $this->netOut,
            'diskread' => 0, 'diskwrite' => 0, 'uptime' => $this->uptime,
        ];

        $this->artisan('usage:collect')->assertSuccessful();
        $this->travel(5)->minutes();
    }

    /** Over its quota of 1 TB. */
    private function goOver(): void
    {
        $this->collect();
        $this->collect(1001 * 1000 ** 3);
        $this->server->refresh();
    }

    private function rate(): ?string
    {
        return preg_match('/rate=([\d.]+)/', $this->proxmox->vms[100]['config']['net0'], $match) === 1 ? $match[1] : null;
    }

    public function test_a_server_over_its_quota_goes_on_at_the_lower_speed_until_the_next_period()
    {
        $this->goOver();

        $this->assertSame(ServerStatus::Active, $this->server->status);
        $this->assertSame('running', $this->proxmox->vms[100]['status']);
        $this->assertSame(100, $this->server->throttled_mbps);
        $this->assertSame(1000, $this->server->port_speed_mbps);
        // Only the rate changed: 100 Mbps is 12.5 MB/s.
        $this->assertSame('virtio=BC:24:11:AA:BB:CC,bridge=vmbr0,firewall=1,mtu=1400,rate=12.5', $this->proxmox->vms[100]['config']['net0']);

        $violation = UsageViolation::query()->sole();
        $this->assertSame(UsageAction::Throttle, $violation->action);
        $this->assertNotNull($violation->acted_at);
        $this->assertSame(TaskType::Throttle, $violation->task?->type);
        $this->assertSame(TaskStatus::Succeeded, $violation->task?->status);
        $this->assertSame(100, AuditLog::query()->where('action', 'server.speed_lowered')->sole()->properties['speed_mbps'] ?? null);

        // Unlimited from here on: more traffic does nothing more.
        $this->collect(500 * 1000 ** 3);
        $this->assertSame(1, $this->server->tasks()->count());

        $this->travelTo(Carbon::parse('2026-11-01 00:01:00'));
        $this->collect();

        $this->assertNull($this->server->refresh()->throttled_mbps);
        $this->assertSame('125', $this->rate());
        $this->assertSame(TaskType::Unthrottle, $this->server->tasks()->latest('id')->first()?->type);
        $this->assertTrue(AuditLog::query()->where('action', 'server.speed_restored')->exists());
    }

    public function test_the_package_speed_wins_over_the_panels_and_a_change_of_it_is_followed()
    {
        $package = Package::factory()->create(['over_quota_speed_mbps' => 50]);
        $this->server->forceFill(['package_id' => $package->id])->save();

        $this->goOver();
        $this->assertSame(50, $this->server->throttled_mbps);
        $this->assertSame('6.25', $this->rate());

        $package->update(['over_quota_speed_mbps' => null]);
        $this->collect();

        $this->assertSame(100, $this->server->refresh()->throttled_mbps);
        $this->assertSame('12.5', $this->rate());
    }

    public function test_a_raised_quota_gives_the_speed_back()
    {
        $this->goOver();
        $this->server->forceFill(['traffic_bytes' => 2 * 1000 ** 4])->save();
        $this->collect();

        $this->assertNull($this->server->refresh()->throttled_mbps);
        $this->assertSame('125', $this->rate());
    }

    public function test_an_unlimited_port_speed_is_limited_and_unlimited_again()
    {
        $this->server->forceFill(['port_speed_mbps' => null])->save();
        $this->goOver();
        $this->assertSame('12.5', $this->rate());

        $this->server->forceFill(['traffic_bytes' => null])->save();
        $this->collect();
        $this->assertNull($this->rate());
    }

    public function test_an_adopted_server_gets_back_the_limit_it_had_in_proxmox()
    {
        $this->server->forceFill(['origin' => ServerOrigin::Adopted, 'mac_address' => 'bc:24:11:aa:bb:cc', 'port_speed_mbps' => null])->save();
        $this->proxmox->vms[100]['config']['net0'] = str_replace('rate=125', 'rate=25', self::NET0);
        $this->goOver();
        $this->assertSame('12.5', $this->rate());

        $this->server->forceFill(['traffic_bytes' => null])->save();
        $this->collect();
        $this->assertSame('25', $this->rate());
        $this->assertSame(200, $this->server->refresh()->port_speed_mbps);
    }

    public function test_an_adopted_server_slower_in_proxmox_is_never_made_faster()
    {
        $this->server->forceFill(['origin' => ServerOrigin::Adopted, 'mac_address' => 'bc:24:11:aa:bb:cc', 'port_speed_mbps' => 1000])->save();
        $this->proxmox->vms[100]['config']['net0'] = str_replace('rate=125', 'rate=6.25', self::NET0);
        $this->goOver();
        $this->assertSame('6.25', $this->rate());

        $this->collect();
        $this->collect();
        $this->assertSame('6.25', $this->rate());
        $this->assertNull($this->server->refresh()->throttled_mbps);
        $this->assertSame(2, $this->server->tasks()->count());
    }

    public function test_a_server_that_is_not_faster_is_left_alone()
    {
        $this->server->forceFill(['port_speed_mbps' => 100])->save();
        $this->goOver();

        $this->assertNull($this->server->throttled_mbps);
        $this->assertSame(0, $this->server->tasks()->count());
        $this->assertNull(UsageViolation::query()->sole()->acted_at);
    }

    public function test_an_exempt_server_keeps_its_speed_and_exempting_one_gives_it_back()
    {
        $this->server->forceFill(['usage_exempt' => true])->save();
        $this->goOver();
        $this->assertSame(0, $this->server->tasks()->count());

        $this->server->forceFill(['usage_exempt' => false])->save();
        $this->collect();
        $this->assertSame(100, $this->server->refresh()->throttled_mbps);

        $this->server->forceFill(['usage_exempt' => true])->save();
        $this->collect();
        $this->assertNull($this->server->refresh()->throttled_mbps);
        $this->assertSame('125', $this->rate());
    }

    public function test_a_busy_server_is_slowed_down_at_the_next_collection()
    {
        $this->collect();
        $task = app(TaskRunner::class)->start($this->server, TaskType::Reboot, dispatch: false);
        $this->collect(1001 * 1000 ** 3);
        $this->assertNull($this->server->refresh()->throttled_mbps);

        $task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->collect();
        $this->assertSame(100, $this->server->refresh()->throttled_mbps);
    }

    public function test_a_failed_change_is_tried_again_after_an_hour()
    {
        $this->goOver();
        $this->server->tasks()->sole()->forceFill(['status' => TaskStatus::Failed, 'finished_at' => now()])->save();
        $this->server->forceFill(['throttled_mbps' => null])->save();

        $this->collect();
        $this->assertSame(1, $this->server->tasks()->count());

        $this->travel(60)->minutes();
        $this->collect();
        $this->assertSame(2, $this->server->tasks()->count());
        $this->assertSame(100, $this->server->refresh()->throttled_mbps);
    }

    public function test_a_suspended_server_gets_its_speed_back_and_stays_suspended()
    {
        $this->goOver();
        $this->server->forceFill(['status' => ServerStatus::Suspended, 'suspension_reason' => 'Unpaid'])->save();
        $this->travelTo(Carbon::parse('2026-11-01 00:01:00'));
        $this->collect();

        $this->server->refresh();
        $this->assertNull($this->server->throttled_mbps);
        $this->assertSame(ServerStatus::Suspended, $this->server->status);
        $this->assertSame('Unpaid', $this->server->suspension_reason);
    }

    public function test_every_write_of_the_network_cards_keeps_the_lower_speed()
    {
        $address = $this->ipv4Pool->addresses()->firstOrFail();
        $address->forceFill(['server_id' => $this->server->id, 'is_primary' => true])->save();
        $this->server->forceFill(['throttled_mbps' => 100])->save();

        $this->assertStringContainsString(',rate=12.5', (new NetworkConfig)->interfaces($this->server)['net0']);

        // An upgrade while it is slow: the faster port waits until the quota renews.
        $this->server->forceFill(['port_speed_mbps' => 2000])->save();
        $this->assertStringContainsString(',rate=12.5', (new NetworkConfig)->interfaces($this->server)['net0']);

        // A port slower than the limit is never made faster.
        $this->server->forceFill(['port_speed_mbps' => 10])->save();
        $this->assertStringContainsString(',rate=1.25', (new NetworkConfig)->interfaces($this->server)['net0']);
    }

    public function test_the_server_page_shows_the_lower_speed()
    {
        $this->goOver();

        $this->actingAs(User::factory()->withTwoFactor()->create())->get(route('admin.servers.show', $this->server))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('server.throttled_mbps', 100)->where('server.port_speed_mbps', 1000));
    }

    public function test_a_quota_raised_before_the_speed_is_lowered_counts(): void
    {
        $this->collect();
        $raised = false;
        Server::retrieved(function (Server $server) use (&$raised): void {
            if (! $raised && $server->is($this->server)) {
                $raised = true;
                Server::query()->whereKey($server->id)->toBase()->update(['traffic_bytes' => 2 * 1000 ** 4]);
            }
        });
        $this->collect(1001 * 1000 ** 3);

        $this->assertTrue($raised);
        $this->assertNull($this->server->refresh()->throttled_mbps);
        $this->assertSame(0, $this->server->tasks()->count());
    }
}
