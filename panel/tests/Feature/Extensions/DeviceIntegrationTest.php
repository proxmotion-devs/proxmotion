<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Access\AccessScope;
use App\Domain\Dashboard\Attention;
use App\Domain\Extensions\DeviceConnection;
use App\Domain\Extensions\Devices;
use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\Observation;
use App\Domain\Health\PanelHealthSource;
use App\Enums\Permission;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

final class DeviceIntegrationTest extends ExtensionTestCase
{
    private Extension $extension;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->extension = $this->install($this->package());
        $this->node = Node::factory()->create();
    }

    /** @param array<string, mixed> $changes */
    private function device(array $changes = []): ExtensionDevice
    {
        $device = new ExtensionDevice;
        $device->forceFill([
            'extension_id' => $this->extension->id, 'name' => 'Rack UPS', 'node_id' => $this->node->id,
            'host' => 'private-device.example.com', 'port' => 18443, 'username' => 'hidden-login', 'password' => 'hidden-password',
            'settings' => ['zone' => 'hidden-setting'], 'state' => ['raw' => 'hidden-answer'], 'error' => 'hidden-error',
            'health' => 'warning', 'status' => 'failed', 'next_read_at' => now(), 'read_at' => now()->subMinutes(5),
            'device' => ['vendor' => 'Example', 'model' => 'X1', 'serial' => '=123', 'firmware' => '1.2'],
            'components' => [
                ['kind' => 'fan', 'id' => 'f1', 'label' => 'Fan', 'health' => 'warning', 'problem' => 'Slow', 'details' => ['raw' => 'hidden-details']],
                ['kind' => 'disk', 'id' => 'd1', 'label' => 'Disk', 'health' => 'ok', 'problem' => null, 'details' => []],
            ],
            'metrics' => array_map(fn (int $n): array => ['key' => "load.{$n}", 'label' => "Load {$n}", 'unit' => 'percent', 'value' => $n, 'component' => null], range(1, 7)),
            ...$changes,
        ])->save();

        return $device;
    }

    public function test_only_real_connection_details_are_hidden_in_names(): void
    {
        $file = $this->package();
        $manifest = $this->packages->read($file->getPathname())->manifest;
        $connection = new DeviceConnection($manifest, 'bmc.example.com', 443, '1', 'hidden-password', null);
        $this->assertSame('Fan 1 of … says …', $connection->publicText('Fan 1 of bmc.example.com says hidden-password'));
        $found = Observation::check(['device' => [], 'metrics' => [], 'components' => [], 'state' => [], 'events' => [
            ['time' => null, 'severity' => 'warning', 'message' => 'Sign-in with hidden-password failed'],
        ]])->forDisplay($connection);
        $this->assertSame('Sign-in with … failed', $found->events[0]['message'] ?? null);
        $found = Observation::check(['device' => [], 'metrics' => [], 'state' => [], 'components' => [
            ['kind' => 'fan', 'id' => 'f1', 'label' => 'Fan', 'health' => 'ok', 'details' => ['Note' => 'at bmc.example.com', 'Slot' => 2]],
        ]])->forDisplay($connection);
        $this->assertSame(['Note' => 'at …', 'Slot' => 2], $found->components[0]['details'] ?? null);
    }

    private function safe(string $contents): void
    {
        foreach (['private-device.example.com', 'hidden-login', 'hidden-password', 'hidden-setting', 'hidden-error', 'hidden-answer', 'hidden-details'] as $private) {
            $this->assertStringNotContainsString($private, $contents);
        }
    }

    public function test_all_devices_are_filtered_sorted_and_paginated_without_reading_them(): void
    {
        $this->device(['name' => "Rack %_!'"]);
        $this->device(['name' => 'Critical', 'health' => 'critical', 'status' => 'ok']);
        foreach (range(1, 24) as $n) {
            $this->device(['name' => "Rack {$n}", 'health' => 'ok', 'status' => 'ok']);
        }
        $response = $this->get('/admin/devices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/devices/Index')->has('devices.data', 25)->where('devices.total', 26)
            ->where('devices.data.0.name', 'Critical')->where('devices.data.0.extension_key', $this->extension->key)
            ->missing('devices.data.0.host')->missing('devices.data.0.port')->missing('devices.data.0.error'));
        $this->safe((string) $response->getContent());
        $this->get('/admin/devices?'.http_build_query([
            'search' => "%_!'", 'extension' => $this->extension->key, 'node' => $this->node->uuid, 'health' => 'warning', 'status' => 'failed',
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('devices.total', 1)->where('devices.data.0.name', "Rack %_!'"));
        foreach (['extension=other', 'health=unknown', 'status=denied', 'node='.Node::factory()->create()->uuid] as $filter) {
            $this->get('/admin/devices?'.$filter)->assertInertia(fn (Assert $page) => $page->where('devices.total', 0));
        }
        $this->getJson('/admin/search?search=ayg%C4%B1t')->assertJsonPath('groups.0.items.0.key', 'devices');
        Http::assertNothingSent();
    }

    public function test_the_node_summary_is_safe_without_extension_access_and_other_nodes_see_nothing(): void
    {
        $this->device();
        $node = $this->node;
        $this->get(route('admin.nodes.show', $node))->assertInertia(fn (Assert $page) => $page
            ->where('hardware.0.extension_key', $this->extension->key));
        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::NodesView, Permission::DashboardView])->create());
        $this->get('/admin/devices')->assertForbidden();
        $this->getJson('/admin/search?search=devices')->assertJsonMissing(['key' => 'devices']);
        $response = $this->get(route('admin.nodes.show', $node))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('hardware.0.name', 'Rack UPS')->where('hardware.0.extension_key', null)
            ->where('hardware.0.status', 'failed')->where('hardware.0.health', 'warning')
            ->has('hardware.0.parts', 1)->where('hardware.0.parts.0.problem', 'Slow')->has('hardware.0.metrics', 6)
            ->missing('hardware.0.parts.0.details')->missing('hardware.0.port')->missing('hardware.0.settings'));
        $this->safe((string) $response->getContent());
        $this->get('/admin')->assertInertia(fn (Assert $page) => $page->where('devices', null))->assertDontSee('Rack UPS');

        $other = Node::factory()->create();
        $limited = User::factory()->withTwoFactor()->withPermissions([
            Permission::ExtensionsView, Permission::NodesView, Permission::DashboardView, Permission::ReportsView, Permission::ReportsExport,
        ])->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $other->id, 'effect' => AccessScope::INCLUDE]);
        $this->signIn($limited);
        $this->get('/admin/devices')->assertForbidden();
        $this->get(route('admin.nodes.show', $node))->assertNotFound();
        $this->get(route('admin.nodes.show', $other))->assertInertia(fn (Assert $page) => $page->has('hardware', 0));
        $this->get('/admin')->assertOk()->assertDontSee('Rack UPS');
        $this->get('/admin/reports/devices')->assertInertia(fn (Assert $page) => $page->has('tables.0.rows', 0)->has('tables.1.rows', 0));
        foreach (['devices', 'figures'] as $key) {
            $csv = $this->get("/admin/reports/devices/{$key}.csv")->assertOk()->streamedContent();
            $this->assertStringNotContainsString('Rack UPS', $csv);
        }
        Http::assertNothingSent();
    }

    public function test_dashboard_and_bell_count_the_same_active_trouble_once(): void
    {
        $this->get('/admin')->assertInertia(fn (Assert $page) => $page->where('devices', null));
        foreach (range(1, 5) as $n) {
            $this->device(['name' => "Rack {$n}"]);
        }
        $this->device(['health' => 'critical', 'status' => 'ok']);
        $this->device(['name' => 'Paused', 'is_enabled' => false]);
        $admin = User::query()->firstOrFail();
        $attention = app(Attention::class);
        $item = fn () => collect($attention->items($admin))->firstWhere('key', 'devices');
        $this->assertSame(6, $item()['count']);
        $this->assertTrue($attention->dismiss($admin, 'devices'));
        $this->assertTrue($item()['dismissed']);
        $this->device(['health' => 'ok', 'status' => 'denied', 'name' => 'Sign-in']);
        $this->assertFalse($item()['dismissed']);
        $this->assertSame(7, $item()['count']);
        $response = $this->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->where('devices.counts.warning', 6)->has('devices.attention', 5)->where('devices.attention.0.name', 'Rack UPS'));
        $this->safe((string) $response->getContent());
        $this->get('/admin?scope='.Node::factory()->create()->uuid)->assertInertia(fn (Assert $page) => $page->where('devices', null));
        app(Extensions::class)->setEnabled($this->extension, false);
        $this->assertNull($item());
        $this->get('/admin/devices?status=paused')->assertInertia(fn (Assert $page) => $page->where('devices.total', 8));
        $this->get('/admin/devices?status=failed')->assertInertia(fn (Assert $page) => $page->where('devices.total', 0));
    }

    public function test_the_report_and_both_downloads_use_the_latest_observation_only(): void
    {
        $this->device();
        $response = $this->get('/admin/reports/devices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('tables.0.rows.0.vendor', 'Example')->where('tables.0.rows.0.serial', '=123')
            ->where('tables.0.rows.0.location', $this->node->cluster->location->name)
            ->where('tables.0.rows.0.status', 'failed')->has('tables.1.rows', 7)->where('tables.1.rows.0.figure', 'Load 1'));
        $this->safe((string) $response->getContent());
        $inventory = $this->get('/admin/reports/devices/devices.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('name,extension,node,location,health,status,vendor,model,serial,firmware,read_at', $inventory);
        $this->assertStringContainsString("'=123", $inventory);
        $figures = $this->get('/admin/reports/devices/figures.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('device,figure,value,unit', $figures);
        $this->assertStringContainsString('"Load 7",7,percent', $figures);
        $this->safe($inventory.$figures);
        Http::assertNothingSent();
    }

    public function test_only_monitored_devices_more_than_three_intervals_late_warn(): void
    {
        $this->freezeTime();
        $status = fn () => app(PanelHealthSource::class)->devices()[0]->status;
        $this->assertSame('unknown', $status());
        $this->device(['is_enabled' => false, 'next_read_at' => now()->subDay()]);
        $due = $this->device(['next_read_at' => now()->subSeconds(900)]);
        $this->assertSame('ok', $status());
        $this->travel(1)->second();
        $this->assertSame('warning', $status());
        app(Devices::class)->readSoon($due);
        $this->assertSame('ok', $status());
        app(Extensions::class)->setEnabled($this->extension, false);
        $this->assertSame('unknown', $status());
    }
}
