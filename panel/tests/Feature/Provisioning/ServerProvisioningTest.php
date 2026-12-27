<?php

namespace Tests\Feature\Provisioning;

use App\Domain\Servers\ServerReinstaller;
use App\Domain\Settings\PanelSettings;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Enums\TemplateCopyStatus;
use App\Enums\UsageAction;
use App\Enums\UsageKind;
use App\Models\AuditLog;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Models\UsageViolation;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\ServerCreator;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * End-to-end provisioning against an in-memory Proxmox. The queue runs
 * synchronously in tests, so the whole pipeline runs inside create().
 */
class ServerProvisioningTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
    }

    public function test_a_disconnected_card_of_the_template_does_not_reach_the_new_server()
    {
        $this->proxmox->vms[9000]['config']['net0'] = 'virtio=BC:24:11:00:00:01,bridge=vmbr0,link_down=1,mtu=1400';

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $this->assertSame(ServerStatus::Active, $server->status);
        $net0 = (string) $this->proxmox->vms[$server->vmid]['config']['net0'];
        $this->assertStringNotContainsString('link_down', $net0);
        $this->assertStringContainsString('mtu=1400', $net0, 'Other options of the template are kept.');
    }

    public function test_a_server_is_cloned_configured_resized_protected_and_started()
    {
        $server = app(ServerCreator::class)->create($this->order(['sshKeys' => 'ssh-ed25519 AAAAC3Nza test@example']));

        $server->refresh();
        $this->assertSame(ServerStatus::Active, $server->status);
        $this->assertNotNull($server->provisioned_at);
        $this->assertSame(100, $server->vmid);
        $this->assertSame($this->node->id, $server->node_id);
        $this->assertSame($this->storage->id, $server->storage_id);

        $vm = $this->proxmox->vms[100];
        $this->assertSame('proxmotion', $vm['pool']);
        $this->assertSame('running', $vm['status']);
        $this->assertSame('web1.example.com', $vm['config']['name']);
        $this->assertEquals(2, $vm['config']['cores']);
        $this->assertEquals(4096, $vm['config']['memory']);
        $this->assertSame('root', $vm['config']['ciuser']);
        $this->assertSame('a-very-long-password', $vm['config']['cipassword']);
        $this->assertSame(rawurlencode('ssh-ed25519 AAAAC3Nza test@example'), $vm['config']['sshkeys']);
        $this->assertSame('ip=203.0.113.2/29,gw=203.0.113.1', $vm['config']['ipconfig0']);
        $this->assertSame('192.0.2.53', $vm['config']['nameserver']);
        $this->assertStringContainsString('bridge=vmbr0,firewall=1,rate=125', $vm['config']['net0']);
        $this->assertStringContainsString('size=40960M', $vm['config']['scsi0']);
        $this->assertSame(['203.0.113.2'], self::withoutLinkLocal($vm['ipset']));
        $this->assertSame(['203.0.113.2', NetworkConfig::linkLocalAddress($server->mac_address)], $vm['ipset'], 'Also the link-local address of its MAC, which the nftables firewall does not allow by itself.');
        $this->assertEquals(1, $vm['firewall']['ipfilter']);

        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame(['clone', 'configure', 'resize', 'firewall', 'start', 'wait_agent', 'verify'], array_column($task->steps, 'key'));
    }

    public function test_a_template_disk_larger_than_ordered_is_kept_and_recorded()
    {
        // A 60 GiB template disk for a package of 40 GiB: Proxmox cannot shrink it.
        $this->proxmox->vms[9000]['config']['scsi0'] = 'local-lvm:base-9000-disk-0,discard=on,size=61440M';

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $this->assertSame(ServerStatus::Active, $server->status);
        $this->assertSame(61440, $server->disk_mib, 'The panel records the disk the server has, so no drift is reported.');
        $this->assertStringContainsString('size=61440M', $this->proxmox->vms[100]['config']['scsi0']);
        $resize = collect($server->tasks()->sole()->steps)->firstWhere('key', 'resize');
        $this->assertSame('done', $resize['status']);
        $this->assertSame("The template's disk (60 GiB) is larger than the 40 GiB ordered: the server keeps 60 GiB.", $resize['message']);
    }

    public function test_a_server_becomes_active_only_once_its_guest_agent_answers()
    {
        $this->proxmox->agentDown[100] = true;
        $statuses = [];
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(function () use (&$statuses) {
            $statuses[] = Server::query()->sole()->status;
            // The guest finishes its first boot after a while.
            $this->proxmox->agentDown[100] = count($statuses) < 3;
        });

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame([ServerStatus::Provisioning, ServerStatus::Provisioning, ServerStatus::Provisioning], $statuses);
        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $step = collect($server->tasks()->sole()->steps)->firstWhere('key', 'wait_agent');
        $this->assertSame('done', $step['status']);
        $this->assertNull($step['message']);
    }

    public function test_a_server_whose_agent_never_answers_is_active_with_a_note()
    {
        $this->proxmox->agentDown[100] = true;
        Sleep::fake(syncWithCarbon: true);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame('The guest agent did not answer within 10 minutes.', collect($task->steps)->firstWhere('key', 'wait_agent')['message']);
    }

    public function test_concurrent_orders_get_different_vmids_and_addresses()
    {
        $first = app(ServerCreator::class)->create($this->order(['hostname' => 'a.example.com']));
        $second = app(ServerCreator::class)->create($this->order(['hostname' => 'b.example.com']));

        $this->assertNotSame($first->vmid, $second->vmid);
        $this->assertNotEquals(
            $first->ipAddresses()->pluck('address')->all(),
            $second->ipAddresses()->pluck('address')->all(),
        );
    }

    public function test_a_node_ip_in_the_pool_is_never_assigned_even_if_unreserved()
    {
        // The node itself uses .2 — the first free address of the pool.
        $this->node->bridges()->where('name', 'vmbr0')->update(['cidr' => '203.0.113.2/29']);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(['203.0.113.3'], $server->ipAddresses()->pluck('address')->all());
    }

    public function test_creation_reuses_a_vmid_after_termination(): void
    {
        $old = Server::factory()->for($this->node)->status(ServerStatus::Terminated)->create(['vmid' => 100]);

        $new = app(ServerCreator::class)->create($this->order())->refresh();

        $this->assertSame(100, $new->vmid);
        $this->assertSame(ServerStatus::Active, $new->status);
        $this->assertNotSame($old->uuid, $new->uuid);
        $this->assertSame(100, $old->refresh()->vmid);
    }

    public function test_vmids_used_outside_the_panel_are_skipped()
    {
        $this->proxmox->addVm(100, 'existing-vm', pool: null);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(101, $server->vmid);
    }

    public function test_a_chosen_nodes_vmid_lookup_holds_the_location_lock(): void
    {
        $lock = Cache::lock("provisioning:location:{$this->location->id}", 30);
        $lookups = 0;

        $this->proxmox->onRequest = function (string $method, string $path) use ($lock, &$lookups): void {
            if ($method === 'GET' && $path === '/cluster/resources') {
                $lookups++;
                $this->assertFalse($lock->get());
            }
        };

        app(ServerCreator::class)->create($this->order(['node' => $this->node]));

        $this->assertGreaterThan(0, $lookups);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_a_vmid_held_by_a_template_copy_is_rechecked_before_reserving_resources(): void
    {
        $this->proxmox->onRequest = function (string $method, string $path): void {
            if ($method === 'GET' && $path === '/cluster/nextid' && ! TemplateCopy::query()->exists()) {
                TemplateCopy::query()->forceCreate([
                    'cluster_id' => $this->cluster->id,
                    'source_node_id' => $this->node->id,
                    'source_vmid' => 9000,
                    'target_node_id' => $this->node->id,
                    'target_storage' => $this->storage->name,
                    'vmid' => 100,
                    'status' => TemplateCopyStatus::Queued,
                ]);
            }
        };

        try {
            app(ServerCreator::class)->create($this->order());
            $this->fail('Expected the VMID reservation to be refused.');
        } catch (ProvisioningException $error) {
            $this->assertStringContainsString('same service id or VMID', $error->getMessage());
        }

        $this->assertDatabaseCount('template_copies', 1);
        $this->assertDatabaseCount('servers', 0);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertFalse(IpAddress::query()->whereNotNull('server_id')->exists());
        $this->assertSame([], $this->proxmox->writePaths());
    }

    public function test_a_chosen_address_that_stops_being_free_is_not_assigned(): void
    {
        $address = '203.0.113.2';
        $this->proxmox->onRequest = static function (string $method, string $path) use ($address): void {
            if ($method === 'GET' && $path === '/cluster/nextid') {
                IpAddress::query()->where('address', $address)->update(['is_reserved' => true]);
            }
        };

        try {
            app(ServerCreator::class)->create($this->order(['primaryIpv4' => $address]));
            $this->fail('Expected the address reservation to be refused.');
        } catch (ProvisioningException $error) {
            $this->assertSame('Some of the chosen IPv4 addresses are no longer free.', $error->getMessage());
        }

        $this->assertDatabaseHas('ip_addresses', ['address' => $address, 'is_reserved' => true, 'server_id' => null]);
        $this->assertDatabaseCount('servers', 0);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_a_proxmox_password_validation_error_is_safe_to_store_on_the_task(): void
    {
        $password = 'a-test-cloud-init-password';
        $this->proxmox->rejectCloudInitPassword = true;

        $task = app(ServerCreator::class)->create($this->order(['rootPassword' => $password]))->tasks()->sole();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('cipassword: Invalid value.', (string) $task->error);
        $this->assertStringNotContainsString($password, (string) $task->error);
        $this->assertStringNotContainsString($password, json_encode($task->steps, JSON_THROW_ON_ERROR));
    }

    public function test_a_task_recording_failure_rolls_back_the_server_and_its_addresses(): void
    {
        Task::created(static function (): never {
            throw new RuntimeException('Task recording failed.');
        });

        try {
            app(ServerCreator::class)->create($this->order());
            $this->fail('Expected task recording to fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('Task recording failed.', $error->getMessage());
        }

        $this->assertDatabaseCount('servers', 0);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertFalse(IpAddress::query()->whereNotNull('server_id')->exists());
        $this->assertSame([], $this->proxmox->writePaths());
    }

    public function test_vmids_can_start_at_a_configured_minimum()
    {
        config(['proxmotion.provisioning.min_vmid' => 5000]);
        $this->proxmox->addVm(5000, 'existing-vm', pool: null);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(5001, $server->vmid);
    }

    public function test_running_out_of_addresses_reserves_nothing()
    {
        IpAddress::query()->update(['is_reserved' => true]);

        try {
            app(ServerCreator::class)->create($this->order());
            $this->fail('Expected a provisioning exception.');
        } catch (ProvisioningException $e) {
            $this->assertStringContainsString('No free :version addresses', $e->getMessage());
        }

        $this->assertDatabaseCount('servers', 0);
        $this->assertSame([], $this->proxmox->writes);
    }

    public function test_a_failed_clone_marks_the_server_and_a_retry_continues()
    {
        $this->proxmox->failClone = 'clone failed: storage full';

        $server = app(ServerCreator::class)->create($this->order());

        $server->refresh();
        $this->assertSame(ServerStatus::Error, $server->status);
        $task = $server->tasks()->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('storage full', (string) $task->error);
        $this->assertCount(1, $server->ipAddresses, 'Addresses stay reserved for the retry.');

        // Proxmox did create the VM before failing; the retry must not clone again.
        $this->proxmox->failClone = null;
        app(TaskRunner::class)->start($server, TaskType::Create);

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $clones = array_filter($this->proxmox->writePaths(), fn ($write) => str_ends_with($write, '/clone'));
        $this->assertCount(1, $clones);
        $this->assertSame('VM already exists.', $server->tasks()->latest('id')->first()->steps[0]['message']);
    }

    public function test_a_clone_failed_on_the_storage_lock_is_started_again()
    {
        // Proxmox fails clones that waited too long for a busy storage's lock and leaves no VM.
        $this->proxmox->storageLockTimeouts = 2;
        Sleep::fake(syncWithCarbon: true);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $clones = array_filter($this->proxmox->writePaths(), fn ($write) => str_ends_with($write, '/clone'));
        $this->assertCount(3, $clones);
        $this->assertStringContainsString("Started again 2 time(s) after Proxmox's storage lock timed out.", (string) $server->tasks()->sole()->steps[0]['message']);
    }

    public function test_a_resize_failed_on_the_storage_lock_runs_again()
    {
        $this->proxmox->resizeLockTimeouts = 1;
        Sleep::fake(syncWithCarbon: true);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertStringContainsString('size='.$server->disk_mib.'M', (string) $this->proxmox->vms[$server->vmid]['config']['scsi0']);
    }

    public function test_a_clone_failing_on_the_storage_lock_again_and_again_fails_the_task()
    {
        $this->proxmox->storageLockTimeouts = 10;
        Sleep::fake(syncWithCarbon: true);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertStringContainsString("can't lock file '/var/lock/pve-manager/pve-storage-local-lvm' - got timeout", (string) $server->tasks()->sole()->error);
        $clones = array_filter($this->proxmox->writePaths(), fn ($write) => str_ends_with($write, '/clone'));
        $this->assertCount(6, $clones, 'Started once and again five times.');
    }

    public function test_rerunning_configuration_keeps_the_mac_address()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $mac = $this->proxmox->vms[$server->vmid]['config']['net0'];

        $server->forceFill(['status' => ServerStatus::Error])->save();
        app(TaskRunner::class)->start($server, TaskType::Create);

        $this->assertSame($mac, $this->proxmox->vms[$server->vmid]['config']['net0']);
    }

    public function test_the_mac_address_proxmox_generated_is_recorded()
    {
        $server = app(ServerCreator::class)->create($this->order());

        preg_match('/^virtio=([0-9A-F:]{17}),/i', $this->proxmox->vms[$server->vmid]['config']['net0'], $match);
        $this->assertNotEmpty($match);
        $this->assertSame(strtolower($match[1]), $server->refresh()->mac_address);
    }

    public function test_a_failed_save_of_the_server_still_ends_the_task_and_marks_the_server()
    {
        // E.g. a column the database does not have yet: every save carrying it fails.
        Server::saving(function (Server $server) {
            if ($server->isDirty('mac_address')) {
                throw new RuntimeException('no such column: mac_address');
            }
        });

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertNull($server->mac_address);
        $this->assertSame(TaskStatus::Failed, $server->tasks()->latest('id')->first()->status);
    }

    public function test_routed_ips_use_a_32_with_the_provider_mac()
    {
        $this->ipv4Pool->update(['network_model' => NetworkModel::Routed, 'gateway' => '198.51.100.254']);
        IpAddress::query()->update(['mac_address' => '02:00:00:aa:bb:cc']);

        $server = app(ServerCreator::class)->create($this->order(['networkModel' => NetworkModel::Routed]));

        $config = $this->proxmox->vms[$server->vmid]['config'];
        $this->assertSame('ip=203.0.113.2/32,gw=198.51.100.254', $config['ipconfig0']);
        $this->assertStringStartsWith('virtio=02:00:00:aa:bb:cc,', $config['net0']);
        $this->assertSame('02:00:00:aa:bb:cc', $server->refresh()->mac_address);
    }

    public function test_ipv6_addresses_are_allocated_from_the_pool()
    {
        $this->addIpv6Pool();
        $this->package->update(['ipv6_count' => 1]);

        $server = app(ServerCreator::class)->create($this->order());
        $second = app(ServerCreator::class)->create($this->order(['hostname' => 'web2.example.com']));

        $this->assertStringEndsWith(',ip6=2001:db8:100::2/64,gw6=2001:db8:100::1', $this->proxmox->vms[$server->vmid]['config']['ipconfig0']);
        $this->assertContains('2001:db8:100::3', $second->ipAddresses()->pluck('address')->all());
    }

    public function test_ipv6_is_skipped_when_the_location_has_no_ipv6_pool()
    {
        $this->package->update(['ipv6_count' => 1]);

        $server = app(ServerCreator::class)->create($this->order());

        $this->assertSame(['203.0.113.2'], $server->ipAddresses()->pluck('address')->all());
        $this->assertStringNotContainsString('ip6=', $this->proxmox->vms[$server->vmid]['config']['ipconfig0']);
    }

    public function test_an_ipv6_only_server_needs_an_ipv6_pool()
    {
        $this->package->update(['ipv4_count' => 0, 'ipv6_count' => 1]);

        try {
            app(ServerCreator::class)->create($this->order());
            $this->fail('An IPv6-only server was created without an IPv6 pool.');
        } catch (ProvisioningException $e) {
            $this->assertStringContainsString('IPv6', $e->translatedMessage());
        }

        $this->assertSame(0, Server::query()->count());
    }

    public function test_nat_is_not_supported_yet()
    {
        $this->expectException(ProvisioningException::class);

        app(ServerCreator::class)->create($this->order(['networkModel' => NetworkModel::Nat]));
    }

    public function test_suspend_and_unsuspend_stop_and_start_the_vm()
    {
        $server = app(ServerCreator::class)->create($this->order());

        app(TaskRunner::class)->start($server, TaskType::Suspend);
        $this->assertSame(ServerStatus::Suspended, $server->refresh()->status);
        $this->assertSame('stopped', $this->proxmox->vms[$server->vmid]['status']);

        app(TaskRunner::class)->start($server, TaskType::Unsuspend);
        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertSame('running', $this->proxmox->vms[$server->vmid]['status']);
        $this->assertSame(['start', 'wait_agent'], array_column($server->tasks()->latest('id')->first()->steps, 'key'));
        $this->assertNull($server->suspend_mode);
    }

    public function test_suspending_shuts_down_with_the_timeout_and_forces_it()
    {
        $server = app(ServerCreator::class)->create($this->order());
        PanelSettings::save(['shutdown_timeout_seconds' => 45]);

        app(TaskRunner::class)->start($server, TaskType::Suspend);

        $write = collect($this->proxmox->writes)->last(fn (array $write) => str_ends_with($write['path'], '/status/shutdown'));
        $this->assertEquals(['forceStop' => 1, 'timeout' => 45], array_intersect_key($write['data'], ['forceStop' => 0, 'timeout' => 0]));
        $this->assertSame(SuspendMode::Shutdown, $server->refresh()->suspend_mode);
    }

    public function test_suspending_can_pause_the_vm_and_unsuspending_resumes_it()
    {
        $server = app(ServerCreator::class)->create($this->order());
        PanelSettings::save(['suspend_mode' => 'pause']);

        app(TaskRunner::class)->start($server, TaskType::Suspend);

        $this->assertSame(ServerStatus::Suspended, $server->refresh()->status);
        $this->assertSame(SuspendMode::Pause, $server->suspend_mode);
        $this->assertSame('running', $this->proxmox->vms[$server->vmid]['status']);
        $this->assertTrue($this->proxmox->vms[$server->vmid]['paused']);
        $this->assertSame(['pause'], array_column($server->tasks()->latest('id')->first()->steps, 'key'));

        // The setting may change while it is suspended: its VM decides how it comes back.
        PanelSettings::save(['suspend_mode' => 'shutdown']);
        app(TaskRunner::class)->start($server, TaskType::Unsuspend);

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertNull($server->suspend_mode);
        $this->assertFalse($this->proxmox->vms[$server->vmid]['paused']);
        $this->assertContains('POST /nodes/pve1/qemu/'.$server->vmid.'/status/resume', $this->proxmox->writePaths());
        $this->assertNotContains('POST /nodes/pve1/qemu/'.$server->vmid.'/status/start', array_slice($this->proxmox->writePaths(), -5));
        $this->assertSame('resume', $server->tasks()->latest('id')->first()->steps[0]['key']);
    }

    public function test_a_stopped_vm_is_suspended_as_shut_down_even_when_pausing()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $this->proxmox->vms[$server->vmid]['status'] = 'stopped';
        PanelSettings::save(['suspend_mode' => 'pause']);

        app(TaskRunner::class)->start($server, TaskType::Suspend);

        $this->assertSame(SuspendMode::Shutdown, $server->refresh()->suspend_mode);
        $this->assertFalse($this->proxmox->vms[$server->vmid]['paused'] ?? false);
    }

    public function test_unsuspending_waits_a_few_minutes_for_the_guest_agent()
    {
        $server = app(ServerCreator::class)->create($this->order());
        app(TaskRunner::class)->start($server, TaskType::Suspend);
        $this->proxmox->agentDown[$server->vmid] = true;
        Sleep::fake(syncWithCarbon: true);

        app(TaskRunner::class)->start($server, TaskType::Unsuspend);

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertSame('The guest agent did not answer within 3 minutes.', collect($server->tasks()->latest('id')->first()->steps)->firstWhere('key', 'wait_agent')['message']);
    }

    public function test_terminating_deletes_the_vm_and_frees_the_addresses()
    {
        $server = app(ServerCreator::class)->create($this->order());

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $server->refresh();
        $this->assertSame(ServerStatus::Terminated, $server->status);
        $this->assertNull($server->root_password);
        $this->assertArrayNotHasKey($server->vmid, $this->proxmox->vms);
        $this->assertSame(0, $server->ipAddresses()->count());
        $this->assertSame(0, IpAddress::query()->whereNotNull('server_id')->count());
    }

    public function test_a_server_on_a_node_that_left_the_cluster_can_be_terminated()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $name = $server->node->name;
        $this->proxmox->nodes = ['other'];
        $this->proxmox->departedNodes = [$name];
        unset($this->proxmox->vms[$server->vmid]);

        // Not before the sync has noticed it: until then it may only be a wrong answer.
        app(TaskRunner::class)->start($server, TaskType::Terminate);
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);

        $server->node->forceFill(['status' => NodeStatus::Unknown])->save();
        app(TaskRunner::class)->start($server->refresh(), TaskType::Terminate, allowedFrom: ServerStatus::terminatable());

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertSame(0, $server->ipAddresses()->count());
        $this->assertStringContainsString("{$name} has left the cluster", (string) collect($server->tasks()->latest('id')->first()->steps)->firstWhere('key', 'destroy')['message']);
    }

    public function test_a_server_on_a_node_gone_for_good_can_be_deleted_from_the_panel_alone()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $name = $server->node->name;
        // Dead, but still in the cluster's list, with its VMID.
        $this->proxmox->nodes = [$name, 'other'];
        $this->proxmox->departedNodes = [$name];
        $gone = ['confirm_hostname' => $server->hostname, 'node_gone' => true];
        $this->actingAs(User::factory()->withTwoFactor()->create());

        // Not while the panel sees the node online.
        $this->delete(route('admin.servers.destroy', $server), $gone)->assertRedirect();
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertGreaterThan(0, $server->ipAddresses()->count());

        $server->node->forceFill(['status' => NodeStatus::Offline])->save();
        $this->get(route('admin.servers.show', $server))->assertInertia(fn ($page) => $page->where('server.node_lost', true));
        $this->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => $server->hostname])->assertRedirect();
        $this->assertSame(ServerStatus::Error, $server->refresh()->status, 'Only when the administrator said so.');

        // HA started it on another node: it is not gone.
        $this->proxmox->vms[$server->vmid]['node'] = 'other';
        $this->delete(route('admin.servers.destroy', $server), $gone)->assertRedirect();
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertGreaterThan(0, $server->ipAddresses()->count());
        $this->proxmox->vms[$server->vmid]['node'] = $name;

        $this->delete(route('admin.servers.destroy', $server), $gone)->assertRedirect();

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertSame(0, $server->ipAddresses()->count());
        $this->assertStringContainsString('gone for good', (string) collect($server->tasks()->latest('id')->first()->steps)->firstWhere('key', 'destroy')['message']);
        $this->assertTrue(AuditLog::query()->where('action', 'server.termination_requested')->where('properties->node_gone', true)->exists());
    }

    public function test_a_node_proxmox_still_lists_or_a_vmid_in_use_keeps_the_server()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $name = $server->node->name;
        $server->node->forceFill(['status' => NodeStatus::Unknown])->save();
        $this->proxmox->departedNodes = [$name];

        foreach ([[$name, 'other'], ['other']] as $nodes) {
            $this->proxmox->nodes = $nodes;
            app(TaskRunner::class)->start($server->refresh(), TaskType::Terminate, allowedFrom: ServerStatus::terminatable());

            $this->assertSame(ServerStatus::Error, $server->refresh()->status);
            $this->assertGreaterThan(0, $server->ipAddresses()->count());
        }

        $this->assertStringContainsString('VMID is still in use', (string) $server->tasks()->latest('id')->first()->error);
    }

    public function test_terminating_resolves_the_servers_open_violations()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $violation = new UsageViolation;
        $violation->forceFill([
            'server_id' => $server->id,
            'kind' => UsageKind::Traffic,
            'period_start' => '2026-10-01',
            'value' => 11.0 * 1000 ** 3,
            'threshold' => 10.0 * 1000 ** 3,
            'action' => UsageAction::Suspend,
            'acted_at' => now(),
        ])->save();

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertNotNull($violation->refresh()->resolved_at);
    }

    public function test_terminating_deletes_the_vm_again_after_a_failed_rbd_listing()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $this->proxmox->destroyListFailures = 2;
        Sleep::fake();

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status, (string) $server->tasks()->latest('id')->first()->error);
        $this->assertArrayNotHasKey($server->vmid, $this->proxmox->vms);
        Sleep::assertSleptTimes(2);
    }

    public function test_terminating_stops_after_three_failed_rbd_listings()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $this->proxmox->destroyListFailures = 3;
        Sleep::fake();

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertStringContainsString('rbd: listing images failed', (string) $server->tasks()->latest('id')->first()->error);
        $this->assertArrayHasKey($server->vmid, $this->proxmox->vms);
    }

    public function test_terminating_waits_until_a_vm_managed_by_proxmox_ha_is_off()
    {
        $server = app(ServerCreator::class)->create($this->order());
        // The stop only asks the HA manager; the VM is off a few status checks later (PVE 9.3.1).
        $this->proxmox->haStops[(int) $server->vmid] = 4;
        Sleep::fake();

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertArrayNotHasKey($server->vmid, $this->proxmox->vms);
        $this->assertSame([], $this->proxmox->destroyedRunning);
    }

    public function test_stopping_and_suspending_wait_until_a_vm_managed_by_proxmox_ha_is_off()
    {
        $server = app(ServerCreator::class)->create($this->order());
        Sleep::fake();

        $this->proxmox->haStops[(int) $server->vmid] = 4;
        $stop = app(TaskRunner::class)->start($server, TaskType::Stop)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $stop->status);
        $this->assertSame('stopped', $this->proxmox->vms[$server->vmid]['status']);

        $this->proxmox->vms[$server->vmid]['status'] = 'running';
        $this->proxmox->haStops[(int) $server->vmid] = 4;
        app(TaskRunner::class)->start($server->refresh(), TaskType::Suspend);

        $this->assertSame(ServerStatus::Suspended, $server->refresh()->status);
        $this->assertSame('stopped', $this->proxmox->vms[$server->vmid]['status']);
    }

    public function test_a_stop_fails_when_proxmox_ha_never_stops_the_vm()
    {
        $server = app(ServerCreator::class)->create($this->order());
        Sleep::fake(syncWithCarbon: true);
        $this->proxmox->haStops[(int) $server->vmid] = 1000;

        $task = app(TaskRunner::class)->start($server, TaskType::Stop)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('running', $this->proxmox->vms[$server->vmid]['status']);
    }

    public function test_reinstalling_waits_until_a_vm_managed_by_proxmox_ha_is_off()
    {
        $server = app(ServerCreator::class)->create($this->order());
        Sleep::fake();
        $this->proxmox->haStops[(int) $server->vmid] = 4;

        app(ServerReinstaller::class)->request($server->refresh(), $server->osTemplate, [], User::factory()->create(), null);

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertSame([], $this->proxmox->destroyedRunning);
    }

    public function test_terminating_waits_for_running_proxmox_tasks_that_hold_the_vm_lock()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $shutdown = "UPID:pve1:00005678:00ABCDEF:6512ABCD:qmshutdown:{$server->vmid}:root@pam:";
        $this->proxmox->activeTasks[$server->vmid] = [$shutdown];
        $this->proxmox->polledTasks = [];

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertSame($shutdown, $this->proxmox->polledTasks[0]);
        $this->assertStringContainsString(':qmstop:', $this->proxmox->polledTasks[1]);
    }

    public function test_terminating_a_vm_with_a_lock_left_behind_says_how_to_lift_it()
    {
        $server = app(ServerCreator::class)->create($this->order());
        // A clone that was stopped leaves its lock; no task holds the VM any more.
        $this->proxmox->vms[$server->vmid]['config']['lock'] = 'clone';

        $task = app(TaskRunner::class)->start($server, TaskType::Terminate)->refresh();

        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertStringContainsString("qm unlock {$server->vmid} on node pve1", (string) $task->error);
        $this->assertArrayHasKey($server->vmid, $this->proxmox->vms);
        $this->assertNotSame(0, $server->ipAddresses()->count());

        // Unlocked on the node by root: the retry deletes it.
        unset($this->proxmox->vms[$server->vmid]['config']['lock']);
        app(TaskRunner::class)->start($server, TaskType::Terminate, allowedFrom: ServerStatus::terminatable());

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertArrayNotHasKey($server->vmid, $this->proxmox->vms);
    }

    public function test_an_open_console_does_not_hold_up_operations()
    {
        $server = app(ServerCreator::class)->create($this->order());
        $console = "UPID:pve1:00005678:00ABCDEF:6512ABCD:vncproxy:{$server->vmid}:root@pam:";
        $this->proxmox->activeTasks[$server->vmid] = [$console];
        $this->proxmox->polledTasks = [];

        app(TaskRunner::class)->start($server, TaskType::Terminate);

        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
        $this->assertNotContains($console, $this->proxmox->polledTasks);
    }

    public function test_only_one_task_runs_at_a_time()
    {
        $server = Server::factory()->for($this->node)->create();
        $server->tasks()->forceCreate(['type' => TaskType::Suspend, 'status' => TaskStatus::Running, 'steps' => []]);

        $this->expectException(ProvisioningException::class);

        app(TaskRunner::class)->start($server, TaskType::Terminate);
    }
}
