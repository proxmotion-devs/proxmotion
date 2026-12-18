<?php

namespace Tests\Feature\Servers;

use App\Domain\Apps\AppGuest;
use App\Domain\Servers\HostnameChanger;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\GuestScriptEvent;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\GuestScript;
use App\Models\GuestScriptLog;
use App\Models\OperatingSystem;
use App\Models\OsTemplate;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\ResourceChange;
use App\Provisioning\ResourceChanger;
use App\Provisioning\ServerCreator;
use App\Provisioning\ServerSpec;
use App\Provisioning\TaskRunner;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\GuestAgentResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Guest scripts per OS template (docs/adr/0010): defaults, overrides,
 * Windows, the critical password script and the admin scripts page.
 */
class GuestScriptsTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function override(GuestScriptEvent $event, string $content, ?OsTemplate $template = null): void
    {
        $script = new GuestScript;
        $script->forceFill(['os_template_id' => ($template ?? $this->osTemplate)->id, 'event' => $event, 'content' => $content])->save();
    }

    private function grow(int $diskMib = 61440, int $ipv4 = 1): Task
    {
        $spec = new ServerSpec(cpuCores: 2, memoryMib: 4096, diskMib: $diskMib, ipv4Count: $ipv4, ipv6Count: 0, portSpeedMbps: 1000);

        return app(ResourceChanger::class)->request($this->server, new ResourceChange($spec, $this->package), $this->admin, null)->refresh();
    }

    private function step(Task $task, string $key): ?array
    {
        return collect($task->steps)->firstWhere('key', $key);
    }

    /**
     * @return list<list<string>>
     */
    private function commands(): array
    {
        return array_column($this->proxmox->guestCommands, 'command');
    }

    public function test_a_grown_disk_is_grown_inside_the_guest_with_the_default_script()
    {
        $task = $this->grow();
        $vmid = $this->server->vmid;

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(file_get_contents(resource_path('guest/linux/disk.sh')), $this->proxmox->guestFiles[$vmid]['/usr/local/sbin/proxmotion-disk']);
        $this->assertSame(61440, json_decode($this->proxmox->guestFiles[$vmid]['/etc/proxmotion/disk.json'], true)['disk_mib']);
        $this->assertStringContainsString("disk_mib=61440\n", $this->proxmox->guestFiles[$vmid]['/etc/proxmotion/disk.vars']);
        $this->assertContains(['sh', '/usr/local/sbin/proxmotion-disk'], $this->commands());
        $this->assertNotNull($step = $this->step($task, 'guest_disk'), 'The disk step did not run.');
        $this->assertNull($step['message']);

        // qemu-ga leaves the files writable by everyone: written where only root
        // can go and moved into place, so the script running as root is a new file.
        $written = collect($this->proxmox->guestWrites)->where('vmid', $vmid)->pluck('file')->unique()->values()->all();
        $this->assertSame(['/etc/proxmotion/.incoming/disk.json', '/etc/proxmotion/.incoming/disk.vars', '/etc/proxmotion/.incoming/script'], array_values(array_filter($written, fn (string $file) => str_contains($file, 'disk') || str_ends_with($file, '/script'))));
        $this->assertSame([], array_filter(array_keys($this->proxmox->guestFiles[$vmid]), fn (string $path) => str_contains($path, '/.incoming/')));
    }

    public function test_a_disk_only_upgrade_of_a_server_without_additional_addresses_leaves_them_alone()
    {
        $task = $this->grow();

        $this->assertNull($this->step($task, 'guest_addresses'), 'Nothing to configure, so no step and no waiting for the agent.');
        $this->assertNotContains(['sh', '/usr/local/sbin/proxmotion-addresses'], $this->commands());
        $this->assertContains(['sh', '/usr/local/sbin/proxmotion-disk'], $this->commands());
    }

    public function test_the_disk_script_only_runs_when_the_disk_grew()
    {
        $task = $this->grow(diskMib: 40960, ipv4: 2);

        $this->assertNull($this->step($task, 'guest_disk'));
        $this->assertNotContains(['sh', '/usr/local/sbin/proxmotion-disk'], $this->commands());
    }

    public function test_the_step_shows_as_running_while_the_script_runs()
    {
        $seen = null;
        $this->proxmox->execHandler = function (array $command) use (&$seen) {
            if ($command === ['sh', '/usr/local/sbin/proxmotion-disk']) {
                $seen = collect(Task::query()->latest('id')->first()->steps)->firstWhere('key', 'guest_disk')['status'] ?? null;
            }

            return [0, '', ''];
        };

        $task = $this->grow();

        $this->assertSame('running', $seen);
        $this->assertSame('done', $this->step($task, 'guest_disk')['status']);
    }

    public function test_without_an_agent_the_disk_step_says_what_to_do()
    {
        $this->proxmox->agentDown[$this->server->vmid] = true;

        $task = $this->grow();

        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertStringStartsWith('The guest agent did not answer: grow the file system', $this->step($task, 'guest_disk')['message']);
    }

    public function test_a_failing_disk_script_is_noted()
    {
        $this->proxmox->execHandler = fn (array $command) => $command === ['sh', '/usr/local/sbin/proxmotion-disk']
            ? [4, '', "Unsupported root file system zfs: grow it by hand.\n"]
            : [0, '', ''];

        $task = $this->grow();

        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame('The file system could not be grown inside the server: Unsupported root file system zfs: grow it by hand.', $this->step($task, 'guest_disk')['message']);
    }

    public function test_the_templates_own_script_replaces_the_default()
    {
        $this->override(GuestScriptEvent::AddressesChanged, "#!/bin/sh\necho custom\n");

        $this->grow(diskMib: 40960, ipv4: 2);

        $this->assertSame("#!/bin/sh\necho custom\n", $this->proxmox->guestFiles[$this->server->vmid]['/usr/local/sbin/proxmotion-addresses']);
    }

    public function test_a_link_a_user_made_in_place_of_the_windows_folder_is_removed_first()
    {
        $this->osTemplate->forceFill(['distribution' => 'windows'])->save();
        // A junction to a folder the user controls, made before the panel's first script.
        // Only the first query finds it: the panel removes it and makes a folder.
        $found = false;
        $this->proxmox->execHandler = function (array $command) use (&$found): array {
            if ($command === ['fsutil', 'reparsepoint', 'query', 'C:\ProgramData\Proxmotion'] && ! $found) {
                $found = true;

                return [0, "Reparse Tag Value : 0xa0000003\nTag value: Microsoft\nTag value: Name Surrogate\nTag value: Mount Point\n", ''];
            }

            return [0, '', ''];
        };

        $this->grow(ipv4: 2);

        $commands = $this->commands();
        $rmdir = array_search(['cmd.exe', '/c', 'rmdir', 'C:\ProgramData\Proxmotion'], $commands, true);
        $this->assertIsInt($rmdir, 'The link is removed (rmdir never deletes what a junction points to).');
        $this->assertLessThan(array_search(['cmd.exe', '/c', 'mkdir', 'C:\ProgramData\Proxmotion'], $commands, true), $rmdir);
    }

    public function test_a_link_swapped_in_while_the_windows_folder_is_locked_is_refused()
    {
        // The first query finds a folder; the one after the lock finds a link.
        $queries = 0;
        $this->proxmox->execHandler = function (array $command) use (&$queries): array {
            if ($command === ['fsutil', 'reparsepoint', 'query', 'C:\ProgramData\Proxmotion'] && ++$queries > 1) {
                return [0, "Reparse Tag Value : 0xa0000003\n", ''];
            }

            return [0, '', ''];
        };
        $agent = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->guestAgent($this->server->node->name);
        $before = count($this->proxmox->guestFiles[$this->server->vmid] ?? []);

        try {
            AppGuest::lockWindowsDirectory($agent, $this->server->vmid, 'C:\ProgramData\Proxmotion');
            $this->fail('A link found after the lock is refused.');
        } catch (GuestAgentException $exception) {
            $this->assertStringContainsString('was replaced by a link', $exception->getMessage());
        }

        $this->assertSame(2, $queries);
        $this->assertCount($before, $this->proxmox->guestFiles[$this->server->vmid] ?? [], 'Nothing is written.');
    }

    public function test_windows_templates_run_powershell_with_json_inputs()
    {
        $this->osTemplate->forceFill(['distribution' => 'windows'])->save();

        $this->grow(ipv4: 2);
        $files = $this->proxmox->guestFiles[$this->server->vmid];

        $this->assertSame(file_get_contents(resource_path('guest/windows/disk.ps1')), $files['C:\\ProgramData\\Proxmotion\\disk.ps1']);
        $this->assertSame(file_get_contents(resource_path('guest/windows/addresses.ps1')), $files['C:\\ProgramData\\Proxmotion\\addresses.ps1']);
        $this->assertCount(1, json_decode($files['C:\\ProgramData\\Proxmotion\\addresses.json'], true)['addresses']);
        $this->assertArrayNotHasKey('/etc/proxmotion/addresses.vars', $files);
        $this->assertContains(['cmd.exe', '/c', 'mkdir', 'C:\\ProgramData\\Proxmotion'], $this->commands(), 'cmd starts faster than PowerShell.');
        $this->assertContains(['icacls', 'C:\\ProgramData\\Proxmotion', ...AppGuest::WINDOWS_ACL], $this->commands(), 'Only SYSTEM and Administrators reach the scripts.');
        $commands = $this->commands();
        $owner = array_search(['icacls', 'C:\\ProgramData\\Proxmotion', '/setowner', '*S-1-5-18', '/T', '/C', '/L', '/Q'], $commands, true);
        $reset = array_search(['icacls', 'C:\\ProgramData\\Proxmotion', '/reset', '/T', '/C', '/L', '/Q'], $commands, true);
        $this->assertIsInt($owner, 'SYSTEM owns the folder and what is in it, so no user keeps the right to change an ACL.');
        $this->assertIsInt($reset, 'Explicit entries a user added are dropped; /grant:r would keep them.');
        $this->assertLessThan($reset, $owner);
        $this->assertLessThan(array_search(['icacls', 'C:\\ProgramData\\Proxmotion', ...AppGuest::WINDOWS_ACL], $commands, true), $reset);
        $this->assertNotContains(['cmd.exe', '/c', 'rmdir', 'C:\\ProgramData\\Proxmotion'], $commands, 'A real folder is kept.');
        $this->assertContains(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', 'C:\\ProgramData\\Proxmotion\\disk.ps1'],
            $this->commands(),
        );
    }

    public function test_freebsd_templates_run_their_own_default_scripts()
    {
        $version = OperatingSystem::query()->create(['name' => 'Storage appliance', 'kernel_family' => 'freebsd'])->versions()->create(['version' => '14.3']);
        $this->osTemplate->update(['operating_system_version_id' => $version->id]);

        $task = $this->grow(ipv4: 2);
        $files = $this->proxmox->guestFiles[$this->server->vmid];

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('linux', $this->osTemplate->refresh()->platform->value, 'Root and sh scripts, like Linux.');
        $this->assertSame(file_get_contents(resource_path('guest/freebsd/disk.sh')), $files['/usr/local/sbin/proxmotion-disk']);
        $this->assertSame(file_get_contents(resource_path('guest/freebsd/addresses.sh')), $files['/usr/local/sbin/proxmotion-addresses']);
        $this->assertStringContainsString("disk_mib=61440\n", $files['/etc/proxmotion/disk.vars']);
        $this->assertContains(['sh', '/usr/local/sbin/proxmotion-disk'], $this->commands());

        // FreeBSD's agent takes small writes only: the scripts go in pieces.
        $writes = collect($this->proxmox->guestWrites)->where('vmid', $this->server->vmid);
        $this->assertGreaterThan(GuestAgentResource::FREEBSD_WRITE_BYTES, strlen($files['/usr/local/sbin/proxmotion-addresses']));
        $this->assertLessThanOrEqual(GuestAgentResource::FREEBSD_WRITE_BYTES, $writes->max('bytes'));
        $this->assertSame([], array_filter(array_keys($files), fn (string $path) => str_ends_with($path, '.part')));

        $rename = app(HostnameChanger::class)->request($this->server->refresh(), 'storage.example.com', false, $this->admin, '127.0.0.1')->refresh();
        $this->assertSame(TaskStatus::Succeeded, $rename->status, (string) $rename->error);
        $this->assertSame(
            file_get_contents(resource_path('guest/freebsd/hostname.sh')),
            $this->proxmox->guestFiles[$this->server->vmid]['/usr/local/sbin/proxmotion-hostname'],
        );

        $this->actingAs($this->admin)
            ->get(route('admin.os-templates.scripts', $this->osTemplate))
            ->assertInertia(fn (Assert $page) => $page
                ->where('template.kernel_family', 'freebsd')
                ->where('scripts.1.default_family', 'freebsd')
                ->where('scripts.4.default_family', 'freebsd')
                ->where('scripts.5.default_family', 'linux')
                ->where('scripts.1.default', file_get_contents(resource_path('guest/freebsd/addresses.sh')))
                ->where('scripts.2.default', file_get_contents(resource_path('guest/freebsd/disk.sh')))
                ->where('scripts.4.default', file_get_contents(resource_path('guest/freebsd/hostname.sh'))));
    }

    public function test_a_script_runs_again_when_the_guest_restarts_while_it_runs()
    {
        $this->osTemplate->forceFill(['distribution' => 'windows'])->save();
        $vmid = $this->server->vmid;
        $script = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', 'C:\\ProgramData\\Proxmotion\\addresses.ps1'];
        $runs = 0;
        // First run: Windows restarts during its setup, so the agent goes away.
        $this->proxmox->execHandler = function (array $command) use ($script, $vmid, &$runs) {
            if ($command === $script && ++$runs === 1) {
                $this->proxmox->agentDown[$vmid] = true;
            }

            return [0, '', ''];
        };
        Sleep::fake();
        Sleep::whenFakingSleep(fn () => $this->proxmox->agentDown[$vmid] = false);

        $task = $this->grow(diskMib: 40960, ipv4: 2);

        $this->assertSame(2, $runs);
        $this->assertNull($this->step($task, 'guest_addresses')['message']);
    }

    public function test_a_guest_that_stays_away_leaves_a_note()
    {
        $vmid = $this->server->vmid;
        $this->proxmox->execHandler = function (array $command) use ($vmid) {
            if ($command === ['sh', '/usr/local/sbin/proxmotion-addresses']) {
                $this->proxmox->agentDown[$vmid] = true;
            }

            return [0, '', ''];
        };
        Sleep::fake(syncWithCarbon: true);

        $task = $this->grow(diskMib: 40960, ipv4: 2);

        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertStringStartsWith('The additional addresses could not be configured inside the server:', $this->step($task, 'guest_addresses')['message']);
    }

    public function test_the_post_install_script_runs_after_creation_only_when_the_template_has_one()
    {
        $this->assertSame([], $this->proxmox->guestCommands, 'Nothing to run for the server of setUp.');

        $this->override(GuestScriptEvent::Provisioned, "#!/bin/sh\napt-get install -y htop\n");
        $server = app(ServerCreator::class)->create($this->order(['hostname' => 'web2.example.com']))->refresh();
        $files = $this->proxmox->guestFiles[$server->vmid];

        $this->assertSame("#!/bin/sh\napt-get install -y htop\n", $files['/usr/local/sbin/proxmotion-provisioned']);
        $inputs = json_decode($files['/etc/proxmotion/provisioned.json'], true);
        $this->assertSame('web2.example.com', $inputs['hostname']);
        $this->assertSame('create', $inputs['reason']);
        $this->assertStringContainsString("reason=create\n", $files['/etc/proxmotion/provisioned.vars']);
        $this->assertCount(1, $inputs['addresses'], 'All addresses, the primary one included.');
        $this->assertNotNull($step = $this->step($server->tasks()->sole(), 'guest_provisioned'), 'The script step did not run.');
        $this->assertNull($step['message']);
    }

    public function test_the_post_install_script_is_told_about_a_reinstall_and_a_trial_run()
    {
        $this->override(GuestScriptEvent::Provisioned, "#!/bin/sh\necho hi\n");
        $reason = fn () => json_decode($this->proxmox->guestFiles[$this->server->vmid]['/etc/proxmotion/provisioned.json'], true)['reason'];

        $task = app(ServerReinstaller::class)->request($this->server, $this->osTemplate, [], $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('reinstall', $reason());

        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'provisioned']), ['server' => $this->server->uuid])
            ->assertSessionHasNoErrors();

        $this->assertSame('trial', $reason());
    }

    public function test_a_password_script_gets_the_password_on_standard_input()
    {
        $this->override(GuestScriptEvent::PasswordReset, "#!/bin/sh\nread -r password\necho \"root:\$password\" | chpasswd\n");

        $task = app(TaskRunner::class)->start($this->server, TaskType::ResetPassword, $this->admin, secret: 'chosen-password-123')->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $run = collect($this->proxmox->guestCommands)->firstWhere('command', ['sh', '/usr/local/sbin/proxmotion-password']);
        $this->assertSame("chosen-password-123\n", $run['input']);
        $this->assertSame([], $this->proxmox->guestPasswords, 'The agent did not set it itself.');
        $this->assertSame('root', json_decode($this->proxmox->guestFiles[$this->server->vmid]['/etc/proxmotion/password.json'], true)['username']);

        foreach ($this->proxmox->guestFiles[$this->server->vmid] as $content) {
            $this->assertStringNotContainsString('chosen-password-123', $content, 'The password is never written to a file.');
        }

        $this->assertSame('chosen-password-123', $this->server->refresh()->root_password);
    }

    public function test_a_failing_password_script_fails_the_reset()
    {
        $this->override(GuestScriptEvent::PasswordReset, "#!/bin/sh\nexit 1\n");
        $before = $this->server->root_password;
        $this->proxmox->execHandler = fn (array $command) => $command === ['sh', '/usr/local/sbin/proxmotion-password']
            ? [1, '', "chpasswd: user not found\n"]
            : [0, '', ''];

        $task = app(TaskRunner::class)->start($this->server, TaskType::ResetPassword, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The password reset script failed: chpasswd: user not found', $task->error);
        $this->assertSame($before, $this->server->refresh()->root_password, 'No new password is stored or shown.');
    }

    public function test_a_password_script_failure_redacts_the_password_before_saving_task_errors(): void
    {
        $secret = 'a-chosen-test-password';
        $this->override(GuestScriptEvent::PasswordReset, "#!/bin/sh\nexit 1\n");
        $this->proxmox->execHandler = fn (array $command) => $command === ['sh', '/usr/local/sbin/proxmotion-password']
            ? [1, '', "chpasswd: {$secret} rejected\n"]
            : [0, '', ''];

        $task = app(TaskRunner::class)->start($this->server, TaskType::ResetPassword, $this->admin, secret: $secret)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The password reset script failed: chpasswd: [redacted] rejected', $task->error);
        $this->assertStringNotContainsString($secret, json_encode($task->steps, JSON_THROW_ON_ERROR));
    }

    public function test_windows_passwords_are_set_for_the_administrator()
    {
        $this->osTemplate->forceFill(['distribution' => 'windows'])->save();

        app(TaskRunner::class)->start($this->server, TaskType::ResetPassword, $this->admin, secret: 'chosen-password-123');

        $this->assertSame(['Administrator' => 'chosen-password-123'], $this->proxmox->guestPasswords[$this->server->vmid]);
    }

    public function test_the_scripts_page_shows_defaults_and_overrides()
    {
        $this->override(GuestScriptEvent::Provisioned, 'echo hi');

        $this->actingAs($this->admin)
            ->get(route('admin.os-templates.scripts', $this->osTemplate))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/os-templates/Scripts')
                ->where('template.platform', 'linux')
                ->has('scripts', 6)
                ->where('scripts.0.event', 'provisioned')
                ->where('scripts.0.content', 'echo hi')
                ->where('scripts.0.default', null)
                ->where('scripts.0.inputs', ['server', 'hostname', 'mac', 'reason', 'addresses'])
                ->where('scripts.0.timeout_seconds', 300)
                ->where('scripts.3.timeout_seconds', 60)
                ->where('scripts.1.default', file_get_contents(resource_path('guest/linux/addresses.sh')))
                ->where('scripts.2.inputs', ['server', 'hostname', 'mac', 'disk_mib'])
                ->where('scripts.3.can_be_tried', false)
                ->where('scripts.3.critical', true)
                ->where('scripts.5.event', 'ssh_keys_changed')
                ->where('scripts.5.default', file_get_contents(resource_path('guest/linux/ssh-keys.sh')))
                ->where('scripts.5.inputs', ['server', 'hostname', 'mac', 'username', 'ssh_keys', 'removed_ssh_keys'])
                ->where('scripts.5.critical', true)
                ->where('servers', [['value' => $this->server->uuid, 'label' => $this->server->hostname, 'hostname' => $this->server->hostname, 'test' => false]]));
    }

    public function test_saving_writes_a_draft_that_operations_do_not_run_until_it_is_published()
    {
        $this->actingAs($this->admin)
            ->put(route('admin.os-templates.scripts.update', [$this->osTemplate, 'disk_resized']), ['script' => "#!/bin/sh\r\necho one\r\n"])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)
            ->put(route('admin.os-templates.scripts.update', [$this->osTemplate, 'disk_resized']), ['script' => "#!/bin/sh\necho two\n"]);

        $script = GuestScript::query()->sole();
        $this->assertNull($script->content);
        $this->assertSame("#!/bin/sh\necho two\n", $script->draft_content);
        $drafts = AuditLog::query()->where('action', 'guest_script.draft_saved')->orderBy('id')->get();
        $this->assertSame([null, "#!/bin/sh\necho one\n"], $drafts->pluck('properties.before')->all(), 'Line endings are normalised.');

        $this->grow();
        $this->assertSame(file_get_contents(resource_path('guest/linux/disk.sh')), $this->proxmox->guestFiles[$this->server->vmid]['/usr/local/sbin/proxmotion-disk'], 'The default still runs.');

        $this->actingAs($this->admin)->post(route('admin.os-templates.scripts.publish', [$this->osTemplate, 'disk_resized']))->assertRedirect();

        $script->refresh();
        $this->assertSame("#!/bin/sh\necho two\n", $script->content);
        $this->assertNull($script->draft_content);
        $published = AuditLog::query()->where('action', 'guest_script.updated')->sole();
        $this->assertNull($published->properties['before']);
        $this->assertSame("#!/bin/sh\necho two\n", $published->properties['after']);
    }

    public function test_resetting_keeps_the_draft_and_discarding_keeps_the_published_script()
    {
        $this->override(GuestScriptEvent::DiskResized, "echo live\n");
        GuestScript::query()->sole()->forceFill(['draft_content' => "echo draft\n"])->save();

        $this->actingAs($this->admin)->delete(route('admin.os-templates.scripts.destroy', [$this->osTemplate, 'disk_resized']));

        $script = GuestScript::query()->sole();
        $this->assertNull($script->content);
        $this->assertSame("echo draft\n", $script->draft_content);
        $this->assertSame("echo live\n", AuditLog::query()->where('action', 'guest_script.reset')->sole()->properties['before']);

        $this->actingAs($this->admin)->delete(route('admin.os-templates.scripts.discard', [$this->osTemplate, 'disk_resized']));

        $this->assertSame(0, GuestScript::query()->count(), 'Nothing is left of the row.');
        $this->assertSame("echo draft\n", AuditLog::query()->where('action', 'guest_script.draft_discarded')->sole()->properties['before']);

        $this->override(GuestScriptEvent::DiskResized, "echo live\n");
        GuestScript::query()->sole()->forceFill(['draft_content' => "echo draft\n"])->save();
        $this->actingAs($this->admin)->delete(route('admin.os-templates.scripts.discard', [$this->osTemplate, 'disk_resized']));

        $this->assertSame("echo live\n", GuestScript::query()->sole()->content);
        $this->assertNull(GuestScript::query()->sole()->draft_content);
    }

    public function test_publishing_without_a_draft_changes_nothing()
    {
        $this->override(GuestScriptEvent::DiskResized, "echo live\n");

        $this->actingAs($this->admin)->post(route('admin.os-templates.scripts.publish', [$this->osTemplate, 'disk_resized']));

        $this->assertSame("echo live\n", GuestScript::query()->sole()->content);
        $this->assertSame(0, AuditLog::query()->where('action', 'guest_script.updated')->count());
    }

    public function test_a_draft_is_tried_at_its_own_path_with_a_trace_and_its_output_is_logged()
    {
        $this->override(GuestScriptEvent::DiskResized, "echo live\n");
        GuestScript::query()->sole()->forceFill(['draft_content' => "#!/bin/sh\nset -e\necho growing\nfalse\n"])->save();
        // Runs an administrator can stop start with their marker (env PROXMOTION_SCRIPT_RUN=…).
        $this->proxmox->execHandler = fn (array $command) => array_slice($command, -3) === ['sh', '-x', '/usr/local/sbin/proxmotion-disk-draft']
            ? [1, "growing\n", "+ set -e\n+ echo growing\n+ false\n"]
            : [0, '', ''];

        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']), ['server' => $this->server->uuid, 'draft' => true, 'trace' => true, 'confirm_hostname' => strtoupper($this->server->hostname)])
            ->assertSessionHasNoErrors();

        $files = $this->proxmox->guestFiles[$this->server->vmid];
        $this->assertSame("#!/bin/sh\nset -e\necho growing\nfalse\n", $files['/usr/local/sbin/proxmotion-disk-draft']);
        $this->assertArrayNotHasKey('/usr/local/sbin/proxmotion-disk', $files, 'The published script is left alone.');
        $task = $this->server->tasks()->where('type', TaskType::GuestScript)->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The file system could not be grown inside the server: exit code 1', $task->error, 'Trace lines are no reason.');

        $log = GuestScriptLog::query()->sole();
        $this->assertSame('draft', $log->source);
        $this->assertTrue($log->trace);
        $this->assertSame('failed', $log->status);
        $this->assertSame(1, $log->exit_code);
        $this->assertSame("growing\n", $log->stdout);
        $this->assertSame($this->server->disk_mib, $log->inputs['disk_mib']);
        $this->assertTrue(AuditLog::query()->where('action', 'guest_script.run')->sole()->properties['draft']);

        $this->actingAs($this->admin)
            ->get(route('admin.os-templates.scripts', $this->osTemplate))
            ->assertInertia(fn (Assert $page) => $page
                ->where('scripts.2.draft', "#!/bin/sh\nset -e\necho growing\nfalse\n")
                ->where('canTrace', true)
                ->has('logs.disk_resized', 1)
                ->where('logs.disk_resized.0.uuid', $log->uuid)
                ->where('logs.disk_resized.0.kind', 'trial')
                ->where('logs.disk_resized.0.status', 'failed')
                ->missing('logs.disk_resized.0.stdout'));

        $this->actingAs($this->admin)
            ->getJson(route('admin.guest-script-logs.show', $log))
            ->assertOk()
            ->assertJsonPath('stdout', "growing\n")
            ->assertJsonPath('stderr', "+ set -e\n+ echo growing\n+ false\n")
            ->assertJsonPath('script', "#!/bin/sh\nset -e\necho growing\nfalse\n")
            ->assertJsonPath('inputs.hostname', $this->server->hostname)
            ->assertJsonPath('server', $this->server->hostname);
    }

    public function test_a_draft_runs_elsewhere_than_on_a_test_server_only_with_the_hostname_typed_again()
    {
        $this->override(GuestScriptEvent::DiskResized, "echo live\n");
        GuestScript::query()->sole()->forceFill(['draft_content' => "echo draft\n"])->save();
        $route = route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']);

        $this->actingAs($this->admin)
            ->post($route, ['server' => $this->server->uuid, 'draft' => true])
            ->assertSessionHasErrors(['confirm_hostname' => 'Type the hostname of the server to confirm.']);
        $this->actingAs($this->admin)
            ->post($route, ['server' => $this->server->uuid, 'draft' => true, 'confirm_hostname' => 'other.example.com'])
            ->assertSessionHasErrors('confirm_hostname');
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::GuestScript)->count());

        // The published script, and any script on a test server, runs at once.
        $this->actingAs($this->admin)
            ->post($route, ['server' => $this->server->uuid])
            ->assertSessionHasNoErrors();
        $this->server->forceFill(['is_test' => true])->save();
        $this->actingAs($this->admin)
            ->post($route, ['server' => $this->server->uuid, 'draft' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $this->server->tasks()->where('type', TaskType::GuestScript)->count());
    }

    public function test_the_page_lists_test_servers_first()
    {
        $this->server->forceFill(['hostname' => 'zz.example.com', 'is_test' => true])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.os-templates.scripts', $this->osTemplate))
            ->assertInertia(fn (Assert $page) => $page
                ->where('servers.0.value', $this->server->uuid)
                ->where('servers.0.label', 'zz.example.com (test server)')
                ->where('servers.0.hostname', 'zz.example.com')
                ->where('servers.0.test', true));
    }

    public function test_a_draft_trial_needs_a_draft()
    {
        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']), ['server' => $this->server->uuid, 'draft' => true]);

        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::GuestScript)->count());
    }

    public function test_runs_during_operations_are_logged_and_password_output_is_never_kept()
    {
        $this->proxmox->execHandler = fn (array $command) => match ($command) {
            ['sh', '/usr/local/sbin/proxmotion-disk'] => [0, "resized\n", ''],
            ['sh', '/usr/local/sbin/proxmotion-password'] => [0, "password is chosen-password-123\n", ''],
            default => [0, '', ''],
        };
        $this->override(GuestScriptEvent::PasswordReset, "#!/bin/sh\nread -r password\n");

        $this->grow();
        app(TaskRunner::class)->start($this->server, TaskType::ResetPassword, $this->admin, secret: 'chosen-password-123');

        $disk = GuestScriptLog::query()->where('event', 'disk_resized')->sole();
        $this->assertSame(['default', 'succeeded', "resized\n"], [$disk->source, $disk->status, $disk->stdout]);
        $password = GuestScriptLog::query()->where('event', 'password_reset')->sole();
        $this->assertSame(['published', 'succeeded', 0], [$password->source, $password->status, $password->exit_code]);
        $this->assertNull($password->stdout);
        $this->assertStringNotContainsString('chosen-password-123', json_encode($password->getAttributes()) ?: '');
    }

    public function test_a_run_without_an_agent_is_logged_with_the_reason()
    {
        $this->proxmox->agentDown[$this->server->vmid] = true;

        $this->grow();

        $log = GuestScriptLog::query()->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringStartsWith('The guest agent did not answer', (string) $log->message);
    }

    public function test_scripts_are_validated()
    {
        $this->actingAs($this->admin)
            ->put(route('admin.os-templates.scripts.update', [$this->osTemplate, 'disk_resized']), ['script' => str_repeat('x', 46081)])
            ->assertSessionHasErrors('script');
        $this->actingAs($this->admin)
            ->put(route('admin.os-templates.scripts.update', [$this->osTemplate, 'disk_resized']), ['script' => ''])
            ->assertSessionHasErrors('script');
        $this->actingAs($this->admin)
            ->put(route('admin.os-templates.scripts.update', [$this->osTemplate, 'unknown']), ['script' => 'x'])
            ->assertNotFound();
    }

    public function test_admins_try_a_script_on_a_server_of_the_template()
    {
        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']), ['server' => $this->server->uuid])
            ->assertSessionHasNoErrors();

        $task = $this->server->tasks()->where('type', TaskType::GuestScript)->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $marker = 'PROXMOTION_SCRIPT_RUN='.GuestScriptLog::query()->latest('id')->firstOrFail()->id;
        $this->assertContains(['env', $marker, 'sh', '/usr/local/sbin/proxmotion-disk'], $this->commands(), 'A run an administrator can stop carries its marker.');
        $this->assertSame('disk_resized', AuditLog::query()->where('action', 'guest_script.run')->sole()->properties['event']);
    }

    public function test_guest_script_trial_rechecks_status_under_the_task_lock(): void
    {
        $id = $this->server->id;
        Server::retrieved(function (Server $loaded) use ($id): void {
            if ($loaded->id === $id && $loaded->status === ServerStatus::Active) {
                Server::query()->whereKey($id)->update(['status' => ServerStatus::Suspended]);
            }
        });

        $this->actingAs($this->admin)->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']), ['server' => $this->server->uuid])->assertRedirect();

        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::GuestScript)->count());
    }

    public function test_a_failing_trial_fails_its_task()
    {
        $this->proxmox->execHandler = fn (array $command) => array_slice($command, -2) === ['sh', '/usr/local/sbin/proxmotion-disk']
            ? [3, '', "growpart is not installed.\n"]
            : [0, '', ''];

        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'disk_resized']), ['server' => $this->server->uuid]);

        $task = $this->server->tasks()->where('type', TaskType::GuestScript)->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('The file system could not be grown inside the server: growpart is not installed.', $task->error);
    }

    public function test_trials_are_limited_to_servers_of_the_template_and_never_the_password_script()
    {
        $other = OsTemplate::factory()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$other, 'disk_resized']), ['server' => $this->server->uuid])
            ->assertSessionHasErrors('server');
        $this->actingAs($this->admin)
            ->post(route('admin.os-templates.scripts.run', [$this->osTemplate, 'password_reset']), ['server' => $this->server->uuid])
            ->assertNotFound();

        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::GuestScript)->count());
    }
}
