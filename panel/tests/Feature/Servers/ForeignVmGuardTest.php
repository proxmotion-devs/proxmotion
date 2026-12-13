<?php

namespace Tests\Feature\Servers;

use App\Domain\Servers\ServerReinstaller;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Pipelines\CreateServerPipeline;
use App\Provisioning\ServerCreator;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * A VM whose notes name another of the panel's servers is never deleted in
 * this server's name: not by a reinstall, a rebuild or a termination.
 */
class ForeignVmGuardTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function giveTheVmToAnotherServer(): string
    {
        $other = (string) Str::uuid();
        $this->proxmox->vms[$this->server->vmid]['config']['description'] = "Managed by Proxmotion. Server {$other}";

        return $other;
    }

    public function test_a_reinstall_does_not_delete_a_vm_of_another_server()
    {
        $this->assertSame(ServerStatus::Active, $this->server->status);
        $this->giveTheVmToAnotherServer();

        $task = app(ServerReinstaller::class)->request($this->server, $this->osTemplate, [], $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('was not created by Proxmotion for this server', (string) $task->error);
        $this->assertArrayHasKey($this->server->vmid, $this->proxmox->vms);
        // Not even stopped: the VM is someone else's.
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_a_termination_does_not_delete_a_vm_of_another_server()
    {
        $this->giveTheVmToAnotherServer();

        $task = app(TaskRunner::class)->start($this->server, TaskType::Terminate, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertArrayHasKey($this->server->vmid, $this->proxmox->vms);
        $this->assertNotSame(ServerStatus::Terminated, $this->server->refresh()->status);
    }

    public function test_notes_naming_this_server_or_no_server_belong_to_it()
    {
        $uuid = $this->server->uuid;

        $this->assertFalse(CreateServerPipeline::belongsToAnotherServer(null, $this->server));
        $this->assertFalse(CreateServerPipeline::belongsToAnotherServer(['description' => 'web server of a customer'], $this->server));
        $this->assertFalse(CreateServerPipeline::belongsToAnotherServer(['description' => "Managed by Proxmotion. Server {$uuid}"], $this->server));
        $this->assertFalse(CreateServerPipeline::belongsToAnotherServer(['description' => 'Managed by Proxmotion. Server '.strtoupper($uuid)], $this->server));
        $this->assertTrue(CreateServerPipeline::belongsToAnotherServer(['description' => 'Managed by Proxmotion. Server '.Str::uuid()], $this->server));
    }
}
