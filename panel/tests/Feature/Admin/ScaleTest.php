<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Networking\GenerateIpAddresses;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\BackupJob;
use App\Models\CephCluster;
use App\Models\Cluster;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\NetworkBridge;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\NodePool;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\PlacementGroup;
use App\Models\SanLun;
use App\Models\SanSession;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Pages take about as many queries for a large inventory as for a small one. */
class ScaleTest extends TestCase
{
    use RefreshDatabase;

    private int $octet = 0;

    /** @var array<string, int> how often each query ran */
    private array $log = [];

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach ([
            '/admin', '/admin/servers', '/admin/tasks', '/admin/clusters', '/admin/locations', '/admin/ip-pools', '/admin/packages',
            '/admin/os-templates', '/admin/placement-groups', '/admin/apps', '/admin/drifts', '/admin/node-updates', '/admin/maintenance-windows', '/admin/node-disks', '/admin/node-pools', '/admin/network-storages', '/admin/san', '/admin/ceph', '/admin/server-backups', '/admin/backup-jobs', '/admin/storage-capabilities', '/admin/storage', '/admin/errors', '/admin/activity',
            '/admin/notifications', '/admin/servers/create', '/admin/servers/bulk/create', '/admin/servers/operations',
            '/admin/servers/operations/create?kind=move&node={node}', '/admin/reports/capacity', '/admin/reports/sellable', '/admin/reports/forecast',
            '/admin/reports/traffic', '/admin/reports/servers', '/admin/reports/operations', '/admin/search?search=example',
            '/admin/system-health', '/admin/users', '/admin/extensions', '/admin/extensions/scale', '/admin/devices', '/admin/reports/devices',
            '/admin/energy', '/admin/reports/energy',
        ] as $page) {
            yield $page => [$page];
        }
    }

    #[DataProvider('pages')]
    public function test_the_queries_of_a_page_do_not_grow_with_the_inventory(string $page): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $admin = User::factory()->withTwoFactor()->create();
        $this->actingAs($admin);
        $this->grow(2);
        $page = str_replace('{node}', Node::query()->orderBy('id')->firstOrFail()->uuid, $page);
        $this->queries($page);
        $few = $this->queries($page);

        $this->grow(8);
        $many = $this->queries($page);

        // The create form lists the free addresses of each pool, one query a pool.
        $few += $page === '/admin/servers/create' ? 8 : 0;
        $this->assertLessThanOrEqual($few + 3, $many, "{$page} took {$few} queries, then {$many}. Repeated: ".$this->repeated());
    }

    private function queries(string $page): int
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($page)->assertOk();
        $this->log = array_count_values(array_column(DB::getQueryLog(), 'query'));
        $count = array_sum($this->log);
        DB::disableQueryLog();

        return $count;
    }

    private function repeated(): string
    {
        arsort($this->log);

        return (string) json_encode(array_slice($this->log, 0, 3), JSON_PRETTY_PRINT);
    }

    /** Clusters of two nodes, each with a pool, a package, a template and four servers with a task. */
    private function grow(int $clusters): void
    {
        for ($i = 0; $i < $clusters; $i++) {
            $octet = ++$this->octet;
            $location = Location::factory()->create();
            $cluster = Cluster::factory()->create(['location_id' => $location->id]);
            $nodes = Node::factory()->count(2)->create(['cluster_id' => $cluster->id]);
            $package = Package::factory()->create();
            $template = OsTemplate::factory()->create();
            PlacementGroup::factory()->create(['location_id' => $location->id]);
            $pool = IpPool::factory()->create(['location_id' => $location->id, 'network' => "198.51.100.{$this->subnet($octet)}/29", 'gateway' => "198.51.100.{$this->subnet($octet, 1)}"]);
            app(GenerateIpAddresses::class)->handle($pool);

            (new NetworkStorage)->forceFill([
                'cluster_id' => $cluster->id, 'name' => 'nas', 'type' => 'nfs', 'content' => ['backup'],
                'server' => 'nas.example.com', 'target' => '/backups', 'nodes' => [],
            ])->save();

            (new BackupJob)->forceFill([
                'cluster_id' => $cluster->id, 'node_id' => $nodes[0]?->id, 'kind' => BackupJob::REPLICATION, 'external_id' => '100-0',
                'target' => 'pve2', 'guests' => [100], 'health' => 'warning', 'health_problems' => [], 'checked_at' => now(),
            ])->save();

            $extension = Extension::query()->where('key', 'scale')->first() ?? tap((new Extension)->forceFill([
                'key' => 'scale', 'name' => 'Scale', 'public_key' => base64_encode(str_repeat('k', 32)), 'uninstalled_at' => now(),
            ]))->save();

            foreach ($nodes as $node) {
                (new ExtensionDevice)->forceFill([
                    'extension_id' => $extension->id, 'node_id' => $node->id, 'name' => $node->name, 'host' => 'bmc.example.com', 'port' => 443,
                    'settings' => [], 'next_read_at' => now(),
                ])->save();
                CephCluster::query()->where('cluster_id', $node->cluster_id)->existsOr(fn () => (new CephCluster)->forceFill([
                    'cluster_id' => $node->cluster_id, 'osds' => [['id' => 0, 'host' => $node->name, 'version' => '20.2.5']],
                    'status_read_at' => now(), 'usage_read_at' => now(),
                ])->save());
                (new SanLun)->forceFill([
                    'node_id' => $node->id, 'wwid' => "3600{$octet}", 'devpath' => '/dev/mapper/san', 'usage' => 'lvm', 'in_use' => true,
                    'storage' => 'san', 'paths_active' => 1, 'paths_total' => 2, 'health' => 'warning', 'is_present' => true,
                ])->save();
                (new SanSession)->forceFill([
                    'node_id' => $node->id, 'target' => 'iqn.2003-01.org.example.san:one', 'portal' => '192.0.2.2:3260', 'state' => 'logged-in',
                ])->save();
                (new Storage)->forceFill([
                    'node_id' => $node->id, 'name' => 'nas', 'type' => 'nfs', 'content' => ['backup'],
                    'is_shared' => true, 'is_available' => true, 'total_bytes' => 1000, 'used_bytes' => 100,
                ])->save();
                (new NodePool)->forceFill([
                    'node_id' => $node->id, 'kind' => 'lvmthin', 'volume_group' => 'pve', 'name' => 'data',
                    'devices' => ['/dev/sda3'], 'details' => ['state' => 'a'], 'storages' => ['local-lvm'],
                ])->save();
                (new NodePool)->forceFill([
                    'node_id' => $node->id, 'kind' => 'zfs', 'name' => 'tank',
                    'devices' => ['/dev/sdb'], 'details' => ['state' => 'ONLINE'], 'storages' => [],
                ])->save();
                (new Storage)->forceFill([
                    'node_id' => $node->id, 'name' => 'local-lvm', 'type' => 'lvmthin', 'content' => ['images'], 'is_shared' => false, 'is_available' => true,
                    'use_for_servers' => true, 'total_bytes' => 10 ** 12, 'used_bytes' => 10 ** 11,
                ])->save();
                (new NetworkBridge)->forceFill(['node_id' => $node->id, 'name' => 'vmbr0', 'is_active' => true])->save();

                foreach (range(1, 2) as $ignored) {
                    $server = Server::factory()->create(['node_id' => $node->id, 'package_id' => $package->id, 'os_template_id' => $template->id]);
                    IpAddress::query()->where('ip_pool_id', $pool->id)->whereNull('server_id')->limit(1)->update(['server_id' => $server->id, 'is_primary' => true]);
                    (new Task)->forceFill(['server_id' => $server->id, 'node_id' => $node->id, 'type' => TaskType::Start, 'status' => TaskStatus::Failed, 'error' => 'No.', 'steps' => [], 'finished_at' => now()])->save();
                }
            }
        }
    }

    private function subnet(int $index, int $host = 0): int
    {
        return ($index * 8) + $host;
    }
}
