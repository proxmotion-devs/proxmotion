<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Infrastructure\StorageHealthCollector;
use App\Enums\SmartState;
use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/** The physical disks of the nodes (docs/adr/0101). */
class NodeDisksTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    /** @var list<array<string, mixed>> */
    private array $disks = [
        ['devpath' => '/dev/sda', 'type' => 'hdd', 'vendor' => 'ATA', 'model' => 'Example HDD', 'serial' => 'EX-1', 'health' => 'PASSED'],
        ['devpath' => '/dev/sdb', 'type' => 'ssd', 'vendor' => 'unknown', 'model' => 'QEMU_HARDDISK', 'serial' => 'EX-2', 'health' => 'OK'],
    ];

    /** @var array<string, mixed>|null null when SMART cannot be read */
    private ?array $smart = ['health' => 'PASSED', 'type' => 'ata', 'attributes' => [
        ['id' => '  5', 'name' => 'Reallocated_Sector_Ct', 'raw' => '0'],
        ['id' => '  9', 'name' => 'Power_On_Hours', 'raw' => '12345 (12 34 0)'],
        ['id' => '194', 'name' => 'Temperature_Celsius', 'raw' => '35'],
        ['id' => '197', 'name' => 'Current_Pending_Sector', 'raw' => '0'],
    ]];

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->fakeProxmox([
            '*/api2/json/nodes/*/disks/list' => fn () => Http::response(['data' => $this->disks]),
            '*/api2/json/nodes/*/disks/smart*' => fn () => $this->smart === null
                ? Http::response(['errors' => ['disk' => 'timeout']], 500)
                : Http::response(['data' => $this->smart]),
        ]);
    }

    private function sync(): void
    {
        $this->travel(StorageHealthCollector::diskIntervalMinutes() + 1)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function disk(string $serial): NodeDisk
    {
        return Node::query()->where('name', 'pve1')->sole()->disks()->where('serial', $serial)->sole();
    }

    public function test_unsupported_and_failed_readings_are_told_apart()
    {
        $this->sync();

        $hdd = $this->disk('EX-1');
        $this->assertSame(SmartState::Read, $hdd->smart_state);
        $this->assertSame(['power_on_hours' => 12345, 'reallocated_sectors' => 0, 'pending_sectors' => 0], $hdd->smart_details);
        $this->assertSame('ATA', $hdd->vendor);
        $read = $hdd->smart_read_at;
        $this->assertNotNull($read);

        $virtual = $this->disk('EX-2');
        $this->assertSame(SmartState::Unsupported, $virtual->smart_state);
        $this->assertNull($virtual->smart_details);
        $this->assertNull($virtual->vendor);

        // A reading that fails keeps the last counters with their time.
        $this->smart = null;
        $this->sync();
        $hdd->refresh();
        $this->assertSame(SmartState::Failed, $hdd->smart_state);
        $this->assertSame(12345, $hdd->smart_details['power_on_hours'] ?? null);
        $this->assertTrue($read->equalTo($hdd->smart_read_at));
        $this->assertSame(StorageHealth::Ok, $hdd->health);
    }

    public function test_sectors_that_cannot_be_read_are_a_warning()
    {
        $this->smart['attributes'][3]['raw'] = '8';
        $this->sync();

        $hdd = $this->disk('EX-1');
        $this->assertSame(StorageHealth::Warning, $hdd->health);
        $this->assertSame(['count' => 8], $hdd->health_problems[0]['replace'] ?? null);

        // One failed reading does not end the warning.
        $smart = $this->smart;
        $this->smart = null;
        $this->sync();
        $this->assertSame(StorageHealth::Warning, $hdd->refresh()->health);

        $this->smart = $smart;
        $this->smart['attributes'][3]['raw'] = '0';
        $this->sync();
        $this->assertSame(StorageHealth::Ok, $hdd->refresh()->health);
    }

    public function test_new_missing_and_returned_disks_are_noticed()
    {
        $this->sync();
        // What the first reading finds was there before.
        $this->assertNull($this->disk('EX-1')->appeared_at);
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'node_disk.%')->exists());

        $gone = $this->disks[0];
        $this->disks = [$this->disks[1], ['devpath' => '/dev/sdc', 'type' => 'nvme', 'model' => 'Example NVMe', 'serial' => 'EX-3', 'health' => 'PASSED']];
        $this->sync();

        $this->assertTrue($this->disk('EX-3')->describe()['is_new']);
        $missing = $this->disk('EX-1');
        $this->assertFalse($missing->is_present);
        $since = $missing->missing_since;
        $this->assertNotNull($since);

        // It stays missing since the first time.
        $this->sync();
        $this->assertTrue($since->equalTo($missing->refresh()->missing_since));
        $this->assertSame(1, $this->logged('node_disk.missing', 'EX-1'));
        $this->assertSame(1, $this->logged('node_disk.appeared', 'EX-3'));

        $this->disks[] = $gone;
        $this->sync();
        $missing->refresh();
        $this->assertTrue($missing->is_present);
        $this->assertNull($missing->missing_since);
        $this->assertSame(1, $this->logged('node_disk.appeared', 'EX-1'));

        $this->travel(NodeDisk::NEW_DAYS + 1)->days();
        $this->assertFalse($this->disk('EX-3')->describe()['is_new']);
    }

    public function test_the_page_lists_filters_and_searches_the_disks()
    {
        $this->sync();
        $node = Node::query()->where('name', 'pve1')->sole();
        NodeDisk::query()->where('serial', 'EX-2')->where('node_id', $node->id)->update(['is_present' => false, 'health' => 'warning']);
        $admin = User::factory()->withTwoFactor()->create();
        $all = NodeDisk::query()->count();

        $this->actingAs($admin)->get(route('admin.node-disks.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/disks/Index')
            ->where('disks.total', $all)
            ->where('counts.all', $all)
            ->where('counts.missing', 1)
            // The worst first.
            ->where('disks.data.0.serial', 'EX-2')
            ->where('disks.data.0.node.name', 'pve1')
            ->where('disks.data.0.node.cluster', 'dc1')
            ->has('thresholds.temperature_warning'));

        foreach ([['state' => 'missing'], ['state' => 'attention'], ['search' => 'EX-1', 'node' => $node->uuid], ['node' => $node->uuid, 'search' => 'qemu']] as $query) {
            $this->actingAs($admin)->get(route('admin.node-disks.index', $query))->assertInertia(fn (Assert $page) => $page->where('disks.total', 1));
        }

        $this->actingAs($admin)->get(route('admin.node-disks.index', ['search' => '%']))->assertInertia(fn (Assert $page) => $page->where('disks.total', 0));
        $this->actingAs($admin)->get(route('admin.node-disks.index', ['state' => 'x']))->assertSessionHasErrors('state');
    }

    public function test_disks_outside_the_scope_stay_hidden()
    {
        $this->sync();
        $node = Node::query()->where('name', 'pve1')->sole();
        $admin = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $admin->id, 'scope_type' => 'node', 'scope_id' => Node::factory()->create()->id, 'effect' => 'include']);

        $this->actingAs($admin)->get(route('admin.node-disks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('counts.all', 0)->where('disks.total', 0));
        $this->actingAs($admin)->get(route('admin.node-disks.index', ['node' => $node->uuid]))->assertNotFound();
    }

    private function logged(string $action, string $serial): int
    {
        return AuditLog::query()->where('action', $action)->where('properties->serial', $serial)->where('subject_id', Node::query()->where('name', 'pve1')->sole()->id)->count();
    }
}
