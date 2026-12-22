<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Domain\Backups\ServerSnapshots;
use App\Domain\Infrastructure\DriftDetector;
use App\Domain\Infrastructure\FirewallChecker;
use App\Domain\Migration\AdoptServer;
use App\Domain\Networking\GenerateIpAddresses;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\DriftType;
use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\IpPool;
use App\Models\NetworkBridge;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\AddressAddition;
use App\Provisioning\AddressChange;
use App\Provisioning\AddressChanger;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Moves\MoveTarget;
use App\Provisioning\Moves\ServerMover;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\ResourceChange;
use App\Provisioning\ResourceChanger;
use App\Provisioning\ServerCreator;
use App\Provisioning\ServerSpec;
use App\Provisioning\TaskRunner;
use App\Provisioning\VmState;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class NetworkCardsTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->admin = User::factory()->create();
    }

    private function pool(int $vlan = 429, string $bridge = 'vmbr0', string $network = '198.51.100.0/29'): IpPool
    {
        $pool = IpPool::factory()->for($this->location)->create(['network' => $network, 'gateway' => null, 'bridge' => $bridge, 'vlan_tag' => $vlan]);
        app(GenerateIpAddresses::class)->handle($pool);

        return $pool;
    }

    private function create(): Server
    {
        return app(ServerCreator::class)->create($this->order())->refresh();
    }

    private function add(Server $server, IpPool $pool): void
    {
        $task = app(AddressChanger::class)->request($server, new AddressChange(add: [new AddressAddition(IpVersion::V4, $pool)]), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $server->refresh();
    }

    public function test_vlan_429_gets_a_card_with_its_own_mac_firewall_and_guest_inputs(): void
    {
        $server = $this->create();
        $before = $this->proxmox->vms[$server->vmid]['config'];
        $pool = $this->pool();
        $this->add($server, $pool);
        $vm = $this->proxmox->vms[$server->vmid];
        $extra = $server->ipAddresses()->where('ip_pool_id', $pool->id)->sole();
        $mac = $server->network_cards[1]['mac'];

        $this->assertSame($before['net0'], $vm['config']['net0']);
        $this->assertSame($before['ipconfig0'], $vm['config']['ipconfig0']);
        $this->assertArrayNotHasKey('ipconfig1', $vm['config']);
        $this->assertStringContainsString('bridge=vmbr0,firewall=1,tag=429,rate=125', $vm['config']['net1']);
        $this->assertNotNull($mac);
        $this->assertNotSame($server->mac_address, $mac);
        $this->assertSame([$extra->address, NetworkConfig::linkLocalAddress($mac)], $vm['ipsets']['ipfilter-net1']);
        $this->assertNotContains($extra->address, $vm['ipset']);
        $inputs = json_decode($this->proxmox->guestFiles[$server->vmid]['/etc/proxmotion/addresses.json'], true);
        $this->assertStringStartsWith('net1|'.$mac.'|', $inputs['cards'][1]);
        $this->assertStringEndsWith('|'.$extra->address.'/29', $inputs['cards'][1]);
        $guest = app(ProxmoxClientFactory::class)->forCluster($server->cluster)->qemu($server->node->name);
        $this->assertSame([], app(FirewallChecker::class)->problems($guest, $server)['problems']);

        // An address allowed on the wrong card is both missing and extra, even though the union agrees.
        $this->proxmox->vms[$server->vmid]['ipsets']['ipfilter-net1'] = [NetworkConfig::linkLocalAddress($mac)];
        $this->proxmox->vms[$server->vmid]['ipset'][] = $extra->address;
        $drift = app(FirewallChecker::class)->problems($guest, $server);
        $this->assertContains($extra->address, $drift['missing']);
        $this->assertContains($extra->address, $drift['extra']);
    }

    public function test_a_single_card_is_compared_and_each_difference_has_its_own_code(): void
    {
        $server = $this->create();
        $guest = app(ProxmoxClientFactory::class)->forCluster($server->cluster)->qemu($server->node->name);
        $check = fn (): array => app(FirewallChecker::class)->problems($guest, $server);
        $net0 = $this->proxmox->vms[$server->vmid]['config']['net0'];
        $with = function (string $value) use ($server): void {
            $this->proxmox->vms[$server->vmid]['config']['net0'] = $value;
        };
        $this->assertSame([], $check()['problems']);

        $with(str_replace('bridge=vmbr0', 'bridge=vmbr1', $net0));
        $this->assertSame(['network_card_bridge_mismatch'], $check()['problems']);
        $this->assertSame([['card' => 'net0', 'problem' => 'network_card_bridge_mismatch', 'expected' => 'vmbr0', 'actual' => 'vmbr1']], $check()['differences']);

        $with($net0.',tag=430');
        $this->assertSame(['network_card_vlan_mismatch'], $check()['problems']);
        $this->assertSame([null, '430'], [$check()['differences'][0]['expected'], $check()['differences'][0]['actual']]);

        $with(str_ireplace((string) $server->mac_address, '02:00:00:00:00:99', $net0));
        $this->assertSame(['network_card_mac_mismatch'], $check()['problems']);

        unset($this->proxmox->vms[$server->vmid]['config']['net0']);
        $this->assertSame(['network_card_missing'], $check()['problems']);
        $this->assertSame([['card' => 'net0', 'problem' => 'network_card_missing', 'expected' => $server->mac_address, 'actual' => null]], $check()['differences']);
        $this->assertSame('apply_again', $check()['repair']);
    }

    public function test_an_untagged_card_on_a_vlan_aware_bridge_carries_no_other_vlan(): void
    {
        $server = $this->create();
        $config = fn (): string => $this->proxmox->vms[$server->vmid]['config']['net0'];
        $this->assertStringNotContainsString('trunks', $config());

        // The bridge is VLAN aware: servers made before are named, and Apply again closes the trunk.
        NetworkBridge::query()->where('name', 'vmbr0')->get()->each(fn (NetworkBridge $bridge) => $bridge->forceFill(['is_vlan_aware' => true])->save());
        $guest = app(ProxmoxClientFactory::class)->forCluster($server->cluster)->qemu($server->node->name);
        $check = fn (): array => app(FirewallChecker::class)->problems($guest, $server);
        $this->assertSame(['network_card_trunk_open'], $check()['problems']);
        $this->assertSame('apply_again', $check()['repair']);
        $mac = $server->mac_address;

        app(AddressChanger::class)->reapply($server->refresh(), User::query()->first() ?? User::factory()->create(), null);

        $this->assertStringContainsString('trunks=1', $config());
        $this->assertStringContainsStringIgnoringCase((string) $mac, $config());
        $this->assertSame([], $check()['problems']);
    }

    public function test_apply_again_after_a_pool_moved_to_another_vlan_keeps_every_mac(): void
    {
        $server = $this->create();
        $extra = $this->pool();
        $this->add($server, $extra);
        $before = array_column((array) $server->network_cards, 'mac');
        $server->ipAddresses()->where('is_primary', true)->firstOrFail()->pool->update(['vlan_tag' => 500]);
        $extra->update(['vlan_tag' => 501]);
        $guest = app(ProxmoxClientFactory::class)->forCluster($server->cluster)->qemu($server->node->name);

        $found = app(FirewallChecker::class)->problems($guest, $server->refresh());
        $this->assertSame(['network_card_vlan_mismatch'], $found['problems']);
        $this->assertSame('apply_again', $found['repair']);

        $task = app(AddressChanger::class)->reapply($server, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $config = $this->proxmox->vms[$server->vmid]['config'];
        $this->assertStringContainsString('tag=500', $config['net0']);
        $this->assertStringContainsString('tag=501', $config['net1']);
        $this->assertStringContainsStringIgnoringCase((string) $before[0], $config['net0']);
        $this->assertStringContainsStringIgnoringCase((string) $before[1], $config['net1']);
        $this->assertSame($before, array_column((array) $server->refresh()->network_cards, 'mac'));
        $this->assertSame([], app(FirewallChecker::class)->problems($guest, $server)['problems']);
    }

    public function test_a_card_never_keeps_the_vmac_of_an_address_the_server_no_longer_has(): void
    {
        $server = $this->create();
        $other = $this->pool()->addresses()->firstOrFail();
        $other->forceFill(['mac_address' => $server->mac_address])->save();
        $server->ipAddresses()->firstOrFail()->pool->update(['vlan_tag' => 500]);

        $this->assertNull((new NetworkCards)->cards($server->refresh())[0]['mac']);
    }

    public function test_a_card_that_differs_is_no_spoofing_gap_and_an_unproven_vm_needs_its_mac_first(): void
    {
        $server = $this->create();
        $config = &$this->proxmox->vms[$server->vmid]['config'];
        $net0 = $config['net0'];
        $config['net0'] .= ',tag=430';
        $detect = function (): void {
            $guests = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->guests();
            app(DriftDetector::class)->detect($this->cluster, $guests, app(FirewallChecker::class)->check($this->cluster, $guests));
        };
        $detect();

        $drift = $server->drifts()->where('type', DriftType::FirewallMismatch)->sole();
        $this->assertSame('apply_again', $drift->actual['repair']);
        $this->actingAs(User::factory()->withTwoFactor()->create())->get(route('admin.servers.index'))->assertInertia(fn ($page) => $page
            ->where('servers.data.0.unprotected', false)
            ->where('servers.data.0.card_drift', true));

        // An adopted VM: its notes do not name the server, only its MAC address does.
        $server->forceFill(['origin' => ServerOrigin::Adopted])->save();
        $config['description'] = 'Set up by hand';
        $config['net0'] = str_ireplace((string) $server->mac_address, '02:00:00:00:00:99', $net0);
        $detect();
        $this->assertSame('mac', $drift->refresh()->actual['repair']);

        $task = app(AddressChanger::class)->reapply($server->refresh(), User::query()->first() ?? User::factory()->create(), null)->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('02:00:00:00:00:99', $config['net0']);
    }

    public function test_net0_of_a_server_without_addresses_is_still_checked(): void
    {
        $server = $this->create();
        $server->ipAddresses()->update(['server_id' => null]);
        $guest = app(ProxmoxClientFactory::class)->forCluster($server->cluster)->qemu($server->node->name);
        $this->proxmox->vms[$server->vmid]['config']['net0'] = str_replace(',firewall=1', '', $this->proxmox->vms[$server->vmid]['config']['net0']);

        $problems = app(FirewallChecker::class)->problems($guest, $server);

        $this->assertContains('interface_firewall_off', $problems['problems']);
        $this->assertContains('203.0.113.2', $problems['extra']);
    }

    public function test_one_server_whose_addresses_fit_no_card_does_not_end_the_check_of_the_others(): void
    {
        $broken = $this->create();
        $broken->ipAddresses()->update(['mac_address' => '02:00:00:00:00:77']);
        $good = $this->create();
        $this->proxmox->vms[$good->vmid]['firewall']['enable'] = 0;

        $guests = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->guests();
        app(DriftDetector::class)->detect($this->cluster, $guests, app(FirewallChecker::class)->check($this->cluster, $guests));

        $problems = fn (Server $server): array => $server->drifts()->where('type', DriftType::FirewallMismatch)->sole()->actual['problems'];
        $this->assertSame(['network_cards_invalid'], $problems($broken));
        $this->assertSame(['firewall_off'], $problems($good));
    }

    public function test_removing_a_cards_last_address_removes_the_card_and_preserves_other_indices(): void
    {
        $server = $this->create();
        $pool = $this->pool();
        $this->add($server, $pool);
        $this->add($server, $this->pool(430, network: '192.0.2.0/29'));
        $net2 = $this->proxmox->vms[$server->vmid]['config']['net2'];
        $extra = $server->ipAddresses()->where('ip_pool_id', $pool->id)->sole();
        $task = app(AddressChanger::class)->request($server, new AddressChange(remove: [$extra->address]), $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertArrayNotHasKey('net1', $this->proxmox->vms[$server->vmid]['config']);
        $this->assertSame($net2, $this->proxmox->vms[$server->vmid]['config']['net2']);
        $this->assertSame([], $this->proxmox->vms[$server->vmid]['ipsets']['ipfilter-net1']);
        $this->assertNull($extra->refresh()->server_id);
    }

    public function test_a_fifth_card_is_refused_atomically(): void
    {
        $server = $this->create();
        $this->add($server, $this->pool());
        $this->add($server, $this->pool(430, network: '192.0.2.0/29'));
        $this->add($server, $this->pool(431, network: '198.51.100.8/29'));
        $pool = $this->pool(432, network: '192.0.2.8/29');
        $tasks = $server->tasks()->count();
        try {
            $this->add($server, $pool);
            $this->fail('Accepted a fifth card.');
        } catch (ProvisioningException $error) {
            $this->assertStringContainsString('at most 4 network cards', $error->translatedMessage());
        }
        $this->assertSame(4, $server->ipAddresses()->count());
        $this->assertSame($tasks, $server->tasks()->count());
        $this->assertSame(0, $pool->addresses()->whereNotNull('server_id')->count());
    }

    public function test_reinstall_keeps_all_card_macs_and_a_rollback_restores_cards_added_after_the_snapshot(): void
    {
        $server = $this->create();
        $server->forceFill(['snapshot_slots' => 2])->save();
        $snapshots = app(ServerSnapshots::class);
        $snapshots->take($server, 'Before additional network', $this->admin, null);
        $snapshot = $server->snapshots()->sole();
        $this->add($server, $this->pool());
        $cards = $server->network_cards;
        $task = $snapshots->rollback($server, $snapshot, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame($cards, $server->refresh()->network_cards);
        $this->assertStringContainsString($cards[1]['mac'], strtolower($this->proxmox->vms[$server->vmid]['config']['net1']));

        $task = app(ServerReinstaller::class)->request($server, $this->osTemplate, [], $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame($cards, $server->refresh()->network_cards);
        $this->assertArrayHasKey('net1', $this->proxmox->vms[$server->vmid]['config']);
    }

    public function test_creation_accepts_an_additional_bridge_and_vmac_and_builds_lxc_names_from_the_same_mapping(): void
    {
        $this->node->bridges()->forceCreate(['name' => 'vmbr1', 'is_active' => true]);
        $pool = $this->pool(429, 'vmbr1');
        $address = $pool->addresses()->where('is_reserved', false)->firstOrFail();
        $address->update(['mac_address' => '02:00:00:00:04:29']);
        $server = app(ServerCreator::class)->create($this->order([
            'spec' => new ServerSpec(cpuCores: 1, memoryMib: 1024, diskMib: 10240, ipv4Count: 2, ipv6Count: 0),
            'primaryIpv4' => '203.0.113.2', 'additionalIpv4' => [$address->address],
        ]))->refresh();
        $this->assertSame('02:00:00:00:04:29', $server->network_cards[1]['mac']);
        $this->assertStringContainsString('bridge=vmbr1,firewall=1,tag=429', $this->proxmox->vms[$server->vmid]['config']['net1']);
        $lxc = app(NetworkConfig::class)->containerInterfaces($server);
        $this->assertStringStartsWith('name=eth0,', $lxc['net0']);
        $this->assertStringStartsWith('name=eth1,', $lxc['net1']);
        $this->assertStringContainsString('hwaddr=02:00:00:00:04:29', $lxc['net1']);
        $this->assertStringContainsString('ip='.$address->address.'/29', $lxc['net1']);
        $this->assertStringNotContainsString('gw=', $lxc['net1']);
    }

    public function test_the_lxc_pipeline_creates_and_filters_every_mapped_card(): void
    {
        $server = $this->create();
        $this->add($server, $this->pool());
        $cards = $server->network_cards;
        $this->node->update(['lxc_provisioning_enabled' => true]);
        $server->forceFill(['guest_type' => GuestType::Lxc, 'status' => ServerStatus::Error, 'lxc_archive' => 'local:vztmpl/debian-13.tar.zst', 'os_template_id' => null])->save();
        unset($this->proxmox->vms[$server->vmid]);
        $task = app(TaskRunner::class)->start($server, TaskType::Create)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $config = $this->proxmox->vms[$server->vmid]['config'];
        $this->assertStringStartsWith('name=eth0,', $config['net0']);
        $this->assertStringStartsWith('name=eth1,', $config['net1']);
        $this->assertStringContainsString('firewall=1,tag=429', $config['net1']);
        $this->assertSame($cards, $server->refresh()->network_cards);
        $this->assertCount(2, $this->proxmox->vms[$server->vmid]['ipsets']['ipfilter-net1']);
    }

    public function test_promoting_another_network_swaps_cards_without_changing_their_macs(): void
    {
        $server = $this->create();
        $pool = $this->pool();
        $this->add($server, $pool);
        $cards = $server->network_cards;
        $extra = $server->ipAddresses()->where('ip_pool_id', $pool->id)->sole();
        $task = app(AddressChanger::class)->request($server, new AddressChange(primary: [4 => $extra->address]), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame($cards[1], $server->refresh()->network_cards[0]);
        $this->assertSame($cards[0], $server->network_cards[1]);
        $this->assertSame($cards[1]['mac'], $server->mac_address);
        $this->assertStringContainsString('tag=429', $this->proxmox->vms[$server->vmid]['config']['net0']);
        $this->assertContains($extra->address, $this->proxmox->vms[$server->vmid]['ipset']);
    }

    public function test_adoption_records_existing_extra_cards_without_writing_to_proxmox(): void
    {
        $pool = $this->pool();
        $this->proxmox->vms[150] = $this->proxmox->vms[9000];
        $vm = &$this->proxmox->vms[150];
        $vm['template'] = false;
        $vm['pool'] = $this->cluster->resource_pool;
        $vm['config']['net0'] = 'virtio=02:00:00:00:00:01,bridge=vmbr0';
        $vm['config']['net1'] = 'virtio=02:00:00:00:00:02,bridge=vmbr0,tag=429';
        unset($vm);
        $primary = $this->ipv4Pool->addresses()->where('address', '203.0.113.2')->sole();
        $extra = $pool->addresses()->where('is_reserved', false)->firstOrFail();
        $before = $this->proxmox->writes;
        $server = app(AdoptServer::class)->adopt($this->cluster, 150, null, NetworkModel::Bridged, [$primary->id, $extra->id]);
        $this->assertSame($before, $this->proxmox->writes);
        $this->assertSame('02:00:00:00:00:02', $server->network_cards[1]['mac']);
        $this->assertSame(429, $server->network_cards[1]['vlan_tag']);
    }

    /** @param  list<int>  $addressIds */
    private function adoptWithCards(array $addressIds, string ...$cards): Server
    {
        $this->proxmox->vms[150] = [...$this->proxmox->vms[9000], 'template' => false, 'pool' => $this->cluster->resource_pool];
        $this->proxmox->vms[150]['config'] = [...$this->proxmox->vms[150]['config'], ...$cards];

        return app(AdoptServer::class)->adopt($this->cluster, 150, null, NetworkModel::Bridged, $addressIds)->refresh();
    }

    private function changeCores(Server $server, int $ipv4): void
    {
        $spec = new ServerSpec(cpuCores: 3, memoryMib: $server->memory_mib, diskMib: $server->disk_mib, ipv4Count: $ipv4, ipv6Count: 0);
        $task = app(ResourceChanger::class)->request($server, new ResourceChange($spec, null), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('3', (string) $this->proxmox->vms[$server->vmid]['config']['cores']);
    }

    public function test_an_adopted_server_without_addresses_keeps_its_card_when_its_resources_change(): void
    {
        $server = $this->adoptWithCards([], net0: 'virtio=02:00:00:00:00:01,bridge=vmbr0');

        $this->changeCores($server, ipv4: 0);

        $this->assertStringContainsString('02:00:00:00:00:01', (string) ($this->proxmox->vms[150]['config']['net0'] ?? ''));
        $this->assertSame('02:00:00:00:00:01', $server->refresh()->mac_address);
    }

    public function test_an_adopted_server_keeps_a_card_the_panel_never_recorded(): void
    {
        $primary = $this->ipv4Pool->addresses()->where('address', '203.0.113.2')->sole();
        $server = $this->adoptWithCards([$primary->id], net0: 'virtio=02:00:00:00:00:01,bridge=vmbr0');
        // Adopted before 1.0.8, which recorded only net0's MAC address, or added by hand since.
        $server->forceFill(['network_cards' => null])->save();
        $this->proxmox->vms[150]['config']['net1'] = 'virtio=02:00:00:00:00:02,bridge=vmbr0,tag=30';
        $this->proxmox->vms[150]['config']['net2'] = 'virtio=02:00:00:00:00:03,bridge=vmbr0,tag=31';

        $this->changeCores($server, ipv4: 1);
        $this->add($server, $pool = $this->pool());

        $config = $this->proxmox->vms[150]['config'];
        $this->assertSame('virtio=02:00:00:00:00:02,bridge=vmbr0,tag=30', $config['net1'] ?? null);
        $this->assertSame('virtio=02:00:00:00:00:03,bridge=vmbr0,tag=31', $config['net2'] ?? null);
        $this->assertStringContainsString('tag=429', (string) ($config['net3'] ?? ''));

        // The card the panel added goes again with its last address.
        $before = $config;
        $extra = $server->ipAddresses()->where('ip_pool_id', $pool->id)->sole();
        $task = app(AddressChanger::class)->request($server, new AddressChange(remove: [$extra->address]), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(['net0', 'net1', 'net2'], array_values(preg_grep('/^net[0-9]+$/', array_keys($this->proxmox->vms[150]['config'])) ?: []));

        // A rollback to a snapshot of before brings the removed card back: it goes again, the others stay.
        $this->proxmox->vms[150]['config'] = $before;
        app(VmState::class)->configure($server->refresh(), app(ProxmoxClientFactory::class)->forCluster($this->cluster)->qemu($server->node->name));
        $this->assertSame(['net0', 'net1', 'net2'], array_values(preg_grep('/^net[0-9]+$/', array_keys($this->proxmox->vms[150]['config'])) ?: []));
    }

    public function test_a_move_within_the_location_keeps_extra_cards_and_macs(): void
    {
        $server = $this->create();
        $this->add($server, $this->pool());
        $target = $this->addNode('pve2');
        $this->proxmox->nodes[] = 'pve2';
        $before = $this->proxmox->vms[$server->vmid]['config'];
        $move = app(ServerMover::class)->request($server, new MoveTarget(node: $target), $this->admin, null)->refresh();
        $this->assertSame(ServerMoveStatus::Succeeded, $move->status, (string) $move->error);
        $this->assertSame($before['net0'], $this->proxmox->vms[$server->vmid]['config']['net0']);
        $this->assertSame($before['net1'], $this->proxmox->vms[$server->vmid]['config']['net1']);
    }

    public function test_a_new_primary_network_uses_a_free_card_slot_without_reusing_an_existing_mac(): void
    {
        $server = $this->create();
        $this->add($server, $this->pool());
        $old = $server->network_cards;
        $pool = $this->pool(430, network: '192.0.2.0/29');
        $task = app(AddressChanger::class)->request($server, new AddressChange(add: [new AddressAddition(IpVersion::V4, $pool, primary: true)]), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $cards = $server->refresh()->network_cards;
        $this->assertCount(3, $cards);
        $this->assertSame($old[1], $cards[1]);
        $this->assertSame($old[0], $cards[2]);
        $this->assertCount(3, array_unique(array_column($cards, 'mac')));
    }

    public function test_ipv6_on_another_vlan_uses_the_guest_script_instead_of_ipconfig1(): void
    {
        $pool = $this->addIpv6Pool();
        $pool->update(['vlan_tag' => 429]);
        $server = app(ServerCreator::class)->create($this->order(['spec' => new ServerSpec(cpuCores: 1, memoryMib: 1024, diskMib: 10240, ipv4Count: 1, ipv6Count: 1)]))->refresh();
        $config = $this->proxmox->vms[$server->vmid]['config'];
        $this->assertArrayHasKey('net1', $config);
        $this->assertArrayNotHasKey('ipconfig1', $config);
        $this->assertStringNotContainsString('ip6=', $config['ipconfig0']);
        $inputs = json_decode($this->proxmox->guestFiles[$server->vmid]['/etc/proxmotion/addresses.json'], true);
        $ipv6 = $server->ipAddresses()->where('ip_pool_id', $pool->id)->sole();
        $this->assertStringContainsString('|'.$ipv6->address.'/64|'.$pool->gateway.'|', $inputs['cards'][1]);
    }
}
