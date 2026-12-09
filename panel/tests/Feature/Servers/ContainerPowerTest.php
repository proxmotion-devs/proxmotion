<?php

namespace Tests\Feature\Servers;

use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Pipelines\PowerPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Suspending an LXC container shuts it down, and is done only once Proxmox
 * reports it stopped: the shutdown task can end a moment before that.
 */
class ContainerPowerTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    /** Status reads that still say running after the shutdown task ended. */
    private int $lag = 0;

    private bool $running = true;

    private int $statusReads = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake(syncWithCarbon: true);
        $node = Node::factory()->for(Cluster::factory())->create(['name' => 'pve1']);
        $this->server = Server::factory()->for($node)->status(ServerStatus::Active)->create(['guest_type' => GuestType::Lxc, 'vmid' => 170]);
        $upid = 'UPID:pve1:0001A2B3:0C4D5E6F:6512ABCD:vzshutdown:170:proxmotion@pve!panel:';

        Http::preventStrayRequests()->fake(function (Request $request) use ($upid) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/tasks')) {
                return Http::response(['data' => []]);
            }

            if (str_contains($path, '/tasks/') && str_ends_with($path, '/status')) {
                return Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]);
            }

            if (str_ends_with($path, '/lxc/170/status/current')) {
                $this->statusReads++;

                if (! $this->running && $this->lag > 0) {
                    $this->lag--;

                    return Http::response(['data' => ['status' => 'running']]);
                }

                return Http::response(['data' => ['status' => $this->running ? 'running' : 'stopped']]);
            }

            if (str_ends_with($path, '/lxc/170/status/shutdown') && $request->method() === 'POST') {
                $this->running = false;

                return Http::response(['data' => $upid]);
            }

            $this->fail('Unexpected Proxmox request: '.$request->method().' '.$path);
        });
    }

    private function suspendTask(): Task
    {
        $task = new Task;
        $task->forceFill(['server_id' => $this->server->id, 'type' => TaskType::Suspend, 'status' => TaskStatus::Running, 'steps' => []])->save();

        return $task;
    }

    public function test_a_suspension_waits_until_proxmox_reports_the_container_stopped()
    {
        $this->lag = 3;

        app(PowerPipeline::class)->suspend($this->suspendTask());

        $this->assertSame(ServerStatus::Suspended, $this->server->refresh()->status);
        $this->assertSame(5, $this->statusReads, 'One read before the shutdown, then until it says stopped.');
        $this->assertSame(0, $this->lag);
    }

    public function test_a_container_that_keeps_running_fails_the_suspension()
    {
        $this->lag = 1000;

        try {
            app(PowerPipeline::class)->suspend($this->suspendTask());
            $this->fail('The suspension did not fail.');
        } catch (ProvisioningException $e) {
            $this->assertSame('The server was still running :seconds seconds after it was stopped.', $e->getMessage());
        }

        $this->assertSame(ServerStatus::Active, $this->server->refresh()->status);
    }
}
