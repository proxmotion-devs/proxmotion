<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Infrastructure\NodeSystemReader;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\User;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/** What the sync reads of a node's own system (docs/adr/0098). */
class NodeSystemTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Cluster::factory()->create();
        $this->travelTo('2026-12-28 12:00:00');
    }

    private function sync(): Node
    {
        app(ClusterSynchronizer::class)->sync($this->cluster);

        return $this->cluster->nodes()->where('name', 'pve1')->sole();
    }

    private static function packageReads(): int
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/nodes/pve1/apt/versions'))->count();
    }

    /** @param array<string, mixed> $changes */
    private function nodeStatus(array $changes): mixed
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/proxmox/node-status.json')), true)['data'];

        return Http::response(['data' => array_diff_key([...$data, ...$changes], array_filter($changes, is_null(...)))]);
    }

    public function test_the_sync_keeps_what_the_node_reports(): void
    {
        $this->fakeProxmox();

        $system = NodeSystemReader::describe($this->sync());

        $this->assertSame([
            'manager' => '9.3.1', 'debian' => 'trixie', 'kernel' => '7.0.14-34-pve',
            'kernels' => ['7.0.14-36-pve', '7.0.14-34-pve', '7.0.2-6-pve'], 'newer_kernel' => '7.0.14-36-pve',
            'architecture' => 'x86_64', 'boot_mode' => 'efi', 'secure_boot' => false,
            'cpu_model' => 'Example CPU', 'sockets' => 1, 'cores' => 16, 'threads' => 32,
            'booted_at' => '2026-12-18T12:00:00+00:00', 'read_at' => '2026-12-28T12:00:00+00:00', 'error' => null,
        ], $system);
        // An offline node is not asked.
        $this->assertNull($this->cluster->nodes()->where('name', 'pve2')->sole()->system);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_what_proxmox_does_not_say_stays_unknown(): void
    {
        $this->fakeProxmox(['*/api2/json/nodes/pve1/status' => $this->nodeStatus(['boot-info' => null, 'current-kernel' => null, 'pveversion' => null, 'uptime' => null])]);

        $system = NodeSystemReader::describe($this->sync());

        foreach (['manager', 'kernel', 'newer_kernel', 'boot_mode', 'secure_boot', 'booted_at'] as $fact) {
            $this->assertNull($system[$fact], $fact);
        }
    }

    public function test_legacy_bios_has_no_secure_boot(): void
    {
        $this->fakeProxmox(['*/api2/json/nodes/pve1/status' => $this->nodeStatus(['boot-info' => ['mode' => 'legacy-bios']])]);

        $system = NodeSystemReader::describe($this->sync());

        $this->assertSame(['legacy-bios', null], [$system['boot_mode'], $system['secure_boot']]);
    }

    public function test_packages_are_read_once_an_hour_and_after_a_restart(): void
    {
        $uptime = 864000;
        $this->fakeProxmox(['*/api2/json/nodes/pve1/status' => function () use (&$uptime) {
            return $this->nodeStatus(['uptime' => $uptime]);
        }]);
        $first = $this->sync()->system['booted_at'];

        $this->travel(5)->minutes();
        // A few seconds off is the same start.
        $uptime += 303;
        $this->assertSame($first, $this->sync()->system['booted_at']);
        $this->assertSame(1, self::packageReads());

        $this->travel(5)->minutes();
        $uptime = 60;
        $this->assertSame('2026-12-28T12:09:00+00:00', $this->sync()->system['booted_at']);
        $this->assertSame(2, self::packageReads());

        $this->travel(60)->minutes();
        $uptime += 3600;
        $this->sync();
        $this->assertSame(3, self::packageReads());
    }

    public function test_a_refused_read_keeps_what_is_known_and_the_sync_goes_on(): void
    {
        $refused = false;
        $this->fakeProxmox(['*/api2/json/nodes/pve1/apt/versions' => function () use (&$refused) {
            return $refused ? Http::response(['data' => null, 'message' => 'Permission check failed (/nodes/pve1, Sys.Audit)'], 403) : $this->proxmoxFixture('node-apt-versions');
        }]);
        $this->sync();
        $refused = true;
        $this->travel(2)->hours();

        $node = $this->sync();

        $this->assertStringContainsString('Forbidden', (string) $node->system_error);
        $this->assertCount(3, $node->system['kernels']);
        $this->assertNull($this->cluster->refresh()->last_sync_error);

        $refused = false;
        $this->travel(5)->minutes();
        $this->assertNull($this->sync()->system_error);
    }

    public function test_one_sync_reads_the_packages_of_ten_nodes_the_oldest_first(): void
    {
        $this->fakeProxmox();
        $nodes = Node::factory()->count(12)->for($this->cluster)->sequence(fn ($sequence): array => ['name' => 'node'.$sequence->index])->create()->keyBy('name')->all();
        $nodes['node3']->forceFill(['system' => ['packages_at' => now()->subHours(3)->toIso8601String()]])->save();
        $read = fn (): array => array_keys(array_filter($nodes, fn (Node $node): bool => ($node->system['packages_at'] ?? null) === now()->toIso8601String()));
        $reader = app(NodeSystemReader::class);
        $client = app(ProxmoxClientFactory::class)->forCluster($this->cluster);

        $reader->read($client, $nodes, array_keys($nodes));
        $this->assertCount(10, $read());
        $reader->read($client, $nodes, array_keys($nodes));
        $this->assertCount(12, $read());
    }

    public function test_the_node_page_shows_it(): void
    {
        $this->fakeProxmox();
        $node = $this->sync();

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get(route('admin.nodes.show', $node))
            ->assertInertia(fn (Assert $page) => $page->where('system.kernel', '7.0.14-34-pve')->where('system.newer_kernel', '7.0.14-36-pve'));
    }
}
