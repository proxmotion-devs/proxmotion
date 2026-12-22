<?php

namespace Tests\Feature\Provisioning;

use App\Domain\Networking\GenerateIpAddresses;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\Cluster;
use App\Models\ErrorGroup;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\ProvisioningBatch;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\BulkProvisioning;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class BulkProvisioningTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->buildInfrastructure();
        $this->location->update(['hostname_template' => 'ip-{ip}.example.com']);
        (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->actingAs(User::factory()->withTwoFactor()->create());
    }

    public function test_duplicate_submissions_return_one_batch_and_creation_stays_in_the_queue(): void
    {
        $input = $this->input();

        $response = $this->post(route('admin.server-batches.store'), $input)->assertRedirect();
        $this->post(route('admin.server-batches.store'), $input)->assertRedirect($response->headers->get('Location'));

        $batch = ProvisioningBatch::query()->sole();
        $this->assertSame(2, $batch->items()->count());
        $this->assertDatabaseCount('servers', 0);

        $this->get(route('admin.server-batches.create'))->assertInertia(fn (Assert $page) => $page
            ->where('recent.0.quantity', 2));

        $this->get(route('admin.server-batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->component('admin/servers/bulk/Show')
            ->has('items', 2)
            ->where('items.0.status', 'pending'));
    }

    public function test_custom_batch_previews_and_reserves_the_same_resources_for_each_server(): void
    {
        $this->ipv4Pool->addresses()->whereNotIn('address', ['203.0.113.2', '203.0.113.3', '203.0.113.4', '203.0.113.5'])
            ->update(['is_reserved' => true]);
        $input = [...$this->input(), 'resource_mode' => 'custom', 'cpu_cores' => 2,
            'memory_mib' => 768, 'disk_gib' => 8, 'ipv4_count' => 2, 'ipv6_count' => 0];
        unset($input['package']);

        $this->getJson(route('admin.server-batches.preview', $input))
            ->assertOk()->assertJsonPath('ipv4Fits', 2)->assertJsonPath('placementProblem', null);
        $this->assertDatabaseCount('servers', 0);
        $this->post(route('admin.server-batches.store'), $input)->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $provisioning = app(BulkProvisioning::class);
        $provisioning->advance($batch);
        $provisioning->advance($batch);

        $servers = Server::query()->get();
        $this->assertCount(2, $servers);
        foreach ($servers as $server) {
            $this->assertNull($server->package_id);
            $this->assertSame(2, $server->cpu_cores);
            $this->assertSame(768, $server->memory_mib);
            $this->assertSame(8192, $server->disk_mib);
            $this->assertSame(2, $server->ipAddresses()->count());
        }

        $this->get(route('admin.server-batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->where('batch.newBatchUrl', fn (string $url) => str_contains($url, 'resource_mode=custom')
                && str_contains($url, 'memory_mib=768')));
    }

    public function test_invalid_custom_resources_are_rejected_in_preview_and_submission(): void
    {
        $input = [...$this->input(), 'resource_mode' => 'custom', 'cpu_cores' => 0,
            'memory_mib' => 768, 'disk_gib' => 8, 'ipv4_count' => 0, 'ipv6_count' => 0];
        unset($input['package']);

        $this->getJson(route('admin.server-batches.preview', $input))
            ->assertUnprocessable()->assertJsonValidationErrors('cpu_cores');

        $this->postJson(route('admin.server-batches.store'), [...$input, 'cpu_cores' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('ipv4_count');

        $this->assertDatabaseCount('provisioning_batches', 0);
    }

    public function test_locations_with_missing_templates_are_visible_and_disabled(): void
    {
        $this->location->update(['name' => 'Primary']);
        Location::factory()->create(['name' => 'Alternate', 'hostname_template' => null]);

        $this->get(route('admin.server-batches.create'))->assertInertia(fn (Assert $page) => $page
            ->where('locations.0.label', 'Alternate')
            ->where('locations.0.disabled', true)
            ->where('locations.1.label', 'Primary')
            ->where('locations.1.disabled', false));
    }

    public function test_preview_counts_available_addresses_without_reserving_them(): void
    {
        $this->ipv4Pool->addresses()->whereNotIn('address', ['203.0.113.2', '203.0.113.3', '203.0.113.4'])
            ->update(['is_reserved' => true]);

        $this->getJson(route('admin.server-batches.preview', [...$this->input(), 'quantity' => 4]))
            ->assertOk()->assertJsonPath('ipv4Free', 3)->assertJsonPath('ipv4Fits', 3)->assertJsonPath('placementProblem', null);
        $this->assertDatabaseCount('servers', 0);
        $this->assertDatabaseCount('provisioning_batches', 0);
        $this->assertSame(0, $this->ipv4Pool->addresses()->whereNotNull('server_id')->count());

        $this->node->update(['is_maintenance' => true]);
        $this->getJson(route('admin.server-batches.preview', $this->input()))
            ->assertOk()->assertJsonPath('placementProblem', 'No node in this location has enough free capacity for this server.');
    }

    public function test_preview_counts_ipv6_inside_the_pool_without_creating_address_records(): void
    {
        $pool = $this->addIpv6Pool();
        $pool->update(['network' => '2001:db8:100::/126']);
        $this->package->update(['ipv6_count' => 1]);

        $this->getJson(route('admin.server-batches.preview', [...$this->input(), 'quantity' => 4]))
            ->assertOk()->assertJsonPath('ipv6Free', 2)->assertJsonPath('ipv6Fits', 2);
        $this->assertSame(0, $pool->addresses()->count());
    }

    public function test_changed_package_requires_a_new_batch(): void
    {
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $this->package->update(['cpu_cores' => 3]);
        app(BulkProvisioning::class)->advance($batch);

        $this->get(route('admin.server-batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.canRetry', false)->where('items.0.configurationChanged', true)
            ->where('batch.newBatchUrl', fn (string $url) => str_contains($url, $this->package->uuid)));
        $this->post(route('admin.server-batches.retry', [$batch, 1]))->assertRedirect();
        $this->assertSame(BulkProvisioning::CONFIGURATION_CHANGED, $batch->items()->where('position', 1)->sole()->error);
    }

    public function test_one_row_can_succeed_while_another_runs_out_of_addresses_and_can_be_retried(): void
    {
        $reserved = IpAddress::query()->where('address', '203.0.113.3')->sole();
        $this->ipv4Pool->addresses()->where('address', '!=', '203.0.113.2')->update(['is_reserved' => true]);

        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $provisioning = app(BulkProvisioning::class);

        $provisioning->advance($batch);
        $provisioning->advance($batch);

        $this->get(route('admin.server-batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.status', 'succeeded')
            ->where('items.0.server.hostname', 'ip-203-0-113-2.example.com')
            ->where('items.1.status', 'failed')
            ->where('items.1.canRetry', true)
            ->where('items.1.error', 'No free IPv4 addresses are left in this location for the chosen network model.'));

        $error = ErrorGroup::query()->where('source', 'bulk_order')->sole();
        $this->assertNull($error->recovered_at);
        $reserved->refresh()->forceFill(['is_reserved' => false])->save();
        $this->post(route('admin.server-batches.retry', [$batch, 2]))->assertRedirect();
        $provisioning->advance($batch);
        $this->assertNotNull($error->refresh()->recovered_at);

        $servers = Server::query()->orderBy('id')->get();
        $this->assertCount(2, $servers);
        $this->assertNotSame($servers[0]->root_password, $servers[1]->root_password);
        $this->assertSame('ip-203-0-113-3.example.com', $servers[1]->hostname);
        $this->assertSame(TaskStatus::Succeeded, $batch->items()->where('position', 2)->sole()->task?->status);
    }

    public function test_an_active_batch_blocks_other_bulk_creates_on_the_same_cluster_and_queued_tasks_are_republished(): void
    {
        Bus::fake([RunServerTask::class]);
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        [$first, $second] = ProvisioningBatch::query()->orderBy('id')->get()->all();
        $provisioning = app(BulkProvisioning::class);

        $provisioning->advance($first);
        $provisioning->advance($second);
        $this->assertDatabaseCount('servers', 1);
        $this->assertTrue($second->items()->where('position', 1)->sole()->waiting_for_cluster);

        $task = $first->items()->where('position', 1)->sole()->task;
        $this->assertNotNull($task);
        $this->assertSame(TaskStatus::Queued, $task->status);
        $task->forceFill(['created_at' => now()->subMinutes(2)])->save();

        $dispatches = Bus::dispatched(RunServerTask::class)->count();
        $provisioning->advance($first);
        $provisioning->advance($first);
        Bus::assertDispatchedTimes(RunServerTask::class, $dispatches + 1);
        $this->assertDatabaseCount('servers', 1);

        $task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $provisioning->advance($second);
        $this->assertDatabaseCount('servers', 2);
    }

    public function test_a_free_cluster_is_used_and_duplicate_generated_names_roll_back(): void
    {
        Bus::fake([RunServerTask::class]);
        $firstCluster = $this->cluster;
        $this->cluster = Cluster::factory()->for($this->location)->create([
            'hosts' => ['pve2.example.com'], 'resource_pool' => 'proxmotion',
        ]);
        $node = $this->addNode('pve2', 32);
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $node->id, 'vmid' => 9000, 'name' => 'ubuntu',
        ]));
        FakeProxmoxCluster::installAll([
            'pve1.example.com' => (new FakeProxmoxCluster)->addTemplate(9000),
            'pve2.example.com' => (new FakeProxmoxCluster)->addTemplate(9000, 'pve2'),
        ]);
        $this->location->update(['hostname_template' => 'vps-{vmid}']);

        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        [$first, $second] = ProvisioningBatch::query()->orderBy('id')->get()->all();
        $provisioning = app(BulkProvisioning::class);
        $provisioning->advance($first);
        $provisioning->advance($second);

        $this->assertSame($firstCluster->id, Server::query()->sole()->cluster_id);
        $this->assertSame('The hostname :hostname is already in use in this location.', $second->items()->where('position', 1)->sole()->error);
        $this->assertSame(1, $this->ipv4Pool->addresses()->whereNotNull('server_id')->count());
        $this->assertSame(1, $this->ipv4Pool->addresses()->whereNotNull('ptr')->count());

        $this->location->update(['hostname_template' => 'vps-{ip}']);
        $provisioning->advance($second);
        $this->assertSame($this->cluster->id, $second->items()->where('position', 2)->sole()->server?->cluster_id);
    }

    public function test_the_scheduler_processes_waiting_batches_and_recovers_a_lost_running_task(): void
    {
        Bus::fake([RunServerTask::class]);
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $event = collect(Schedule::events())->sole(fn ($event) => $event->description === 'servers:advance-bulk');

        $event->run(app());
        $task = $batch->items()->where('position', 1)->sole()->task;
        $this->assertNotNull($task);
        $task->forceFill([
            'status' => TaskStatus::Running,
            'heartbeat_at' => now()->subSeconds(RunServerTask::TIMEOUT + 1),
        ])->save();

        $event->run(app());
        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $event->run(app());
        $this->assertDatabaseCount('servers', 2);
    }

    public function test_preview_stops_at_the_first_incompatible_pool_and_reports_other_placeable_addresses(): void
    {
        $this->ipv4Pool->addresses()->where('address', '!=', '203.0.113.2')->update(['is_reserved' => true]);
        foreach ([['198.51.100.0/28', '198.51.100.1', 'vmbr9'], ['192.0.2.0/28', '192.0.2.1', 'vmbr0']] as [$network, $gateway, $bridge]) {
            $pool = IpPool::factory()->for($this->location)->create(compact('network', 'gateway', 'bridge'));
            app(GenerateIpAddresses::class)->handle($pool);
        }

        $this->getJson(route('admin.server-batches.preview', [...$this->input(), 'quantity' => 4]))
            ->assertOk()->assertJsonPath('ipv4Free', 27)->assertJsonPath('ipv4Placeable', 14)
            ->assertJsonPath('ipv4Fits', 1)->assertJsonPath('placementProblem', 'No node in this location has enough free capacity for this server.');
        $this->assertDatabaseCount('servers', 0);

        $this->package->update(['ipv4_count' => 2]);
        $this->getJson(route('admin.server-batches.preview', $this->input()))
            ->assertOk()->assertJsonPath('ipv4Fits', 0);

        $this->package->update(['ipv4_count' => 1]);
        $this->ipv4Pool->addresses()->where('address', '203.0.113.3')->update(['is_reserved' => false]);
        $this->getJson(route('admin.server-batches.preview', $this->input()))
            ->assertOk()->assertJsonPath('ipv4Fits', 2)->assertJsonPath('placementProblem', null);
    }

    public function test_unexpected_errors_use_a_bounded_retry_and_then_allow_the_next_row(): void
    {
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $configuration = $batch->configuration;
        $batch->forceFill(['configuration' => [...$configuration, 'network_model' => 'invalid']])->save();
        $service = app(BulkProvisioning::class);
        $service->advance($batch);
        $service->advance($batch);
        $this->assertSame(1, $batch->items()->where('position', 1)->sole()->attempts);
        $this->assertSame(0, $batch->items()->where('position', 2)->sole()->attempts);

        $this->travel(16)->seconds();
        $service->advance($batch);
        $this->travel(31)->seconds();
        $service->advance($batch);
        $this->assertSame('Could not reserve resources after three attempts.', $batch->items()->where('position', 1)->sole()->error);

        $batch->forceFill(['configuration' => $configuration])->save();
        $service->advance($batch);
        $this->assertSame(TaskStatus::Succeeded, $batch->items()->where('position', 2)->sole()->task?->status);
        $this->assertDatabaseCount('servers', 1);
    }

    public function test_latest_creation_task_updates_bulk_results_without_hiding_the_original(): void
    {
        Bus::fake([RunServerTask::class]);
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        app(BulkProvisioning::class)->advance($batch);
        $item = $batch->items()->where('position', 1)->sole();
        $item->task->forceFill(['status' => TaskStatus::Failed, 'error' => 'Initial setup failed'])->save();

        $url = route('admin.server-batches.show', $batch);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('items.0.status', 'failed')->where('items.0.error', 'Initial setup failed'));
        $retry = app(TaskRunner::class)->start($item->server, TaskType::Create);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('items.0.status', 'queued'));
        $retry->forceFill(['status' => TaskStatus::Succeeded])->save();
        app(TaskRunner::class)->start($item->server, TaskType::Start);

        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('items.0.status', 'succeeded')->where('items.0.error', null));
        $this->assertSame('Initial setup failed', $item->task->refresh()->error);
    }

    public function test_running_task_without_heartbeat_is_failed_after_timeout(): void
    {
        Bus::fake([RunServerTask::class]);
        $this->post(route('admin.server-batches.store'), $this->input())->assertRedirect();
        $batch = ProvisioningBatch::query()->sole();
        $service = app(BulkProvisioning::class);
        $service->advance($batch);

        $item = $batch->items()->where('position', 1)->sole();
        $task = $item->task;
        $stale = now()->subSeconds(RunServerTask::TIMEOUT + 10);
        $task->forceFill([
            'status' => TaskStatus::Running,
            'heartbeat_at' => null,
            'started_at' => $stale,
            'created_at' => $stale,
        ])->save();

        $service->advance($batch);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame('The installation worker stopped reporting progress.', $task->error);
    }

    /** @return array<string, int|string> */
    private function input(): array
    {
        return [
            'request_uuid' => (string) Str::uuid(),
            'location' => $this->location->uuid,
            'package' => $this->package->uuid,
            'os_template' => $this->osTemplate->uuid,
            'network_model' => 'bridged',
            'quantity' => 2,
        ];
    }
}
