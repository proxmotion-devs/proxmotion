<?php

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\OsIcons;
use App\Domain\Networking\GenerateIpAddresses;
use App\Domain\Servers\GuestScripts;
use App\Domain\Settings\PanelSettings;
use App\Enums\AppEntitlementSource;
use App\Enums\AppInstallationStatus;
use App\Enums\AppInstallMode;
use App\Enums\NetworkModel;
use App\Enums\OsPlatform;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\SuspensionCause;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\RunServerTask;
use App\Models\AppRecipe;
use App\Models\AuditLog;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\OsTemplate;
use App\Models\PlacementGroup;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\ServerCreator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Concerns\OffersApps;
use Tests\Support\FakeProxmoxCluster;
use Tests\Unit\PublicKeyTest;

class ServerManagementTest extends AdminTestCase
{
    use BuildsInfrastructure, OffersApps;

    private FakeProxmoxCluster $proxmox;

    private PlacementGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->group = PlacementGroup::factory()->for($this->location)->create(['name' => 'General']);
        $this->group->nodes()->attach($this->node);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        // A package server: its resources, placed automatically.
        return [
            'resource_mode' => 'package',
            'location' => $this->location->uuid,
            'package' => $this->package->uuid,
            'os_template' => $this->osTemplate->uuid,
            'network_model' => 'bridged',
            'hostname' => 'Web1.Example.com',
            'root_password' => '',
            'ssh_keys' => '',
            ...$overrides,
        ];
    }

    /**
     * A custom server: resources entered, placed in the placement group.
     *
     * @return array<string, mixed>
     */
    private function customPayload(array $overrides = []): array
    {
        return $this->payload([
            'resource_mode' => 'custom',
            'package' => null,
            'cpu_cores' => 1, 'memory_mib' => 1024, 'disk_gib' => 20, 'ipv4_count' => 1, 'ipv6_count' => 0,
            'placement' => 'group',
            'placement_group' => $this->group->uuid,
            ...$overrides,
        ]);
    }

    public function test_a_generated_password_follows_the_saved_format()
    {
        PanelSettings::save(['password_length' => 12, 'password_characters' => 'lower', 'password_prefix' => 'ACME-', 'password_suffix' => null]);

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasNoErrors();

        $this->assertMatchesRegularExpression('/^ACME-[a-z0-9]{12}$/', (string) Server::query()->sole()->root_password);
    }

    public function test_an_admin_can_create_a_server()
    {
        $response = $this->post(route('admin.servers.store'), $this->payload());

        $server = Server::query()->sole();
        $response->assertRedirect(route('admin.servers.show', $server));
        $this->assertSame('web1.example.com', $server->hostname);
        $this->assertNull($server->external_id);
        $this->assertSame(20, strlen((string) $server->root_password), 'A random password is generated.');
        $this->assertSame(ServerStatus::Active, $server->status);

        $this->get(route('admin.servers.show', $server))
            ->assertOk()
            ->assertDontSee((string) $server->root_password)
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/servers/Show')
                ->where('server.status', 'active')
                ->where('server.addresses.0.address', '203.0.113.2')
                ->has('tasks', 1));
    }

    public function test_without_a_hostname_the_location_template_names_the_server()
    {
        // docs/adr/0031: no template, so a hostname is required.
        $this->post(route('admin.servers.store'), $this->payload(['hostname' => '']))
            ->assertSessionHasErrors(['hostname' => "Enter a hostname: the location {$this->location->name} has no hostname template."]);
        $this->assertSame(0, Server::query()->count());

        $this->location->update(['hostname_template' => 'ip-{ip}.example.com']);

        $this->get(route('admin.servers.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('locations.0.code', 'ist1')
                ->where('locations.0.hostname_template', 'ip-{ip}.example.com'));

        $this->post(route('admin.servers.store'), $this->payload(['hostname' => '']))->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertSame('ip-203-0-113-2.example.com', $server->hostname);
        $this->assertSame('ip-203-0-113-2.example.com', $this->proxmox->vms[$server->vmid]['config']['name']);

        // The VM is named after the hostname (docs/adr/0031 §2a); the pages title it so.
        $this->get(route('admin.servers.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('servers.data.0.vm_name', null)
                ->where('servers.data.0.hostname', 'ip-203-0-113-2.example.com'));

        // A server named after its address before 2026-10-20 is titled by it, with the hostname below.
        $server->forceFill(['vm_name' => '203.0.113.2'])->save();
        $this->get(route('admin.servers.show', $server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('server.vm_name', '203.0.113.2')
                ->where('server.hostname', 'ip-203-0-113-2.example.com'));
    }

    public function test_an_inactive_template_can_be_tried_on_a_server_before_customers_see_it()
    {
        // docs/adr/0024 §8: the OS template check links here with the template preselected.
        $this->osTemplate->forceFill(['is_active' => false, 'name' => 'Pardus 23.4'])->save();
        $active = OsTemplate::factory()->create(['name' => 'Debian 13', 'distribution' => 'debian', 'version' => '13']);

        $this->get(route('admin.servers.create', ['os_template' => $this->osTemplate->uuid]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('osTemplates.0', ['value' => $active->uuid, 'label' => 'Debian 13', 'icon' => OsIcons::forTemplate($active), 'active' => true])
                ->where('osTemplates.1', ['value' => $this->osTemplate->uuid, 'label' => 'Pardus 23.4 (inactive)', 'icon' => OsIcons::forTemplate($this->osTemplate), 'active' => false])
                ->where('selectedOsTemplate', $this->osTemplate->uuid));

        $this->get(route('admin.servers.create', ['os_template' => 'not-a-template']))
            ->assertInertia(fn (Assert $page) => $page->where('selectedOsTemplate', null));

        // Never for a customer: not with a billing system.
        $whmcs = BillingSystem::factory()->create();
        $this->post(route('admin.servers.store'), $this->payload(['billing_system' => $whmcs->uuid]))
            ->assertSessionHasErrors(['os_template' => 'An inactive OS template can only be used for a server without a billing system: it becomes a test server.']);
        $this->assertSame(0, Server::query()->count());

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasNoErrors();
        $server = Server::query()->sole();
        $this->assertSame($this->osTemplate->id, $server->os_template_id);
        $this->assertTrue($server->is_test, 'A server of an inactive template is a test server.');
    }

    public function test_the_creator_refuses_an_inactive_template_for_a_billing_system()
    {
        $this->osTemplate->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage(ServerCreator::INACTIVE_TEMPLATE);
        app(ServerCreator::class)->create($this->order(['billingSystem' => BillingSystem::factory()->create()]));
    }

    public function test_an_admin_can_choose_the_node_and_storage()
    {
        $pve2 = $this->addNode('pve2');
        $pve2->storages()->forceCreate([
            'name' => 'nvme', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 100 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $pve2->id, 'vmid' => 9001, 'name' => 'ubuntu-2404-cloudinit',
        ]));
        Server::factory()->for($pve2)->create(['memory_mib' => 32768]);
        $this->proxmox->addTemplate(9001, 'pve2');

        $this->get(route('admin.servers.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('packages.0.placement_groups', [])
                ->where('nodes.1.value', $pve2->uuid)
                ->where('nodes.1.cluster', $this->cluster->uuid)
                ->where('nodes.1.location', $this->location->uuid)
                ->where('nodes.1.storages.1.name', 'nvme')
                ->where('nodes.1.storages.1.free_mib', 100 * 1024));

        $this->post(route('admin.servers.store'), $this->customPayload(['placement' => 'node', 'node' => $pve2->uuid, 'storage' => 'nvme']))
            ->assertSessionHasNoErrors();

        $server = Server::query()->where('hostname', 'web1.example.com')->sole();
        $this->assertTrue($server->node->is($pve2));
        $this->assertSame('nvme', $server->storage?->name);

        $this->post(route('admin.servers.store'), $this->customPayload(['hostname' => 'web2.example.com', 'placement' => 'node', 'node' => $pve2->uuid, 'storage' => 'missing']))
            ->assertSessionHasErrors('server');
        $this->post(route('admin.servers.store'), $this->customPayload(['placement' => 'node']))->assertSessionHasErrors('node');
    }

    public function test_a_removed_node_is_rejected_by_provisioning_validation(): void
    {
        $removed = $this->addNode('pve2');
        $removed->delete();

        $this->post(route('admin.servers.store'), $this->customPayload(['placement' => 'node', 'node' => $removed->uuid]))
            ->assertSessionHasErrors('node');
    }

    public function test_a_package_server_is_placed_automatically_in_the_package_groups()
    {
        // pve2 is less used, but only pve1 is in the package's group.
        $this->addNode('pve2');
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);
        $this->package->placementGroups()->attach($this->group);

        $this->get(route('admin.servers.create'))
            ->assertInertia(fn (Assert $page) => $page->where('packages', fn ($packages) => collect($packages)
                ->firstWhere('value', $this->package->uuid)['placement_groups'] === [$this->group->uuid]));

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasNoErrors();

        $this->assertTrue(Server::query()->where('hostname', 'web1.example.com')->sole()->node->is($this->node));
    }

    public function test_a_package_server_without_groups_goes_to_the_best_node_of_the_location()
    {
        $pve2 = $this->addNode('pve2');
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $pve2->id, 'vmid' => 9001, 'name' => 'ubuntu-2404-cloudinit',
        ]));
        $this->proxmox->addTemplate(9001, 'pve2');

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasNoErrors();

        $this->assertTrue(Server::query()->where('hostname', 'web1.example.com')->sole()->node->is($pve2));
    }

    public function test_a_package_server_takes_no_placement_and_only_the_package_resources()
    {
        $this->post(route('admin.servers.store'), $this->payload(['placement' => 'node', 'node' => $this->node->uuid]))
            ->assertSessionHasErrors('placement');

        // Resources sent with a package are ignored: the server gets the package's.
        $this->post(route('admin.servers.store'), $this->payload(['cpu_cores' => 8, 'memory_mib' => 16384, 'disk_gib' => 200]))
            ->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertTrue($server->package?->is($this->package));
        $this->assertSame([2, 4096, 40960], [$server->cpu_cores, $server->memory_mib, $server->disk_mib]);
        $this->post(route('admin.servers.store'), $this->payload(['hostname' => 'web2.example.com', 'package' => null]))
            ->assertSessionHasErrors('package');
    }

    public function test_a_placement_group_or_a_single_node_must_be_chosen()
    {
        $this->post(route('admin.servers.store'), $this->customPayload(['placement' => null]))->assertSessionHasErrors('placement');
        $this->post(route('admin.servers.store'), $this->customPayload(['placement' => 'auto']))->assertSessionHasErrors('placement');
        $this->post(route('admin.servers.store'), $this->customPayload(['placement_group' => null]))->assertSessionHasErrors('placement_group');
        $this->assertSame(0, Server::query()->count());
    }

    public function test_the_ipv4_pool_and_addresses_can_be_chosen()
    {
        $this->get(route('admin.servers.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('packages.0.ipv4_count', 1)
                ->where('ipv4Pools.0.value', $this->ipv4Pool->uuid)
                ->where('ipv4Pools.0.location', $this->location->uuid)
                ->where('ipv4Pools.0.network_model', 'bridged')
                ->where('ipv4Pools.0.addresses', ['203.0.113.2', '203.0.113.3', '203.0.113.4', '203.0.113.5', '203.0.113.6'])
                ->where('ipv4Pools.0.free', 5));

        // Three addresses: two ticked (the first is primary), the third the next free one.
        $this->post(route('admin.servers.store'), $this->customPayload([
            'cpu_cores' => 1,
            'memory_mib' => 1024,
            'disk_gib' => 10,
            'ipv4_count' => 3,
            'ipv6_count' => 0,
            'ipv4_pool' => $this->ipv4Pool->uuid,
            'ipv4_addresses' => ['203.0.113.5', '203.0.113.3'],
        ]))->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $addresses = $server->ipAddresses()->get();
        $this->assertSame(['203.0.113.2', '203.0.113.3', '203.0.113.5'], $addresses->pluck('address')->sort()->values()->all());
        $this->assertTrue($addresses->firstWhere('address', '203.0.113.5')?->is_primary);
        $this->assertStringContainsString('ip=203.0.113.5/29', (string) $this->proxmox->vms[$server->vmid]['config']['ipconfig0']);
    }

    public function test_chosen_ipv4_addresses_must_be_free_addresses_of_the_pool_and_fit_the_server()
    {
        $elsewhere = IpPool::factory()->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1']);
        app(GenerateIpAddresses::class)->handle($elsewhere);
        IpAddress::query()->where('address', '203.0.113.4')->update(['is_reserved' => true]);

        $pool = $this->ipv4Pool->name;

        foreach ([
            __('The IPv4 pool :pool is not an active pool of this location for the chosen network model.', ['pool' => $elsewhere->name]) => ['ipv4_pool' => $elsewhere->uuid],
            __(':address is not a free address of the pool :pool.', ['address' => '198.51.100.2', 'pool' => $pool]) => ['ipv4_pool' => $this->ipv4Pool->uuid, 'ipv4_addresses' => ['198.51.100.2']],
            __(':address is not a free address of the pool :pool.', ['address' => '203.0.113.4', 'pool' => $pool]) => ['ipv4_pool' => $this->ipv4Pool->uuid, 'ipv4_addresses' => ['203.0.113.4']],
            __('This server gets only :count IPv4 addresses.', ['count' => '1']) => ['ipv4_pool' => $this->ipv4Pool->uuid, 'ipv4_addresses' => ['203.0.113.2', '203.0.113.3']],
        ] as $message => $overrides) {
            $this->post(route('admin.servers.store'), $this->payload($overrides))->assertSessionHasErrors(['server' => $message]);
        }

        $this->post(route('admin.servers.store'), $this->payload(['ipv4_addresses' => ['203.0.113.2', '203.0.113.2']]))
            ->assertSessionHasErrors('ipv4_addresses.0');
        $this->assertSame(0, Server::query()->count());
    }

    public function test_the_create_form_shows_package_resources_and_free_capacity()
    {
        $this->get(route('admin.servers.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/servers/Create')
                ->where('packages.0.cpu_cores', 2)
                ->where('packages.0.memory_mib', 4096)
                ->where('packages.0.disk_gib', 40)
                ->where('packages.0.port_speed_mbps', 1000)
                ->where('packages.0.traffic_gb', 2000)
                // 16 cores with an over-commit of 4.
                ->where('nodes.0.capacity.cpu_cores', 64)
                ->where('nodes.0.capacity.servers', null)
                ->where('placementGroups.0.storages', []));
    }

    public function test_custom_servers_need_their_resources_and_a_placement()
    {
        $this->post(route('admin.servers.store'), $this->customPayload(['cpu_cores' => null, 'disk_gib' => null]))
            ->assertSessionHasErrors(['cpu_cores', 'disk_gib']);
        $this->post(route('admin.servers.store'), $this->payload(['resource_mode' => 'other']))
            ->assertSessionHasErrors('resource_mode');
        $this->assertDatabaseCount('servers', 0);
    }

    public function test_a_server_can_be_created_with_custom_resources_and_no_package()
    {
        $this->post(route('admin.servers.store'), $this->customPayload([
            'cpu_cores' => 3,
            'memory_mib' => 3072,
            'disk_gib' => 30,
            'ipv4_count' => 1,
            'ipv6_count' => 0,
            'port_speed_mbps' => 200,
            'traffic_gb' => null,
        ]))->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertNull($server->package_id);
        $this->assertSame(3, $server->cpu_cores);
        $this->assertSame(3072, $server->memory_mib);
        $this->assertSame(30 * 1024, $server->disk_mib);
        $this->assertSame(200, $server->port_speed_mbps);
        $this->assertNull($server->traffic_bytes);
        $this->assertSame(ServerStatus::Active, $server->status);

        $vm = $this->proxmox->vms[$server->vmid];
        $this->assertEquals(3, $vm['config']['cores']);
        $this->assertStringContainsString('rate=25', $vm['config']['net0']);
        $this->assertStringContainsString('size=30720M', $vm['config']['scsi0']);

        $this->get(route('admin.servers.show', $server))
            ->assertInertia(fn (Assert $page) => $page->where('server.package', null));
    }

    public function test_custom_servers_may_use_network_models_no_package_allows()
    {
        $this->package->update(['network_models' => ['routed']]);

        $this->post(route('admin.servers.store'), $this->customPayload([
            'cpu_cores' => 1, 'memory_mib' => 1024, 'disk_gib' => 20, 'ipv4_count' => 1, 'ipv6_count' => 0,
        ]))->assertSessionHasNoErrors();
    }

    public function test_custom_resources_are_validated()
    {
        $this->post(route('admin.servers.store'), $this->customPayload([
            'cpu_cores' => 0,
            'memory_mib' => 64,
            'disk_gib' => null,
            'ipv4_count' => 0,
            'ipv6_count' => 0,
        ]))->assertSessionHasErrors(['cpu_cores', 'memory_mib', 'disk_gib']);

        $this->post(route('admin.servers.store'), $this->customPayload([
            'cpu_cores' => 1, 'memory_mib' => 1024, 'disk_gib' => 20, 'ipv4_count' => 0, 'ipv6_count' => 0,
        ]))->assertSessionHasErrors('ipv4_count');

        $this->assertDatabaseCount('servers', 0);
    }

    public function test_vms_can_be_adopted_without_a_package()
    {
        $this->proxmox->addVm(260, 'no-package-vm');

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 260,
            'package' => '',
            'network_model' => 'bridged',
        ])->assertSessionHasNoErrors();

        $this->assertNull(Server::query()->sole()->package_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.adopted', 'subject_vmid' => 260]);
    }

    public function test_adopted_vms_can_be_given_to_a_billing_system()
    {
        $whmcs = BillingSystem::factory()->create();
        $this->proxmox->addVm(262, 'whmcs-vm');
        $this->proxmox->addVm(263, 'no-system-vm');

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 262,
            'billing_system' => $whmcs->uuid,
            'external_id' => '1001',
            'network_model' => 'bridged',
        ])->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertSame($whmcs->id, $server->billing_system_id);
        $this->assertSame('1001', $server->external_id);

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 263,
            'external_id' => '1002',
            'network_model' => 'bridged',
        ])->assertSessionHasErrors('billing_system');
    }

    public function test_adoption_reads_the_disk_size_from_the_config_when_cluster_resources_does_not_know_it()
    {
        $this->proxmox->addVm(261, 'stopped-vm');
        $this->proxmox->vms[261]['config']['scsi0'] = 'local-lvm:vm-261-disk-0,size=3G';
        $this->proxmox->unknownDiskSize[261] = true;

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 261,
            'package' => '',
            'network_model' => 'bridged',
        ])->assertSessionHasNoErrors();

        $this->assertSame(3072, Server::query()->sole()->disk_mib);
    }

    public function test_adoption_reads_the_memory_from_the_config_when_cluster_resources_does_not_know_it()
    {
        // Seen on PVE 9.3.1: a VM adopted seconds after `qm create` was listed with maxmem 0.
        $this->proxmox->addVm(262, 'new-vm');
        $this->proxmox->vms[262]['config']['memory'] = 'current=3072';
        $this->proxmox->unknownMemory[262] = true;

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 262,
            'package' => '',
            'network_model' => 'bridged',
        ])->assertSessionHasNoErrors();

        $this->assertSame(3072, Server::query()->sole()->memory_mib);
    }

    public function test_the_password_is_only_shown_on_request()
    {
        $this->post(route('admin.servers.store'), $this->payload(['root_password' => 'chosen-password-123']));
        $server = Server::query()->sole();

        $this->get(route('admin.servers.show', $server))->assertDontSee('chosen-password-123');

        // As the page's Show button asks for it: JSON, not a page visit.
        $this->postJson(route('admin.servers.password', $server))
            ->assertOk()
            ->assertExactJson(['password' => 'chosen-password-123'])
            ->assertSessionMissing('revealed_password');
    }

    public function test_the_page_has_no_password_prop()
    {
        $this->post(route('admin.servers.store'), $this->payload(['root_password' => 'chosen-password-123']));
        $server = Server::query()->sole();
        $this->postJson(route('admin.servers.password', $server))->assertOk();

        // Inertia keeps page props in the browser's history state.
        $this->get(route('admin.servers.show', $server))
            ->assertInertia(fn (Assert $page) => $page->missing('revealedPassword'));
    }

    public function test_input_is_validated()
    {
        $this->post(route('admin.servers.store'), $this->payload([
            'hostname' => 'not_a_hostname!',
            'network_model' => 'nat',
            'root_password' => 'short',
            'ssh_keys' => 'not a key',
        ]))->assertSessionHasErrors(['hostname', 'network_model', 'root_password']);

        $this->post(route('admin.servers.store'), $this->payload(['ssh_keys' => 'not a key']))
            ->assertSessionHasErrors('ssh_keys');

        $this->assertDatabaseCount('servers', 0);
    }

    public function test_the_network_model_must_be_allowed_by_the_package()
    {
        $this->package->update(['network_models' => ['routed']]);

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasErrors('network_model');
    }

    public function test_the_create_form_offers_the_apps_each_template_fits()
    {
        $this->syncRecipes();
        $this->offerApps();
        $windows = OsTemplate::factory()->windows()->create();

        $this->get(route('admin.servers.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/servers/Create')
                ->where('apps', fn ($apps) => collect($apps)->firstWhere('slug', 'wireguard')['os_templates'] === [$this->osTemplate->uuid])
                ->where('apps', fn ($apps) => collect($apps)->every(fn (array $app) => ! in_array($windows->uuid, $app['os_templates'], true))));
    }

    public function test_a_server_can_be_created_with_an_app()
    {
        $this->syncRecipes();
        $this->offerApps();

        $this->post(route('admin.servers.store'), $this->payload(['app' => 'openvpn', 'app_inputs' => ['port' => 1195]]))
            ->assertSessionHasNoErrors();

        $installation = Server::query()->sole()->appInstallations()->sole();
        $this->assertSame('openvpn', $installation->recipe->slug);
        $this->assertSame(AppInstallMode::Order, $installation->mode);
        $this->assertSame(AppInstallationStatus::Installing, $installation->status);
        $this->assertSame(['port' => 1195, 'protocol' => 'udp'], $installation->inputs);
    }

    public function test_apps_that_do_not_fit_and_invalid_app_inputs_are_shown_on_the_form()
    {
        $this->syncRecipes();
        $this->offerApps();
        AppRecipe::query()->where('slug', 'docker')->update(['is_active' => false]);

        $this->post(route('admin.servers.store'), $this->payload(['app' => 'docker']))->assertSessionHasErrors('app');
        $this->post(route('admin.servers.store'), $this->payload(['app' => 'openvpn', 'app_inputs' => ['port' => 70000]]))->assertSessionHasErrors('app_inputs.port');
        $this->post(route('admin.servers.store'), $this->payload(['app' => 'no-such-app']))->assertSessionHasErrors('app');

        $this->assertSame(0, Server::query()->count());
    }

    public function test_admins_can_grant_and_revoke_paid_apps()
    {
        $this->syncRecipes();
        $this->offerApps();
        $openvpn = AppRecipe::query()->with('latestVersion')->where('slug', 'openvpn')->firstOrFail();
        $version = $openvpn->latestVersion;
        $this->assertNotNull($version);
        $version->forceFill(['definition' => ['billing' => 'paid'] + $version->definition])->save();
        $this->post(route('admin.servers.store'), $this->payload());
        $server = Server::query()->sole();

        $this->get(route('admin.servers.show', $server))->assertInertia(fn (Assert $page) => $page
            ->where('entitlementOptions', [['value' => 'openvpn', 'label' => 'OpenVPN']])
            ->has('entitlements', 0)
            ->where('appOptions', fn ($apps) => ! collect($apps)->contains('slug', 'openvpn')));

        $this->post(route('admin.servers.app-entitlements', $server), ['app' => 'openvpn', 'reference' => 'INV-7'])->assertSessionHasNoErrors();
        $this->post(route('admin.servers.app-entitlements', $server), ['app' => 'wireguard'])->assertSessionHasErrors('app');

        $entitlement = $server->appEntitlements()->sole();
        $this->assertSame(AppEntitlementSource::Admin, $entitlement->source);
        $this->assertSame($this->admin->id, $entitlement->user_id);

        $this->get(route('admin.servers.show', $server))->assertInertia(fn (Assert $page) => $page
            ->where('entitlementOptions', [])
            ->where('entitlements.0.reference', 'INV-7')
            ->where('entitlements.0.active', true)
            ->where('appOptions', fn ($apps) => collect($apps)->contains('slug', 'openvpn')));

        $this->delete(route('admin.app-entitlements.destroy', $entitlement))->assertRedirect();

        $this->assertNotNull($entitlement->refresh()->revoked_at);
        $this->assertSame(1, AuditLog::query()->where('action', 'app.entitlement_revoked')->count());
    }

    public function test_provisioning_problems_are_shown_on_the_form()
    {
        IpAddress::query()->update(['is_reserved' => true]);

        $this->post(route('admin.servers.store'), $this->payload())->assertSessionHasErrors('server');
    }

    public function test_servers_can_be_suspended_unsuspended_and_deleted()
    {
        $this->post(route('admin.servers.store'), $this->payload());
        $server = Server::query()->sole();

        $this->post(route('admin.servers.suspend', $server), ['reason' => '  Overdue invoice  ']);
        $this->assertSame(ServerStatus::Suspended, $server->refresh()->status);
        $this->assertSame('Overdue invoice', $server->suspension_reason);
        $suspended = AuditLog::query()->where('action', 'server.suspended')->sole();
        $this->assertSame($this->admin->id, $suspended->user_id);
        $this->assertSame('Overdue invoice', $suspended->properties['reason'] ?? null);

        $this->post(route('admin.servers.unsuspend', $server));
        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertNull($server->suspension_reason);
        $this->assertSame($this->admin->id, AuditLog::query()->where('action', 'server.unsuspended')->sole()->user_id);

        // Without a reason.
        $this->post(route('admin.servers.suspend', $server))->assertSessionHasNoErrors();
        $this->assertSame(ServerStatus::Suspended, $server->refresh()->status);
        $this->assertNull($server->suspension_reason);
        $this->post(route('admin.servers.unsuspend', $server));

        $this->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => strtoupper($server->hostname)]);
        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);

        // Deleted servers are hidden unless asked for.
        $this->get(route('admin.servers.index'))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
        $this->get(route('admin.servers.index', ['terminated' => 1]))->assertInertia(fn (Assert $page) => $page->has('servers.data', 1));

        // After the days of Panel settings they leave the list; their page stays.
        config(['proxmotion.provisioning.terminated_listed_days' => 30]);
        $this->travel(29)->days();
        $this->get(route('admin.servers.index', ['terminated' => 1]))->assertInertia(fn (Assert $page) => $page->has('servers.data', 1));
        $this->travel(2)->days();
        $this->get(route('admin.servers.index', ['terminated' => 1]))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
        $this->get(route('admin.servers.index', ['status' => 'terminated']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
        $this->get(route('admin.servers.show', $server))->assertOk();
    }

    public function test_deleting_a_server_returns_to_its_inertia_page_after_a_stats_request()
    {
        Queue::fake([RunServerTask::class]);
        $server = Server::factory()->for($this->node)->create();
        $details = route('admin.servers.show', $server);
        $headers = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
        ];

        $this->withSession(['_previous.url' => route('admin.servers.stats', $server)])
            ->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => $server->hostname], $headers)
            ->assertStatus(303)
            ->assertRedirect($details);

        $this->get($details, $headers)
            ->assertOk()
            ->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'admin/servers/Show')
            ->assertJsonPath('props.server.status', 'terminating');

        $this->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => $server->hostname], $headers)
            ->assertStatus(303)
            ->assertRedirect($details);

        $this->assertSame(TaskType::Terminate, $server->tasks()->sole()->type);
        Queue::assertPushed(RunServerTask::class, 1);
    }

    public function test_deleting_a_server_needs_its_hostname_typed()
    {
        $server = Server::factory()->for($this->node)->create(['hostname' => 'web1.example.com', 'external_id' => 'svc-1']);

        $this->delete(route('admin.servers.destroy', $server))->assertSessionHasErrors('confirm_hostname');
        $this->withSession(['_previous.url' => route('admin.servers.stats', $server)])
            ->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => 'web2.example.com'], [
                'X-Inertia' => 'true',
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->assertStatus(303)
            ->assertRedirect(route('admin.servers.show', $server))
            ->assertSessionHasErrors('confirm_hostname');
        // The billing service ID is not the hostname.
        $this->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => 'svc-1'])->assertSessionHasErrors('confirm_hostname');

        $this->assertSame(ServerStatus::Active, $server->refresh()->status);
        $this->assertSame(0, $server->tasks()->count());

        $this->delete(route('admin.servers.destroy', $server), ['confirm_hostname' => ' web1.example.com '])->assertSessionHasNoErrors();
        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
    }

    public function test_bulk_deletion_validates_the_whole_request_before_queuing_tasks()
    {
        $this->admin->forceFill(['locale' => 'en'])->save();
        $server = Server::factory()->for($this->node)->create();
        $url = route('admin.servers.bulk-terminate');

        $this->post($url, ['servers' => [$server->uuid], 'confirmation' => 'DELETE 2'])
            ->assertSessionHasErrors('confirmation');
        $this->post($url, ['servers' => [$server->uuid, strtoupper($server->uuid)], 'confirmation' => 'I CONFIRM'])
            ->assertSessionHasErrors(['servers.0', 'servers.1']);
        $this->post($url, ['servers' => array_fill(0, 51, $server->uuid), 'confirmation' => 'I CONFIRM'])
            ->assertSessionHasErrors('servers');

        $this->assertSame(0, $server->tasks()->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'server.bulk_termination_requested']);
    }

    public function test_bulk_deletion_reports_queued_and_skipped_servers_independently()
    {
        $this->admin->forceFill(['locale' => 'en'])->save();
        Queue::fake([RunServerTask::class]);
        $ready = Server::factory()->for($this->node)->create();
        $busy = Server::factory()->for($this->node)->create();
        $deleted = Server::factory()->for($this->node)->status(ServerStatus::Terminated)->create();
        $busy->tasks()->forceCreate(['type' => TaskType::Start, 'status' => TaskStatus::Running, 'steps' => []]);
        $missing = (string) Str::uuid();
        $url = route('admin.servers.bulk-terminate');

        $response = $this->from(route('admin.servers.index', ['search' => 'example.com']))->post($url, [
            'servers' => [$ready->uuid, $busy->uuid, $deleted->uuid, $missing],
            'confirmation' => 'I CONFIRM',
        ]);

        $task = $ready->tasks()->sole();
        $response->assertRedirect(route('admin.servers.index', ['search' => 'example.com']))
            ->assertInertiaFlash('bulkTermination', [
                ['uuid' => $ready->uuid, 'hostname' => $ready->hostname, 'task' => $task->uuid, 'reason' => null],
                ['uuid' => $busy->uuid, 'hostname' => $busy->hostname, 'task' => null, 'reason' => 'Another task is still running for this server.'],
                ['uuid' => $deleted->uuid, 'hostname' => $deleted->hostname, 'task' => null, 'reason' => 'This action is not possible while the server is terminated.'],
                ['uuid' => $missing, 'hostname' => null, 'task' => null, 'reason' => 'Server not found.'],
            ]);
        $this->assertSame(TaskType::Terminate, $task->type);
        $this->assertSame($this->admin->id, $task->user_id);
        $this->assertSame(ServerStatus::Terminating, $ready->refresh()->status);
        Queue::assertPushed(RunServerTask::class, 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.termination_requested', 'subject_id' => $ready->id]);
        $this->assertSame(3, AuditLog::query()->where('action', 'server.termination_skipped')->count());

        $this->post($url, ['servers' => [$ready->uuid], 'confirmation' => 'I CONFIRM'])->assertSessionHasNoErrors();
        Queue::assertPushed(RunServerTask::class, 1);
        $this->assertSame(1, $ready->tasks()->count());
    }

    public function test_bulk_deletion_runs_the_existing_termination_pipeline_for_each_vm()
    {
        $this->admin->forceFill(['locale' => 'tr'])->save();
        $first = Server::factory()->for($this->node)->create(['vmid' => 301]);
        $second = Server::factory()->for($this->node)->status(ServerStatus::Suspended)->create(['vmid' => 302]);
        $this->proxmox->addVm($first->vmid, $first->hostname)->addVm($second->vmid, $second->hostname, status: 'stopped');

        // The panel's VMs name their server in their notes from the clone on; a name alone is no proof.
        foreach ([$first, $second] as $server) {
            $this->proxmox->vms[$server->vmid]['config']['description'] = "Managed by Proxmotion. Server {$server->uuid}";
        }

        $this->post(route('admin.servers.bulk-terminate'), [
            'servers' => [$first->uuid, $second->uuid],
            'confirmation' => 'ONAYLIYORUM',
        ])->assertSessionHasNoErrors();

        foreach ([$first, $second] as $server) {
            $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
            $this->assertSame(TaskStatus::Succeeded, $server->tasks()->sole()->status);
            $this->assertArrayNotHasKey($server->vmid, $this->proxmox->vms);
        }
    }

    public function test_actions_are_refused_in_the_wrong_state()
    {
        $server = Server::factory()->for($this->node)->status(ServerStatus::Suspended)->create();

        $this->post(route('admin.servers.suspend', $server));

        $this->assertSame([], $this->proxmox->writes);
        $this->assertSame(0, $server->tasks()->count());
        $this->assertSame(0, AuditLog::query()->count());

        $active = Server::factory()->for($this->node)->status(ServerStatus::Active)->create();
        $this->post(route('admin.servers.unsuspend', $active));
        $this->post(route('admin.servers.suspend', $active), ['reason' => str_repeat('x', 256)])->assertSessionHasErrors('reason');

        $this->assertSame(0, $active->tasks()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_a_suspension_by_the_panel_can_be_taken_over()
    {
        $server = Server::factory()->for($this->node)->status(ServerStatus::Suspended)->create();
        $server->forceFill([
            'suspension_cause' => SuspensionCause::Traffic,
            'suspension_reason' => 'Traffic quota exceeded: 11 GB of 10 GB.',
        ])->save();

        $this->post(route('admin.servers.suspend', $server))->assertSessionHasNoErrors();

        $server->refresh();
        $this->assertSame(ServerStatus::Suspended, $server->status);
        $this->assertNull($server->suspension_cause);
        // Without a new reason, the panel's stays.
        $this->assertSame('Traffic quota exceeded: 11 GB of 10 GB.', $server->suspension_reason);
        $this->assertSame(0, $server->tasks()->count());
        $this->assertSame([], $this->proxmox->writes);
        $this->assertTrue(AuditLog::query()->where('action', 'server.suspended')->sole()->properties['taken_over'] ?? false);
    }

    public function test_a_suspension_is_not_taken_over_while_a_task_runs()
    {
        $server = Server::factory()->for($this->node)->status(ServerStatus::Suspended)->create();
        $server->forceFill(['suspension_cause' => SuspensionCause::Traffic, 'suspension_reason' => 'Traffic quota exceeded: 11 GB of 10 GB.'])->save();
        $unsuspend = new Task;
        $unsuspend->forceFill(['server_id' => $server->id, 'type' => TaskType::Unsuspend, 'status' => TaskStatus::Running, 'input' => ['traffic_period_ended' => true], 'steps' => []])->save();

        $this->post(route('admin.servers.suspend', $server), ['reason' => 'Abuse report'])->assertSessionHasNoErrors();

        $server->refresh();
        $this->assertSame(SuspensionCause::Traffic, $server->suspension_cause);
        $this->assertSame('Traffic quota exceeded: 11 GB of 10 GB.', $server->suspension_reason);
        $this->assertSame(0, AuditLog::query()->where('action', 'server.suspended')->count());
    }

    public function test_servers_can_be_searched_by_hostname_address_billing_id_and_vmid()
    {
        $web = Server::factory()->for($this->node)->create(['hostname' => 'web1.example.com', 'vmid' => 4242]);
        $billed = Server::factory()->for($this->node)->create(['hostname' => 'db.example.com', 'external_id' => 'svc-77']);
        $addressed = Server::factory()->for($this->node)->create(['hostname' => 'mail.example.com']);
        IpAddress::query()->where('address', '203.0.113.5')->update(['server_id' => $addressed->id]);

        $found = fn (string $search) => fn (Assert $page) => $page->where('search', $search)->has('servers.data', 1);

        $this->get(route('admin.servers.index', ['search' => 'web1']))->assertInertia($found('web1'));
        $this->get(route('admin.servers.index', ['search' => 'svc-77']))->assertInertia(fn (Assert $page) => $page->where('servers.data.0.uuid', $billed->uuid));
        $this->get(route('admin.servers.index', ['search' => '203.0.113.5']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 1)->where('servers.data.0.uuid', $addressed->uuid));
        $this->get(route('admin.servers.index', ['search' => '4242']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 1)->where('servers.data.0.uuid', $web->uuid));

        // Wildcards and quotes are matched as text.
        $this->get(route('admin.servers.index', ['search' => '%']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
        $this->get(route('admin.servers.index', ['search' => '_']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
        $this->get(route('admin.servers.index', ['search' => "' or 1=1 --"]))->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
    }

    public function test_servers_can_be_listed_by_status()
    {
        Server::factory()->for($this->node)->status(ServerStatus::Active)->create();
        $suspended = Server::factory()->for($this->node)->status(ServerStatus::Suspended)->create();
        Server::factory()->for($this->node)->status(ServerStatus::Terminated)->create();

        $this->get(route('admin.servers.index', ['status' => 'suspended']))->assertInertia(fn (Assert $page) => $page
            ->where('status', 'suspended')
            ->has('servers.data', 1)
            ->where('servers.data.0.uuid', $suspended->uuid));

        // Deleted servers can be chosen as a status too; unknown statuses list every server still in use.
        $this->get(route('admin.servers.index', ['status' => 'terminated']))->assertInertia(fn (Assert $page) => $page->has('servers.data', 1));
        $this->get(route('admin.servers.index', ['status' => 'bogus']))->assertInertia(fn (Assert $page) => $page
            ->where('status', null)
            ->has('servers.data', 2));
    }

    public function test_resources_in_use_cannot_be_deleted()
    {
        $this->post(route('admin.servers.store'), $this->payload());
        $address = IpAddress::query()->whereNotNull('server_id')->sole();

        $this->delete(route('admin.clusters.destroy', $this->cluster));
        $this->delete(route('admin.packages.destroy', $this->package));
        $this->delete(route('admin.ip-pools.destroy', $this->ipv4Pool));
        $this->delete(route('admin.ip-addresses.destroy', $address));

        $this->assertModelExists($this->cluster);
        $this->assertModelExists($this->package);
        $this->assertModelExists($this->ipv4Pool);
        $this->assertModelExists($address);
    }

    public function test_existing_vms_in_the_pool_can_be_adopted_without_touching_proxmox()
    {
        $this->proxmox->addVm(250, 'legacy-web', pool: 'proxmotion');
        $this->proxmox->addVm(251, 'not-in-pool', pool: null);
        $address = IpAddress::query()->where('address', '203.0.113.5')->sole();

        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('candidates', 1)
                ->where('candidates.0.vmid', 250)
                // Outside the pool: not even listed (docs/adr/0071).
                ->missing('outside'));

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 250,
            'package' => $this->package->uuid,
            'network_model' => 'bridged',
            'addresses' => [$address->id],
        ])->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertSame(ServerOrigin::Adopted, $server->origin);
        $this->assertSame(ServerStatus::Active, $server->status);
        $this->assertSame('legacy-web', $server->hostname);
        $this->assertSame(2048, $server->memory_mib);
        $this->assertTrue($address->refresh()->server?->is($server));
        $this->assertSame([], $this->proxmox->writes, 'Adoption must not change anything on Proxmox.');

        // It is no longer offered for adoption.
        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page->has('candidates', 0));
    }

    public function test_a_vm_outside_the_pool_is_never_listed_or_adopted_until_it_is_moved_into_the_pool_on_proxmox()
    {
        $this->proxmox->addVm(251, 'not-in-pool', pool: null);
        $this->proxmox->addVm(252, 'other-pool', pool: 'someone-else');

        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page->has('candidates', 0)->missing('outside'));

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 251,
            'network_model' => 'bridged',
        ])->assertSessionHasErrors('vmid');
        $this->assertSame(0, Server::query()->count());
        // The panel no longer offers to move a VM into the pool.
        $this->assertFalse(Route::has('admin.servers.adopt.pool'));

        // An administrator puts it into the pool in Proxmox: it is offered at the next look.
        $this->proxmox->vms[251]['pool'] = 'proxmotion';
        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page->has('candidates', 1)->where('candidates.0.vmid', 251));
        $this->assertSame([], $this->proxmox->writes);
    }

    public function test_an_adopted_vm_takes_its_system_password_and_addresses_as_chosen()
    {
        $this->proxmox->addVm(250, 'legacy-web');
        $first = IpAddress::query()->where('address', '203.0.113.5')->sole();
        $second = IpAddress::query()->where('address', '203.0.113.6')->sole();

        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('osTemplates.0.value', $this->osTemplate->uuid)
                ->where('addresses.0.pool', $this->ipv4Pool->name)
                ->where('addresses.0.network_model', 'bridged'));

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 250,
            'network_model' => 'bridged',
            'os_template' => $this->osTemplate->uuid,
            'root_password' => 'old-one',
            // The first one chosen is the primary one, whatever its place in the pool.
            'addresses' => [$second->id, $first->id],
        ])->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertTrue($server->osTemplate?->is($this->osTemplate));
        $this->assertSame('old-one', $server->root_password);
        $this->assertTrue($server->root_password_unverified);
        $this->assertFalse($server->root_password_unrevealed, 'The billing system is not handed a password nobody checked.');
        $this->assertTrue($second->refresh()->is_primary);
        $this->assertFalse($first->refresh()->is_primary);
        $this->assertSame([], $this->proxmox->writes, 'Adoption must not change anything on Proxmox.');
        $this->assertStringNotContainsString('old-one', (string) AuditLog::query()->get()->toJson());
        $this->get(route('admin.servers.show', $server))
            ->assertInertia(fn (Assert $page) => $page->where('server.has_password', true)->where('server.password_unverified', true));

        // A password the panel sets is known to be right.
        $server->forceFill(['root_password' => 'set-by-the-panel'])->save();
        $this->assertFalse($server->refresh()->root_password_unverified);
    }

    public function test_an_adopted_windows_vm_is_never_taken_for_linux()
    {
        $this->proxmox->addVm(250, 'legacy-windows');
        $this->proxmox->vms[250]['config']['ostype'] = 'win11';
        $adopt = fn (array $fields) => $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid, 'vmid' => 250, 'network_model' => 'bridged', ...$fields,
        ]);

        // A Linux template does not fit it.
        $adopt(['os_template' => $this->osTemplate->uuid])->assertSessionHasErrors('vmid');
        $this->assertDatabaseCount('servers', 0);

        // Without a template the panel still knows that it runs Windows.
        $adopt([])->assertSessionHasNoErrors();
        $server = Server::query()->sole();
        $this->assertNull($server->os_template_id);
        $this->assertSame(OsPlatform::Windows, app(GuestScripts::class)->platform($server));
    }

    public function test_locked_vms_and_vms_without_a_disk_cannot_be_adopted()
    {
        // What an unfinished clone leaves: locked, with no boot disk yet.
        $this->proxmox->addVm(252, 'half-clone');
        $this->proxmox->vms[252]['config']['lock'] = 'clone';
        unset($this->proxmox->vms[252]['config']['scsi0']);
        $this->proxmox->addVm(253, 'no-disk');
        unset($this->proxmox->vms[253]['config']['scsi0']);

        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('candidates', fn ($candidates) => collect($candidates)->firstWhere('vmid', 252)['lock'] === 'clone'
                    && collect($candidates)->firstWhere('vmid', 253)['lock'] === null));

        foreach ([252, 253] as $vmid) {
            $this->post(route('admin.servers.adopt.store'), [
                'cluster' => $this->cluster->uuid,
                'vmid' => $vmid,
                'package' => $this->package->uuid,
                'network_model' => 'bridged',
            ])->assertSessionHasErrors('vmid');
        }

        $this->assertDatabaseCount('servers', 0);
    }

    public function test_adoption_never_hands_out_protected_or_mismatched_addresses()
    {
        $this->proxmox->addVm(250, 'legacy-web', pool: 'proxmotion');
        // The node's own address, learned by the sync after the pool's addresses were generated.
        $this->node->bridges()->where('name', 'vmbr0')->update(['cidr' => '203.0.113.5/29']);
        $nodeAddress = IpAddress::query()->where('address', '203.0.113.5')->sole();
        $gateway = new IpAddress;
        $gateway->forceFill(['ip_pool_id' => $this->ipv4Pool->id, 'address' => '203.0.113.1', 'is_reserved' => false])->save();
        $routed = IpPool::factory()->for($this->location)->create(['network' => '198.51.100.0/29', 'gateway' => '198.51.100.1', 'network_model' => NetworkModel::Routed, 'bridge' => 'vmbr0']);
        app(GenerateIpAddresses::class)->handle($routed);
        $routedAddress = IpAddress::query()->where('address', '198.51.100.2')->sole();
        $vlan = IpPool::factory()->for($this->location)->create(['network' => '192.0.2.0/29', 'gateway' => '192.0.2.1', 'network_model' => NetworkModel::Bridged, 'bridge' => 'vmbr0', 'vlan_tag' => 20]);
        app(GenerateIpAddresses::class)->handle($vlan);
        $free = IpAddress::query()->where('address', '203.0.113.2')->sole();
        $otherVlan = IpAddress::query()->where('address', '192.0.2.2')->sole();

        // Not offered on the page.
        $this->get(route('admin.servers.adopt', ['cluster' => $this->cluster->uuid]))
            ->assertInertia(fn (Assert $page) => $page->where('addresses', fn ($addresses) => ! collect($addresses)->pluck('label')->intersect(['203.0.113.1', '203.0.113.5'])->count()));

        $refused = [
            'gateway' => ['network_model' => 'bridged', 'addresses' => [$gateway->id]],
            'node address' => ['network_model' => 'bridged', 'addresses' => [$nodeAddress->id]],
            'other network model' => ['network_model' => 'bridged', 'addresses' => [$routedAddress->id]],
            'two segments' => ['network_model' => 'bridged', 'addresses' => [$free->id, $otherVlan->id]],
            'nat' => ['network_model' => 'nat', 'addresses' => []],
        ];

        foreach ($refused as $case => $fields) {
            $this->post(route('admin.servers.adopt.store'), [
                'cluster' => $this->cluster->uuid,
                'vmid' => 250,
                'package' => $this->package->uuid,
                ...$fields,
            ])->assertSessionHasErrors();
            $this->assertDatabaseCount('servers', 0);
        }

        $this->assertNull($gateway->refresh()->server_id);
        $this->assertNull($nodeAddress->refresh()->server_id);
    }

    public function test_vms_outside_the_pool_cannot_be_adopted()
    {
        $this->proxmox->addVm(251, 'not-in-pool', pool: null);

        $this->post(route('admin.servers.adopt.store'), [
            'cluster' => $this->cluster->uuid,
            'vmid' => 251,
            'package' => $this->package->uuid,
            'network_model' => 'bridged',
        ])->assertSessionHasErrors('vmid');

        $this->assertDatabaseCount('servers', 0);
    }

    public function test_permission_check_lists_missing_privileges()
    {
        $this->proxmox->permissions = [
            '/' => ['Sys.Audit', 'Datastore.Audit', 'VM.Audit'],
            '/pool/proxmotion' => ['VM.Audit', 'VM.Allocate', 'VM.Clone', 'VM.PowerMgmt', 'VM.Console', 'VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.Disk', 'VM.Config.Network', 'VM.Config.Cloudinit', 'VM.Config.Options', 'VM.Migrate', 'VM.Snapshot', 'VM.Snapshot.Rollback', 'VM.Backup', 'VM.GuestAgent.Unrestricted'],
            '/storage' => ['Datastore.AllocateSpace'],
        ];

        $this->post(route('admin.clusters.permissions', $this->cluster));

        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck.0.missing', [])
                ->where('permissionCheck.1.missing', ['Pool.Allocate', 'Pool.Audit'])
                // An ACL on /storage replaces Datastore.Audit from /: no storage would be listed.
                ->where('permissionCheck.2.path', '/storage')
                ->where('permissionCheck.2.missing', ['Datastore.Audit'])
                ->where('permissionCheck.3.path', '/sdn/zones/localnetwork')
                ->where('permissionCheck.3.missing', ['SDN.Use'])
                ->where('permissionCheck.4.path', '/vms')
                ->where('permissionCheck.4.excess', [])
                // The template isn't clonable (e.g. not in the pool).
                ->where('permissionCheck.5.path', '/vms/9000')
                ->where('permissionCheck.5.missing', ['VM.Audit', 'VM.Clone']));
    }

    public function test_permission_check_asks_for_the_guest_agent_privilege_of_the_proxmox_version()
    {
        $this->post(route('admin.clusters.permissions', $this->cluster));
        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck.1.missing', fn ($missing) => in_array('VM.GuestAgent.Unrestricted', [...$missing], true)));

        $this->cluster->forceFill(['pve_version' => '8.4.1'])->save();

        $this->post(route('admin.clusters.permissions', $this->cluster));
        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck.1.missing', fn ($missing) => in_array('VM.Monitor', [...$missing], true)
                    && ! in_array('VM.GuestAgent.Unrestricted', [...$missing], true)));
    }

    public function test_permission_check_ignores_templates_the_panel_does_not_use()
    {
        // A template on the cluster that no OS template is mapped to (e.g. outside the pool).
        ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id,
            'node_id' => $this->node->id,
            'vmid' => 9100,
            'name' => 'someone-elses-template',
        ]);

        $this->post(route('admin.clusters.permissions', $this->cluster));

        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck', fn ($checks) => collect($checks)->pluck('path')->contains('/vms/9000')
                    && ! collect($checks)->pluck('path')->contains('/vms/9100')));
    }

    public function test_permission_check_flags_root_equivalent_tokens()
    {
        $everything = ['Sys.Audit', 'Datastore.Audit', 'VM.Audit', 'Permissions.Modify', 'Sys.Modify', 'VM.Allocate', 'VM.PowerMgmt', 'VM.Config.Disk'];
        $this->proxmox->permissions = ['/' => $everything, '/vms' => $everything];

        $this->post(route('admin.clusters.permissions', $this->cluster));

        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck.0.excess', ['Permissions.Modify', 'Sys.Modify'])
                // Every VM right on /vms reaches the guests outside the pool (docs/adr/0071 §3).
                ->where('permissionCheck.4.excess', ['VM.Audit', 'VM.Allocate', 'VM.PowerMgmt', 'VM.Config.Disk']));
    }

    public function test_privileges_reported_without_propagation_still_count()
    {
        // Proxmox reports a VM's pool-inherited privileges with propagate = 0 (seen on PVE 9.2.2).
        $this->proxmox->unpropagatedPermissions = [
            '/vms/9000' => ['VM.Audit', 'VM.Clone'],
            '/' => ['Sys.Modify'],
        ];

        $this->post(route('admin.clusters.permissions', $this->cluster));

        $this->get(route('admin.clusters.show', $this->cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionCheck.0.path', '/')
                ->where('permissionCheck.0.excess', ['Sys.Modify'])
                ->where('permissionCheck.5.path', '/vms/9000')
                ->where('permissionCheck.5.missing', []));
    }

    public function test_admins_can_create_administrators()
    {
        $this->post(route('admin.users.store'), [
            'name' => 'Ayşe Yılmaz',
            'email' => 'ayse@example.com',
            'password' => 'a-strong-password',
        ])->assertRedirect(route('admin.users.index'));

        $user = User::query()->where('email', 'ayse@example.com')->sole();
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication(), 'They set up 2FA themselves before any admin page opens.');
        $this->assertSame('user.created', AuditLog::query()->sole()->action);
    }

    public function test_entered_ssh_keys_are_added_once()
    {
        $this->post(route('admin.servers.store'), $this->payload(['ssh_keys' => PublicKeyTest::RSA."\n".PublicKeyTest::ED25519."\n".PublicKeyTest::RSA]));

        $this->assertSame(implode("\n", [PublicKeyTest::RSA, PublicKeyTest::ED25519]), Server::query()->sole()->ssh_keys);
    }

    public function test_billing_ids_are_stored_and_service_ids_are_unique_per_billing_system()
    {
        $whmcs = BillingSystem::factory()->create();
        $wisecp = BillingSystem::factory()->create();

        $this->post(route('admin.servers.store'), $this->payload(['billing_system' => $whmcs->uuid, 'external_id' => ' 1001 ', 'external_client_id' => '42']))
            ->assertSessionHasNoErrors();

        $server = Server::query()->sole();
        $this->assertSame($whmcs->id, $server->billing_system_id);
        $this->assertSame('1001', $server->external_id);
        $this->assertSame('42', $server->external_client_id);

        $this->post(route('admin.servers.store'), $this->payload(['hostname' => 'web2.example.com', 'billing_system' => $whmcs->uuid, 'external_id' => '1001']))
            ->assertSessionHasErrors('external_id');

        // The same service id in another billing system is a different service.
        $this->post(route('admin.servers.store'), $this->payload(['hostname' => 'web3.example.com', 'billing_system' => $wisecp->uuid, 'external_id' => '1001']))
            ->assertSessionHasNoErrors();
    }

    public function test_billing_ids_need_a_billing_system()
    {
        $this->post(route('admin.servers.store'), $this->payload(['external_id' => '1001']))
            ->assertSessionHasErrors('billing_system');

        $this->post(route('admin.servers.store'), $this->payload(['billing_system' => 'unknown']))
            ->assertSessionHasErrors('billing_system');

        $this->assertDatabaseCount('servers', 0);
    }

    public function test_weak_or_obsolete_ssh_keys_are_refused()
    {
        $dss = 'ssh-dss '.base64_encode(pack('N', 7).'ssh-dss'.pack('N', 1).'x');

        $this->post(route('admin.servers.store'), $this->payload(['ssh_keys' => $dss]))
            ->assertSessionHasErrors('ssh_keys');
    }

    public function test_retrying_a_failed_delete_deletes_again()
    {
        $server = Server::factory()->for($this->node)->status(ServerStatus::Error)->create(['vmid' => 4242]);
        $failed = new Task;
        $failed->forceFill(['server_id' => $server->id, 'type' => TaskType::Terminate, 'status' => TaskStatus::Failed, 'steps' => []])->save();

        $this->post(route('admin.servers.retry', $server));

        $this->assertSame(TaskType::Terminate, Task::query()->latest('id')->firstOrFail()->type);
        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
    }

    public function test_a_server_left_busy_by_a_failed_task_can_be_retried()
    {
        $server = Server::factory()->for($this->node)->status(ServerStatus::Terminating)->create(['vmid' => 4242]);
        $task = new Task;
        $task->forceFill(['server_id' => $server->id, 'type' => TaskType::Terminate, 'status' => TaskStatus::Running, 'started_at' => now(), 'steps' => []])->save();

        // Still running: nothing to retry.
        $this->get(route('admin.servers.show', $server))->assertInertia(fn (Assert $page) => $page->where('server.can_retry', false));
        $this->post(route('admin.servers.retry', $server));
        $this->assertSame(1, $server->tasks()->count());

        // The task ended without updating the server.
        $task->forceFill(['status' => TaskStatus::Failed])->save();

        $this->get(route('admin.servers.show', $server))->assertInertia(fn (Assert $page) => $page->where('server.can_retry', true));
        $this->post(route('admin.servers.retry', $server));

        $this->assertSame(TaskType::Terminate, Task::query()->latest('id')->firstOrFail()->type);
        $this->assertSame(ServerStatus::Terminated, $server->refresh()->status);
    }

    public function test_cluster_resource_pool_is_validated()
    {
        $this->put(route('admin.clusters.update', Cluster::query()->sole()), [
            'location' => $this->location->uuid,
            'name' => 'x',
            'hosts' => ['pve1.example.com'],
            'port' => 8006,
            'token_id' => 'proxmotion@pve!panel',
            'verify_tls' => true,
            'resource_pool' => 'not a pool!',
            'is_active' => true,
        ])->assertSessionHasErrors('resource_pool');
    }
}
