<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Task;
use Tests\Unit\PublicKeyTest;

/**
 * What the billing module does with a server: suspend, unsuspend,
 * terminate, power, reinstall, root password and rDNS.
 */
class ServerOperationsTest extends ApiTestCase
{
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->provisionedServer();
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/servers/{$this->server->uuid}{$suffix}";
    }

    private function vm(): array
    {
        return $this->proxmox->vms[$this->server->vmid];
    }

    private function auditedWithToken(string $action): AuditLog
    {
        $log = AuditLog::query()->where('action', $action)->sole();
        $this->assertSame($this->token->id, $log->api_token_id);
        $this->assertNull($log->user_id);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertTrue($log->subject?->is($this->server));

        return $log;
    }

    public function test_a_server_is_suspended_with_a_reason_and_unsuspended()
    {
        $this->api('POST', $this->url('/suspend'), ['reason' => 'Overdue invoice #1234'])
            ->assertAccepted()
            ->assertJsonPath('data.type', 'suspend')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.server.status', 'suspended');

        $this->server->refresh();
        $this->assertSame(ServerStatus::Suspended, $this->server->status);
        $this->assertSame('Overdue invoice #1234', $this->server->suspension_reason);
        $this->assertSame('stopped', $this->vm()['status']);
        $this->auditedWithToken('server.suspended');

        $this->api('POST', $this->url('/unsuspend'))->assertAccepted()->assertJsonPath('data.server.status', 'active');
        $this->server->refresh();
        $this->assertSame(ServerStatus::Active, $this->server->status);
        $this->assertNull($this->server->suspension_reason);
        $this->assertSame('running', $this->vm()['status']);
        $this->auditedWithToken('server.unsuspended');
    }

    public function test_actions_that_do_not_fit_the_status_are_conflicts()
    {
        $this->api('POST', $this->url('/unsuspend'))
            ->assertConflict()
            ->assertExactJson(['message' => 'This action is not possible while the server is active.']);

        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();

        foreach (['/suspend', '/power', '/reinstall', '/password', '/console'] as $suffix) {
            $this->api('POST', $this->url($suffix), ['action' => 'start', 'os_template' => $this->osTemplate->uuid])->assertConflict();
        }

        $this->assertSame(1, $this->server->tasks()->count(), 'Only the create task.');
    }

    public function test_a_second_operation_while_a_task_runs_is_a_conflict()
    {
        $running = new Task;
        $running->forceFill(['server_id' => $this->server->id, 'type' => TaskType::Reboot, 'status' => TaskStatus::Running, 'steps' => []])->save();

        $this->api('POST', $this->url('/power'), ['action' => 'stop'])
            ->assertConflict()
            ->assertExactJson(['message' => 'Another task is still running for this server.']);
        $this->api('POST', $this->url('/suspend'))->assertConflict();
        $this->assertSame('running', $this->vm()['status']);
    }

    public function test_a_server_is_terminated()
    {
        $this->api('DELETE', $this->url())
            ->assertAccepted()
            ->assertJsonPath('data.type', 'terminate')
            ->assertJsonPath('data.server.status', 'terminated');

        $this->assertSame(ServerStatus::Terminated, $this->server->refresh()->status);
        $this->assertArrayNotHasKey($this->server->vmid, $this->proxmox->vms);
        $this->assertSame(0, $this->server->ipAddresses()->count());
        $this->auditedWithToken('server.terminated');

        $this->api('DELETE', $this->url())->assertConflict();
    }

    public function test_power_actions()
    {
        $this->api('POST', $this->url('/power'), ['action' => 'stop'])->assertAccepted()->assertJsonPath('data.type', 'stop');
        $this->assertSame('stopped', $this->vm()['status']);

        $this->api('POST', $this->url('/power'), ['action' => 'start'])->assertAccepted();
        $this->assertSame('running', $this->vm()['status']);

        $this->api('POST', $this->url('/power'), ['action' => 'hibernate'])->assertUnprocessable()->assertJsonValidationErrors(['action']);

        $this->assertSame(['stop', 'start'], AuditLog::query()->where('action', 'server.power')->orderBy('id')->get()->map(fn (AuditLog $log) => $log->properties['action'] ?? null)->all());
        $this->assertSame($this->token->id, Task::query()->where('type', TaskType::Stop)->sole()->api_token_id);
    }

    public function test_a_server_is_reinstalled()
    {
        $this->api('POST', $this->url('/reinstall'), [
            'os_template' => $this->osTemplate->uuid,
            'ssh_keys' => [PublicKeyTest::ED25519],
        ])->assertAccepted()->assertJsonPath('data.type', 'reinstall')->assertJsonPath('data.status', 'succeeded');

        $this->server->refresh();
        $this->assertSame(ServerStatus::Active, $this->server->status);
        $this->assertTrue($this->server->root_password_unrevealed, 'The new password can be fetched once.');
        $this->auditedWithToken('server.reinstall');
    }

    public function test_a_reinstall_keeps_an_ssh_key_sent_several_times_once()
    {
        $key = PublicKeyTest::ED25519;
        $this->api('POST', $this->url('/reinstall'), [
            'os_template' => $this->osTemplate->uuid,
            'ssh_keys' => [$key, $key, $key],
        ])->assertAccepted();

        $lines = array_values(array_filter(explode("\n", (string) $this->server->refresh()->ssh_keys)));
        $this->assertCount(1, $lines);
    }

    public function test_reinstalling_needs_an_os_template_of_the_servers_cluster()
    {
        $this->api('POST', $this->url('/reinstall'), ['os_template' => 'unknown'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['os_template']);

        $this->api('POST', $this->url('/reinstall'), ['os_template' => $this->osTemplate->uuid, 'ssh_keys' => ['not a key']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ssh_keys.0']);
    }

    public function test_the_root_password_is_handed_out_once()
    {
        $this->api('GET', $this->url('/password'))
            ->assertOk()
            ->assertExactJson(['data' => ['root_password' => 'a-very-long-password']]);

        $this->api('GET', $this->url('/password'))
            ->assertGone()
            ->assertExactJson(['message' => 'The root password has already been fetched. Reset it to get a new one.']);

        $this->assertFalse($this->server->refresh()->root_password_unrevealed);
        $log = $this->auditedWithToken('server.password_fetched');
        $this->assertStringNotContainsString('a-very-long-password', (string) json_encode($log->properties));
    }

    public function test_a_keyed_reset_rolls_back_when_its_audit_fails_and_replays_after_success(): void
    {
        $failAudit = true;
        AuditLog::creating(function (AuditLog $log) use (&$failAudit): void {
            if ($failAudit && $log->action === 'server.password_reset') {
                throw new \RuntimeException('Audit temporarily unavailable.');
            }
        });

        $reset = fn () => $this->api('POST', $this->url('/password'), headers: ['Idempotency-Key' => 'reset-once']);
        $reset()->assertServerError();
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::ResetPassword)->count());
        $this->assertSame('a-very-long-password', $this->server->refresh()->root_password);

        $failAudit = false;
        $accepted = $reset()->assertAccepted();
        $reset()->assertAccepted()->assertHeader('Idempotent-Replayed', 'true')->assertExactJson($accepted->json());
        $this->assertSame(1, $this->server->tasks()->where('type', TaskType::ResetPassword)->count());
    }

    public function test_a_password_reveal_leaves_the_current_password_available_if_the_audit_fails(): void
    {
        $failAudit = true;
        AuditLog::creating(function (AuditLog $log) use (&$failAudit): void {
            if ($failAudit && $log->action === 'server.password_fetched') {
                throw new \RuntimeException('Audit temporarily unavailable.');
            }
        });

        $this->api('GET', $this->url('/password'))->assertServerError();
        $this->assertTrue($this->server->refresh()->root_password_unrevealed);
        $failAudit = false;
        $this->api('GET', $this->url('/password'))->assertOk()->assertJsonPath('data.root_password', 'a-very-long-password');
        $this->api('GET', $this->url('/password'))->assertGone();
    }

    public function test_a_reset_password_can_be_fetched_once_more()
    {
        $this->api('GET', $this->url('/password'))->assertOk();

        $this->api('POST', $this->url('/password'))->assertAccepted()->assertJsonPath('data.type', 'reset_password');
        $password = $this->server->refresh()->root_password;
        $this->assertNotSame('a-very-long-password', $password);
        $this->assertSame($password, $this->proxmox->guestPasswords[$this->server->vmid]['root']);

        $this->api('GET', $this->url('/password'))->assertOk()->assertJsonPath('data.root_password', $password)->assertHeader('Cache-Control', 'no-store, private');
        $this->api('GET', $this->url('/password'))->assertGone();
    }

    public function test_the_root_password_can_be_set_to_one_chosen_in_the_billing_system()
    {
        $this->api('GET', $this->url('/password'))->assertOk();

        $this->api('POST', $this->url('/password'), ['root_password' => 'Chosen-by-the-customer-1'])
            ->assertAccepted()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertDontSee('Chosen-by-the-customer-1');

        $this->assertSame('Chosen-by-the-customer-1', $this->proxmox->guestPasswords[$this->server->vmid]['root']);
        $this->server->refresh();
        $this->assertSame('Chosen-by-the-customer-1', $this->server->root_password);
        $this->assertFalse($this->server->root_password_unrevealed, 'The billing system already knows it.');
        $this->api('GET', $this->url('/password'))->assertGone();

        $task = Task::query()->where('type', TaskType::ResetPassword)->sole();
        $this->assertNull($task->secret, 'The chosen password was kept on the task.');
        $this->assertStringNotContainsString('Chosen-by-the-customer-1', (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->assertTrue(AuditLog::query()->where('action', 'server.password_reset')->sole()->properties['chosen'] ?? false);
    }

    public function test_a_chosen_password_is_dropped_when_the_agent_does_not_answer()
    {
        $this->proxmox->agentDown[$this->server->vmid] = true;

        $this->api('POST', $this->url('/password'), ['root_password' => 'Chosen-by-the-customer-1'])
            ->assertAccepted()
            ->assertJsonPath('data.status', 'failed');

        $this->assertNull(Task::query()->where('type', TaskType::ResetPassword)->sole()->secret);
        $this->assertSame('a-very-long-password', $this->server->refresh()->root_password);
    }

    public function test_a_chosen_password_must_be_long_enough()
    {
        $this->api('POST', $this->url('/password'), ['root_password' => 'short'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['root_password']);

        $this->assertSame(1, $this->server->tasks()->count());
    }

    public function test_a_chosen_password_may_hold_no_control_characters()
    {
        foreach (["Chosen-by-the-customer\n1", "Chosen-by-the-customer\x001", "Chosen-\u{202E}by-the-customer"] as $password) {
            $this->api('POST', $this->url('/password'), ['root_password' => $password])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['root_password']);
        }

        $this->assertSame(1, $this->server->tasks()->count());
    }

    public function test_reverse_dns_of_the_servers_own_address_can_be_set_and_removed()
    {
        $address = $this->server->ipAddresses()->firstOrFail();

        $this->api('POST', $this->url('/rdns'), ['address' => $address->address, 'hostname' => 'Mail.Example.com.'])
            ->assertOk()
            ->assertExactJson(['data' => ['address' => $address->address, 'ptr' => 'mail.example.com']]);
        $this->assertSame('mail.example.com', $address->refresh()->ptr);
        $this->auditedWithToken('rdns.updated');

        $this->api('POST', $this->url('/rdns'), ['address' => $address->address, 'hostname' => null])
            ->assertOk()
            ->assertJsonPath('data.ptr', null);
    }

    public function test_reverse_dns_of_another_servers_address_is_refused()
    {
        $other = $this->provisionedServer('whmcs-other');
        $foreign = $other->ipAddresses()->firstOrFail();

        $this->api('POST', $this->url('/rdns'), ['address' => $foreign->address, 'hostname' => 'evil.example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address']);

        $this->assertNull($foreign->refresh()->ptr);
    }
}
