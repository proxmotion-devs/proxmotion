<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Apps\RecipeEditor;
use App\Enums\AppInstallationStatus;
use App\Models\AppRecipe;
use App\Models\CapacitySample;
use App\Models\ContainerArchive;
use App\Models\CustomScript;
use App\Models\GuestScriptLog;
use App\Models\Node;
use App\Models\ProvisioningBatch;
use App\Models\Role;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\BulkProvisioning;
use App\Provisioning\ServerCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/** Pages and queued work that reach servers of nodes an administrator does not see (docs/adr/0067 §2). */
class ScopedPagesTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Node $visible;

    private User $owner;

    private User $limited;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->visible = $this->addNode('pve2');
        $this->owner = User::factory()->withTwoFactor()->create();
        $this->limited = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);
        foreach ([[AccessScope::LOCATION, $this->location->id, AccessScope::INCLUDE], [AccessScope::NODE, $this->node->id, AccessScope::EXCLUDE]] as [$type, $id, $effect]) {
            DB::table('user_scopes')->insert(['user_id' => $this->limited->id, 'scope_type' => $type, 'scope_id' => $id, 'effect' => $effect]);
        }
    }

    private function hidden(): Server
    {
        return app(ServerCreator::class)->create($this->order())->refresh();
    }

    private function batch(): ProvisioningBatch
    {
        $this->location->update(['hostname_template' => 'ip-{ip}.example.com']);
        $this->post(route('admin.server-batches.store'), [
            'request_uuid' => (string) Str::uuid(), 'location' => $this->location->uuid, 'package' => $this->package->uuid,
            'os_template' => $this->osTemplate->uuid, 'network_model' => 'bridged', 'quantity' => 2,
        ])->assertSessionHasNoErrors();

        return ProvisioningBatch::query()->latest('id')->firstOrFail();
    }

    public function test_servers_ordered_together_go_only_where_their_administrator_may_place_them(): void
    {
        // Only pve1 has the template, and that node is hidden.
        $batch = $this->actingAs($this->limited)->batch();
        app(BulkProvisioning::class)->advance($batch);
        $this->assertSame(0, Server::query()->count());

        app(BulkProvisioning::class)->advance($this->actingAs($this->owner)->batch());
        $this->assertSame($this->node->id, Server::query()->sole()->node_id);
    }

    public function test_an_order_stops_once_its_administrator_may_no_longer_create_servers(): void
    {
        $batch = $this->actingAs($this->owner)->batch();
        $this->owner->forceFill(['disabled_at' => now()])->save();
        app(BulkProvisioning::class)->advance($batch);

        $this->assertSame(0, Server::query()->count());
        $this->assertSame('The administrator who ordered these servers may no longer create them.', $batch->items()->orderBy('position')->firstOrFail()->error);
    }

    public function test_orders_with_servers_on_hidden_nodes_are_hidden(): void
    {
        $batch = $this->actingAs($this->owner)->batch();
        app(BulkProvisioning::class)->advance($batch);
        $this->get(route('admin.server-batches.show', $batch))->assertOk();

        $this->actingAs($this->limited)->get(route('admin.server-batches.show', $batch))->assertNotFound();
        $this->get(route('admin.server-batches.create'))->assertInertia(fn (Assert $page) => $page->has('recent', 0));
        $own = $this->batch();
        $this->get(route('admin.server-batches.show', $own))->assertOk();
    }

    public function test_an_os_template_shows_neither_hidden_servers_nor_their_script_logs(): void
    {
        $server = $this->hidden();
        $this->proxmox->guestFiles[$server->vmid]['/etc/os-release'] = "ID=ubuntu\nVERSION_ID=\"24.04\"\n";
        $script = new CustomScript;
        $script->forceFill(['os_template_id' => $this->osTemplate->id, 'name' => 'Check', 'position' => 1, 'manual' => true, 'events' => [], 'content' => 'true'])->save();
        (new GuestScriptLog)->forceFill(['server_id' => $server->id, 'os_template_id' => $this->osTemplate->id, 'custom_script_id' => $script->id, 'script_name' => 'Check', 'source' => 'published', 'script' => 'true', 'inputs' => [], 'status' => 'succeeded'])->save();
        $scripts = route('admin.os-templates.scripts', $this->osTemplate);

        $this->actingAs($this->owner)->get($scripts)->assertInertia(fn (Assert $page) => $page->has('servers', 1)->where('customLogs', fn ($logs) => count(collect($logs)->flatten(1)) > 0));
        $this->actingAs($this->limited)->get($scripts)->assertInertia(fn (Assert $page) => $page->has('servers', 0)
            ->where('customLogs', fn ($logs) => ! str_contains((string) json_encode($logs), $server->hostname)));
        $this->getJson(route('admin.os-templates.os-release', $this->osTemplate))->assertStatus(422)->assertJsonPath('no_server', true);
        $this->getJson(route('admin.os-templates.os-release', ['osTemplate' => $this->osTemplate, 'server' => $server->uuid]))->assertStatus(422)->assertJsonPath('no_server', true);
    }

    public function test_archives_on_hidden_nodes_are_not_shown(): void
    {
        $archives = collect([$this->node, $this->visible])->map(function (Node $node): ContainerArchive {
            $storage = $node->storages()->forceCreate(['name' => 'archives', 'type' => 'dir', 'content' => ['vztmpl'], 'is_available' => true]);

            return ContainerArchive::query()->create(['storage_id' => $storage->id, 'volume' => 'archives:vztmpl/debian.tar.zst', 'status' => ContainerArchive::AVAILABLE]);
        });
        $payload = ['name' => 'Debian', 'operating_system_version_id' => $this->osTemplate->operating_system_version_id, 'is_active' => true, 'archive_ids' => $archives->pluck('id')->all()];
        $this->actingAs($this->owner)->post(route('admin.container-templates.store'), $payload)->assertSessionHasNoErrors();

        $this->actingAs($this->limited)->get(route('admin.os-templates.index', ['section' => 'lxc']))->assertInertia(fn (Assert $page) => $page
            ->has('containerArchives', 1)->where('containerTemplates.0.archive_ids', [$archives[1]?->id]));
    }

    public function test_trials_on_hidden_servers_are_not_shown(): void
    {
        $server = $this->hidden();
        $server->forceFill(['is_test' => true])->save();
        $this->syncRecipes();
        $recipe = app(RecipeEditor::class)->copy(AppRecipe::query()->where('slug', 'wireguard')->sole()->current(), 'my-vpn', 'My VPN', $this->owner, null);
        $this->actingAs($this->owner)->post(route('admin.apps.trial', $recipe), ['server' => $server->uuid, 'inputs' => []])->assertSessionHasNoErrors();
        $this->assertSame(AppInstallationStatus::Installing, $recipe->installations()->sole()->status);

        $this->get(route('admin.apps.edit', $recipe))->assertInertia(fn (Assert $page) => $page->has('trials', 1)->has('testServers', 1));
        $this->actingAs($this->limited)->get(route('admin.apps.edit', $recipe))->assertInertia(fn (Assert $page) => $page->has('trials', 0)->has('testServers', 0));
    }

    public function test_a_shared_storage_keeps_its_history_and_is_seen_through_every_node(): void
    {
        foreach ([$this->node, $this->visible] as $node) {
            $node->storages()->forceCreate(['name' => 'ceph', 'type' => 'rbd', 'content' => ['images'], 'is_shared' => true, 'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 1024 ** 4, 'used_bytes' => 0]);
        }
        $first = Storage::query()->where('name', 'ceph')->min('id');
        $this->node->forceFill(['status' => 'offline'])->save();
        $this->artisan('capacity:record')->assertSuccessful();
        $this->assertSame([$first], CapacitySample::query()->where('resource', 'disk_booked')
            ->whereIn('subject_id', Storage::query()->where('name', 'ceph')->pluck('id'))->pluck('subject_id')->all());

        for ($i = 0; $i < 60; $i++) {
            DB::table('capacity_samples')->updateOrInsert(['day' => now()->subDays(59 - $i)->toDateString(), 'resource' => 'disk_booked', 'subject_id' => $first], ['used' => 1000 + $i * 100, 'capacity' => 65536]);
        }
        $this->actingAs($this->limited)->get(route('admin.reports.show', 'forecast'))->assertInertia(fn (Assert $page) => $page
            ->where('tables', fn ($tables) => str_contains((string) json_encode($tables), '"ceph')));
    }
}
