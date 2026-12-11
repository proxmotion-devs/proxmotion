<?php

namespace Tests\Feature\Provisioning;

use App\Domain\Firewall\FirewallRule;
use App\Domain\Firewall\ServerFirewalls;
use App\Domain\Servers\ServerPasswords;
use App\Domain\Servers\ServerPower;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\ServerFirewallRule;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Requests made with a server read before another request changed its state:
 * the state is checked again under the server's lock (TaskRunner), and
 * nothing of a refused request is written.
 */
class StaleServerTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private User $admin;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        (new FakeProxmoxCluster)->addVm(100, 'web1.example.com')->install();
        $this->admin = User::factory()->create();
        $this->server = Server::factory()->for($this->node)->create([
            'vmid' => 100,
            'status' => ServerStatus::Active,
            'os_template_id' => $this->osTemplate->id,
            'root_password' => 'the-old-password',
        ]);
    }

    /**
     * The server as the request read it (active), after another request changed it to $status.
     */
    private function staleAfter(ServerStatus $status): Server
    {
        $stale = Server::query()->findOrFail($this->server->id);
        Server::query()->whereKey($this->server->id)->update(['status' => $status->value]);

        return $stale;
    }

    private function assertRefused(Closure $request): void
    {
        try {
            $request();
            $this->fail('The request was not refused.');
        } catch (ProvisioningException) {
            // Refused under the lock.
        }

        $this->assertSame(0, Task::query()->count());
    }

    public function test_power_actions_need_a_server_still_active()
    {
        $stale = $this->staleAfter(ServerStatus::Suspended);

        $this->assertRefused(fn () => app(ServerPower::class)->request($stale, PowerAction::Start, $this->admin, null));
    }

    public function test_password_resets_need_a_server_still_active()
    {
        $stale = $this->staleAfter(ServerStatus::Terminating);

        $this->assertRefused(fn () => app(ServerPasswords::class)->requestReset($stale, $this->admin, null));
    }

    public function test_a_reinstall_writes_nothing_for_a_server_no_longer_active()
    {
        $stale = $this->staleAfter(ServerStatus::Suspended);

        $this->assertRefused(fn () => app(ServerReinstaller::class)->request($stale, $this->osTemplate, [], $this->admin, null));

        $this->server->refresh();
        $this->assertSame('the-old-password', $this->server->root_password, 'The password of the refused reinstall is not stored.');
        $this->assertSame(ServerStatus::Suspended, $this->server->status);
    }

    public function test_a_firewall_change_writes_no_rules_for_a_server_being_terminated()
    {
        $stale = $this->staleAfter(ServerStatus::Terminating);
        $rule = FirewallRule::fromArray(['action' => 'accept', 'protocol' => 'tcp', 'port' => '443']);

        $this->assertRefused(fn () => app(ServerFirewalls::class)->change($stale, 'drop', [$rule], $this->admin, null));

        $this->assertSame(0, ServerFirewallRule::query()->count());
        $this->assertNotSame('drop', $this->server->refresh()->firewall_policy);
    }

    public function test_a_firewall_change_is_stored_once_the_task_is_queued()
    {
        $rule = FirewallRule::fromArray(['action' => 'accept', 'protocol' => 'tcp', 'port' => '443']);

        app(ServerFirewalls::class)->change($this->server, 'drop', [$rule], $this->admin, null);

        $this->assertSame('drop', $this->server->refresh()->firewall_policy);
        $this->assertSame(['443'], ServerFirewallRule::query()->pluck('port')->all());
    }
}
