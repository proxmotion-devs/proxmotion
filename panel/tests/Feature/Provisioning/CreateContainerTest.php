<?php

namespace Tests\Feature\Provisioning;

use App\Domain\Infrastructure\FirewallChecker;
use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Jobs\RunServerTask;
use App\Models\ContainerArchive;
use App\Models\ContainerTemplate;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\TestCase;

class CreateContainerTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    public function test_admin_can_queue_and_provision_an_lxc_container_with_firewall_before_start(): void
    {
        Sleep::fake();
        $this->buildInfrastructure();
        $this->node->update(['lxc_provisioning_enabled' => true]);
        $source = $this->node->storages()->forceCreate([
            'name' => 'local',
            'type' => 'dir',
            'content' => ['vztmpl'],
            'is_available' => true,
        ]);
        Queue::fake([RunServerTask::class]);
        $archive = 'local:vztmpl/debian-13-standard.tar.zst';
        $replacement = 'local:vztmpl/debian-13-new.tar.zst';
        $expectedArchive = $archive;
        $volumes = [$archive, $replacement];
        $records = [];
        foreach ($volumes as $volume) {
            $records[] = ContainerArchive::query()->create(['storage_id' => $source->id, 'volume' => $volume, 'status' => ContainerArchive::AVAILABLE]);
        }
        $template = ContainerTemplate::query()->create([
            'name' => 'Debian 13',
            'operating_system_version_id' => $this->osTemplate->operating_system_version_id,
            'is_active' => true,
        ]);
        $template->archives()->attach($records[0]);
        $config = null;
        $running = false;
        $firewall = ['options' => [], 'rules' => [], 'sets' => []];
        $starts = 0;
        $destroyed = 0;
        // Status reads that still say running after a stop task ended.
        $stopLag = 0;
        $lagging = 0;
        $upid = 'UPID:pve1:0001A2B3:0C4D5E6F:6512ABCD:vzcreate:11000:proxmotion@pve!panel:';

        $stopAttempts = 0;
        // The first create fails on the storage lock before it changes anything, as many at once do.
        $lockFailures = 1;
        $creates = 0;
        Http::preventStrayRequests()->fake(function (Request $request) use ($upid, &$volumes, &$expectedArchive, &$config, &$firewall, &$starts, &$running, &$destroyed, &$stopLag, &$stopAttempts, &$lagging, &$lockFailures, &$creates) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/storage/local/content')) {
                return Http::response(['data' => array_map(fn (string $volume) => ['volid' => $volume], $volumes)]);
            }
            if (str_ends_with($path, '/cluster/resources')) {
                return Http::response(['data' => []]);
            }
            if (str_ends_with($path, '/cluster/nextid')) {
                return Http::response(['data' => 11000]);
            }
            // The container is created into the resource pool (docs/adr/0071).
            if ($path === '/api2/json/pools/proxmotion' && $request->method() === 'GET') {
                return Http::response(['data' => ['members' => $config === null ? [] : [['vmid' => 11000, 'type' => 'lxc']]]]);
            }
            if (str_ends_with($path, '/lxc') && $request->method() === 'POST') {
                $this->assertSame('1', (string) $request['unprivileged']);
                $this->assertSame('nesting=1', $request['features']);
                $this->assertSame('0', (string) $request['start']);
                $this->assertSame($expectedArchive, $request['ostemplate']);
                $this->assertSame('local-lvm:8', $request['rootfs']);
                $this->assertStringContainsString('ip=203.0.113.', (string) $request['net0']);
                $config = ['description' => $request['description'], 'net0' => $request['net0'], 'unprivileged' => 1];
                $creates++;

                return Http::response(['data' => $upid]);
            }
            if (str_ends_with($path, '/tasks')) {
                return Http::response(['data' => []]);
            }
            if (str_contains($path, '/tasks/') && str_ends_with($path, '/status')) {
                if ($lockFailures > 0 && str_contains(urldecode($path), ':vzcreate:')) {
                    $lockFailures--;
                    $config = null;

                    return Http::response(['data' => ['status' => 'stopped', 'exitstatus' => "can't lock file '/var/lock/pve-manager/pve-storage-local-lvm' - got timeout"]]);
                }

                return Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]);
            }
            if (str_ends_with($path, '/config')) {
                return $config === null ? Http::response(['errors' => ['config' => 'Configuration file does not exist']], 500) : Http::response(['data' => $config]);
            }
            if (str_ends_with($path, '/cluster/firewall/options')) {
                return Http::response(['data' => ['enable' => 1, 'ebtables' => 1]]);
            }
            if (str_ends_with($path, '/firewall/options')) {
                if ($request->method() === 'PUT') {
                    $firewall['options'] = [...$firewall['options'], ...$request->data()];
                }

                return Http::response(['data' => $firewall['options']]);
            }
            if (str_ends_with($path, '/firewall/rules')) {
                if ($request->method() === 'POST') {
                    array_unshift($firewall['rules'], $request->data());
                }

                return Http::response(['data' => $firewall['rules']]);
            }
            if (str_ends_with($path, '/firewall/aliases')) {
                return Http::response(['data' => []]);
            }
            if (str_ends_with($path, '/firewall/ipset')) {
                if ($request->method() === 'POST') {
                    $firewall['sets'][(string) $request['name']] = [];
                }

                return Http::response(['data' => array_map(fn (string $name) => ['name' => $name], array_keys($firewall['sets']))]);
            }
            if (preg_match('~/firewall/ipset/([^/]+)$~', $path, $parts) === 1) {
                $name = $parts[1];
                if ($request->method() === 'POST') {
                    $firewall['sets'][$name][] = ['cidr' => $request['cidr']];
                }

                return Http::response(['data' => $firewall['sets'][$name] ?? []]);
            }
            if (str_ends_with($path, '/status/current')) {
                if ($lagging > 0) {
                    $lagging--;

                    return Http::response(['data' => ['status' => 'running']]);
                }

                return Http::response(['data' => ['status' => $running ? 'running' : 'stopped']]);
            }
            if (str_ends_with($path, '/status/start')) {
                $this->assertSame(1, (int) ($firewall['options']['ipfilter'] ?? 0));
                $starts++;
                $running = true;

                return Http::response(['data' => $upid]);
            }
            if (str_ends_with($path, '/status/stop')) {
                if (++$stopAttempts === 1) {
                    throw new ConnectionException('cURL error 7: Failed to connect');
                }
                $running = false;
                $lagging = $stopLag;

                return Http::response(['data' => $upid]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($path, '/lxc/11000')) {
                $this->assertFalse($running);
                $config = null;
                $firewall = ['options' => [], 'rules' => [], 'sets' => []];
                $destroyed++;

                return Http::response(['data' => $upid]);
            }

            $this->fail('Unexpected Proxmox request: '.$path);
        });

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->getJson(route('admin.nodes.container-templates', $this->node))
            ->assertOk()
            ->assertExactJson([['value' => $template->uuid, 'label' => 'Debian 13']]);

        $order = [
            'location' => $this->location->uuid,
            'resource_mode' => 'custom',
            'placement' => 'node',
            'node' => $this->node->uuid,
            'storage' => 'local-lvm',
            'lxc_template' => $template->uuid,
            'network_model' => 'bridged',
            'hostname' => 'container.example.com',
            'cpu_cores' => 1,
            'memory_mib' => 512,
            'disk_gib' => 8,
            'ipv4_count' => 1,
            'ipv6_count' => 0,
        ];
        $template->update(['is_active' => false]);
        $this->post(route('admin.servers.store'), $order)->assertSessionHasErrors('lxc_template');
        $template->update(['is_active' => true]);
        $otherNode = $this->addNode('pve2');
        $otherNode->update(['lxc_provisioning_enabled' => true]);
        $this->getJson(route('admin.nodes.container-templates', $otherNode))->assertExactJson([]);
        $this->post(route('admin.servers.store'), [...$order, 'node' => $otherNode->uuid])->assertSessionHasErrors('lxc_template');
        $volumes = [$replacement];
        $this->post(route('admin.servers.store'), $order)->assertSessionHasErrors('lxc_template');
        $this->assertDatabaseCount('servers', 0);
        $this->assertDatabaseCount('tasks', 0);
        $volumes = [$archive, $replacement];
        $this->post(route('admin.servers.store'), $order)->assertSessionHasNoErrors()->assertRedirect();

        $server = Server::query()->sole();
        $this->assertSame(GuestType::Lxc, $server->guest_type);
        $this->assertNull($server->os_template_id);
        $this->assertSame(ServerStatus::Pending, $server->status);
        $this->assertNull($config);

        app()->call([new RunServerTask($server->tasks()->sole()), 'handle']);

        $this->assertSame(ServerStatus::Active, $server->refresh()->status, $server->tasks()->sole()->error ?? '');
        $this->assertTrue($running);
        $this->assertSame(2, $creates, 'A create that failed on the storage lock is sent again.');

        $details = route('admin.servers.show', $server);
        $this->get($details)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/servers/ShowContainer')
            ->where('server.archive', $archive)
            ->where('server.billing_system', null)
            ->where('containerTemplates.0.value', $template->uuid)
            ->missing('agent')
            ->missing('moveOptions')
            ->reloadOnly(['server', 'tasks', 'live'], fn (Assert $reload) => $reload
                ->where('live.power', 'running')
                ->missing('agent')));
        $this->getJson(route('admin.servers.stats', $server))
            ->assertExactJson(['stats' => null, 'disk' => null, 'history' => []]);
        $this->post(route('admin.servers.verify', $server))->assertForbidden();
        $this->get(route('admin.servers.ssh-keys.guest', $server))->assertForbidden();
        $this->assertSame(1, $server->tasks()->count());

        $oldPassword = $server->root_password;
        $addresses = $server->ipAddresses()->pluck('address')->all();
        $this->post(route('admin.servers.reinstall-container', $server), ['confirm_hostname' => 'wrong'])
            ->assertSessionHasErrors('confirm_hostname');
        $this->assertSame(0, $destroyed);
        $this->post(route('admin.servers.reinstall-container', $server), ['confirm_hostname' => $server->hostname])
            ->assertSessionHasNoErrors()->assertRedirect();
        $reinstall = $server->tasks()->latest('id')->firstOrFail();
        $this->assertSame($archive, $reinstall->input['lxc_archive']);
        // Older tasks pinned the target directly on the server.
        $reinstall->forceFill(['input' => ['lxc_reinstall' => $reinstall->input['lxc_reinstall']]])->save();
        // Proxmox still reports it running for a moment after the stop task.
        $stopLag = 2;
        app()->call([new RunServerTask($reinstall), 'handle']);
        if ($stopAttempts === 1) {
            $this->assertNotTrue($reinstall->refresh()->stageValue('stopping'));
            app()->call([new RunServerTask($reinstall), 'handle']);
        }
        $this->assertSame(2, $stopAttempts);
        $stopLag = 0;
        $this->assertSame(ServerStatus::Active, $server->refresh()->status, $reinstall->refresh()->error ?? '');
        $this->assertSame(1, $destroyed);
        $this->assertSame($addresses, $server->ipAddresses()->pluck('address')->all());
        $this->assertNotSame($oldPassword, $server->root_password);
        $this->assertNull($reinstall->secret);

        $template->archives()->sync([$records[1]->id]);
        $this->post(route('admin.servers.reinstall-container', $server), ['confirm_hostname' => $server->hostname, 'lxc_template' => $template->uuid])
            ->assertSessionHasNoErrors()->assertRedirect();
        $reinstall = $server->tasks()->latest('id')->firstOrFail();
        $this->assertSame($replacement, $reinstall->input['lxc_archive']);
        $template->archives()->sync([$records[0]->id]);
        $volumes = [$archive];
        app()->call([new RunServerTask($reinstall), 'handle']);
        $this->assertSame(ServerStatus::Error, $server->refresh()->status);
        $this->assertTrue($running);
        $this->assertSame(1, $destroyed);
        $this->assertSame($archive, $server->lxc_archive);
        $failedPassword = $reinstall->refresh()->secret;
        $this->assertNotNull($failedPassword);

        $this->post(route('admin.servers.retry', $server))->assertRedirect();
        $retried = $server->tasks()->latest('id')->firstOrFail();
        $this->assertSame($reinstall->input, $retried->input);
        // The retry carries the password on; the failed task no longer keeps a copy.
        $this->assertSame($failedPassword, $retried->secret);
        $this->assertNull($reinstall->refresh()->secret);
        $this->assertSame(1, Task::query()->whereNotNull('secret')->count());
        $volumes = [$archive, $replacement];
        $expectedArchive = $replacement;
        app()->call([new RunServerTask($retried), 'handle']);
        $this->assertSame(ServerStatus::Active, $server->refresh()->status, $retried->refresh()->error ?? '');
        $this->assertSame($replacement, $server->lxc_archive);
        $this->assertSame(2, $destroyed);
        $this->assertSame($addresses, $server->ipAddresses()->pluck('address')->all());

        $this->post(route('admin.servers.power', [$server, 'stop']))->assertRedirect();
        app()->call([new RunServerTask($server->tasks()->latest('id')->firstOrFail()), 'handle']);
        $this->assertFalse($running);

        // A card changed in Proxmox: refused with what differs, not blamed on the firewall.
        $net0 = $config['net0'];
        $config['net0'] .= ',tag=430';
        $found = app(FirewallChecker::class)->problems(app(ProxmoxClientFactory::class)->forCluster($this->cluster)->lxc($this->node->name), $server->refresh());
        $this->assertSame(['network_card_vlan_mismatch'], $found['problems']);
        $this->assertSame('container', $found['repair']);
        $startsBefore = $starts;
        $this->post(route('admin.servers.power', [$server, 'start']))->assertRedirect();
        $start = $server->tasks()->latest('id')->firstOrFail();
        app()->call([new RunServerTask($start), 'handle']);
        $this->assertSame('net0 of the container differs from the panel: it has tag=430 instead of tag=-. Correct the card in Proxmox, then start the container again.', $start->refresh()->error);
        $this->assertSame($startsBefore, $starts);
        $config['net0'] = $net0;

        $firewall['options']['ipfilter'] = 0;
        $this->post(route('admin.servers.power', [$server, 'start']))->assertRedirect();
        $start = $server->tasks()->latest('id')->firstOrFail();
        app()->call([new RunServerTask($start), 'handle']);

        $this->assertSame('Check the Proxmox datacenter and LXC guest firewall before starting the container.', $start->refresh()->error);
        $this->assertSame($startsBefore, $starts);
        $this->assertFalse($running);

        // A container made before trunks were closed is reported, but still starts.
        $firewall['options']['ipfilter'] = 1;
        $this->node->bridges()->update(['is_vlan_aware' => true]);
        $config['net0'] = (string) preg_replace('/,trunks=1(?=,|$)/', '', $config['net0']);
        $found = app(FirewallChecker::class)->problems(app(ProxmoxClientFactory::class)->forCluster($this->cluster)->lxc($this->node->name), $server->refresh());
        $this->assertSame(['network_card_trunk_open'], $found['problems']);
        $this->post(route('admin.servers.power', [$server, 'start']))->assertRedirect();
        $start = $server->tasks()->latest('id')->firstOrFail();
        app()->call([new RunServerTask($start), 'handle']);
        $this->assertNull($start->refresh()->error);
        $this->assertTrue($running);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/qemu/'));
    }
}
