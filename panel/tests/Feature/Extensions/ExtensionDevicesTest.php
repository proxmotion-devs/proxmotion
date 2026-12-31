<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Access\AccessScope;
use App\Domain\Extensions\DeviceAddress;
use App\Domain\Extensions\DeviceCertificate;
use App\Domain\Extensions\DeviceHistory;
use App\Domain\Extensions\DeviceInventory;
use App\Domain\Extensions\DeviceLimits;
use App\Domain\Extensions\DevicePages;
use App\Domain\Extensions\DeviceReader;
use App\Domain\Extensions\Devices;
use App\Domain\Extensions\DeviceStorages;
use App\Domain\Extensions\Extensions;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\ExtensionReading;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\Notice;
use App\Models\Storage;
use App\Models\User;
use App\Notifications\AdminAlert;
use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Devices, their readings and the life of an extension (docs/adr/0109 §9). */
class ExtensionDevicesTest extends ExtensionTestCase
{
    private const string KEY = 'sha256//AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.version' => '1.1.0-beta.15']);
        $this->travelTo('2027-02-12 10:20:00');
        // The password was confirmed at the time of the test, not before it.
        $this->signIn(User::query()->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function entered(array $changes = []): array
    {
        return [...['name' => 'Rack 1', 'host' => '192.0.2.10', 'port' => 443, 'username' => 'reader', 'password' => 'secret', 'public_key' => self::KEY,
            'is_enabled' => true, 'settings' => ['chassis' => '1']], ...$changes];
    }

    private function device(?Extension $extension = null, array $changes = []): ExtensionDevice
    {
        $extension ??= $this->install($this->package());
        $this->post(self::URL."/{$extension->key}/devices", $this->entered($changes))->assertSessionHasNoErrors()->assertRedirect();

        return ExtensionDevice::query()->latest('id')->firstOrFail();
    }

    /** What the device answers; null: nothing. */
    private function answers(?int $status = 200, ?Closure $meanwhile = null, float $degrees = 0, string $health = 'Critical', string $label = 'CPU 1'): void
    {
        $recorded = json_decode(File::get(__DIR__.'/../../Fixtures/extensions/sample/recorded.json'), true);
        Http::swap(new Factory);
        Http::fake(function ($request) use ($recorded, $status, $meanwhile, $degrees, $health, $label) {
            $meanwhile?->__invoke();
            $json = $recorded[$request->method().' '.parse_url($request->url(), PHP_URL_PATH)]['json'] ?? null;
            foreach ($json['Temperatures'] ?? [] as $i => $sensor) {
                if ($i === 1) {
                    $json['Temperatures'][$i]['Status']['Health'] = $health;
                    $json['Temperatures'][$i]['Name'] = $label;
                }
                $json['Temperatures'][$i]['ReadingCelsius'] = isset($sensor['ReadingCelsius']) ? $sensor['ReadingCelsius'] + $degrees : null;
            }

            return match (true) {
                $status === null => Http::failedConnection(),
                $status !== 200 => Http::response('', $status),
                default => Http::response($json, $json === null ? 404 : 200),
            };
        });
    }

    private function collect(): ?int
    {
        return app(DeviceReader::class)->collect();
    }

    private function notifications(): User
    {
        Notification::fake();
        PanelSettings::save(['notifications_enabled' => true, 'notification_recipients' => []]);

        return User::query()->firstOrFail();
    }

    public function test_health_worsening_escalation_and_recovery_are_each_announced_once(): void
    {
        $admin = $this->notifications();
        $node = Node::factory()->create();
        $this->device(changes: ['node' => $node->uuid]);
        $other = User::factory()->withPermissions([Permission::NodesView])->create();
        foreach (['Warning', 'Warning', 'Critical', 'Critical', 'Warning', 'OK', 'OK'] as $health) {
            $this->answers(health: $health, label: 'CPU 1 reader:secret@192.0.2.10');
            $this->assertSame(1, $this->collect());
            $this->travel(5)->minutes();
        }

        $notice = Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->sole();
        $this->assertSame(2, $notice->occurrences);
        $this->assertSame('critical', $notice->severity);
        $this->assertNotNull($notice->resolved_at);
        Notification::assertNotSentTo($other, AdminAlert::class);
        Notification::assertSentToTimes($admin, AdminAlert::class, 3);
        Notification::assertSentTo($admin, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->kind === 'recovered');
        $text = implode(' ', $notice->alert()->text('en'));
        foreach (['Rack 1', $node->name, 'CPU 1'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        foreach (['reader', 'secret', '192.0.2.10', 'ReadingCelsius', 'SN-0001'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_a_limit_worsens_the_health_until_the_figure_is_well_within_it_again(): void
    {
        $admin = $this->notifications();
        $node = Node::factory()->create();
        $device = $this->device(changes: ['node' => $node->uuid]);
        $url = self::URL."/{$device->extension->key}/devices/{$device->uuid}";
        $read = function (float $degrees) use ($device): ExtensionDevice {
            $this->answers(degrees: $degrees, health: 'OK');
            $this->travel(5)->minutes();
            $this->assertSame(1, $this->collect());

            return $device->refresh();
        };
        $inlet = (float) $read(0)->metrics[0]['value'];
        $key = $device->metrics[0]['key'];
        $this->assertSame(StorageHealth::Ok, $device->health);

        $this->put("{$url}/limits", ['metric' => $key, 'high_warning' => $inlet + 10, 'high_critical' => $inlet + 20])->assertSessionHasNoErrors();
        $this->assertTrue($device->refresh()->read_requested);
        $this->assertSame(StorageHealth::Ok, $read(9.9)->health);
        $this->assertSame(StorageHealth::Warning, $read(10)->health);
        $this->assertSame(StorageHealth::Critical, $read(20)->health);
        // Just under a limit it was beyond: still the same problem.
        $this->assertSame(StorageHealth::Critical, $read(19.9)->health);
        $this->assertSame(StorageHealth::Warning, $read(12)->health);
        $this->assertSame(StorageHealth::Warning, $read(9.9)->health);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('device.limits.0.key', $key)
            ->where('device.limits.0.health', 'warning')->where('device.limits.0.reported', true)->where('device.events', null));
        $this->get(route('admin.nodes.show', $node))->assertInertia(fn (Assert $page) => $page
            ->where('hardware.0.parts.1.problem', 'Beyond the limit set for it.'));
        $notice = Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->sole();
        $this->assertNull($notice->resolved_at);
        $this->assertStringContainsString($device->metrics[0]['label'], implode(' ', $notice->alert()->text('en')));
        $this->assertSame(StorageHealth::Ok, $read(0)->health);
        $this->assertNotNull($notice->refresh()->resolved_at);
        Notification::assertSentToTimes($admin, AdminAlert::class, 3);

        $this->put("{$url}/limits", ['metric' => $key])->assertSessionHasNoErrors();
        $this->assertNull($device->refresh()->limits);
        $this->assertSame(StorageHealth::Ok, $read(50)->health);
    }

    public function test_a_figure_that_disappears_has_not_recovered(): void
    {
        $limit = ['label' => 'Fan', 'unit' => 'rpm', 'low_critical' => 500.0, 'low_warning' => 1000.0, 'high_warning' => null, 'high_critical' => null];
        $fan = fn (float $value, string $unit = 'rpm'): array => [['key' => 'fan', 'label' => 'Fan', 'value' => $value, 'unit' => $unit, 'component' => null]];
        $problem = DeviceLimits::judge($fan(0), ['fan' => $limit], []);
        $this->assertSame(['fan' => ['label' => 'Fan', 'health' => 'critical', 'side' => 'low']], $problem);
        $this->assertSame($problem, DeviceLimits::judge([], ['fan' => $limit], $problem));
        $this->assertSame($problem, DeviceLimits::judge($fan(90, 'percent'), ['fan' => $limit], $problem));
        $this->assertSame([], DeviceLimits::judge([], ['fan' => $limit], []));
        $this->assertSame('warning', DeviceLimits::judge($fan(1020), ['fan' => $limit], $problem)['fan']['health']);
        $this->assertSame([], DeviceLimits::judge($fan(1031), ['fan' => $limit], $problem));
        $this->assertSame([], DeviceLimits::judge([], [], $problem));
    }

    public function test_storages_at_the_address_of_a_device_and_chosen_ones_are_shown(): void
    {
        $device = $this->device();
        $device->forceFill(['host' => 'nas.example.com'])->save();
        $cluster = Cluster::factory()->create(['name' => 'dc1']);
        $node = Node::factory()->for($cluster)->create(['name' => 'pve1']);
        $share = fn (string $name, string $server, Cluster $on): NetworkStorage => tap((new NetworkStorage)->forceFill([
            'cluster_id' => $on->id, 'name' => $name, 'type' => 'nfs', 'server' => $server, 'target' => '/pve', 'content' => ['backup'], 'nodes' => [],
        ]))->save();
        $own = $share('nas', 'NAS.example.com.', $cluster);
        $second = $share('nas-10g', '192.0.2.20', $cluster);
        $far = $share('far', '192.0.2.20', Cluster::factory()->create(['name' => 'dc2']));
        (new Storage)->forceFill(['node_id' => $node->id, 'name' => 'nas', 'type' => 'nfs', 'content' => ['backup'], 'is_available' => false, 'unavailable_since' => now()])->save();

        $url = self::URL."/{$device->extension->key}/devices/{$device->uuid}";
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('storages', 1)
            ->where('storages.0.name', 'nas')->where('storages.0.state', 'unreachable')->where('storages.0.unreachable', ['pve1'])->where('storages.0.chosen', false)
            ->has('storage_choices', 2));

        $this->put("{$url}/storages", ['storages' => [$second->id, $far->id]])->assertSessionHasNoErrors();
        $this->assertSame(['far', 'nas-10g'], AuditLog::query()->where('action', 'extension_device.storages_changed')->sole()->properties['storages']);
        $this->get('/admin/network-storages')->assertInertia(fn (Assert $page) => $page->has('storages.data', 3)
            ->where('storages.data', fn ($rows): bool => collect($rows)->every(fn ($row): bool => ($row['devices'][0]['uuid'] ?? null) === $device->uuid)));

        $this->put("{$url}/storages", ['storages' => [$second->id]])->assertSessionHasNoErrors();
        $this->assertSame([$second->id], $device->networkStorages()->pluck('network_storages.id')->all());
        // Whoever sees one cluster sees its storages there, and no device of an extension.
        $limited = $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView, Permission::NodesView])->create(['scope_all' => false]));
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => AccessScope::CLUSTER, 'scope_id' => $cluster->id, 'effect' => AccessScope::INCLUDE]);
        $this->get('/admin/network-storages')->assertInertia(fn (Assert $page) => $page->has('storages.data', 2)->where('storages.data.0.devices', []));

        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView, Permission::ExtensionsManage])->create());
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('storages', null)->where('storage_choices', null));
        $this->put("{$url}/storages", ['storages' => []])->assertForbidden();
        $this->assertTrue(DeviceStorages::sameAddress('[2001:db8::1]', '2001:DB8:0::1'));
        $this->assertFalse(DeviceStorages::sameAddress(null, ''));
    }

    public function test_the_share_of_answered_readings_is_counted(): void
    {
        $device = $this->device();
        $history = app(DeviceHistory::class);
        $this->assertSame(['day' => null, 'week' => null, 'month' => null], $history->availability($device));
        foreach ([[1, true], [2, true], [3, false], [60 * 30, false], [60 * 24 * 20, true]] as [$minutes, $answered]) {
            $answered ? $history->record($device, [], now()->subMinutes($minutes)) : $history->missed($device, now()->subMinutes($minutes));
        }
        $this->assertSame(['day' => 66.66, 'week' => 50.0, 'month' => 60.0], $history->availability($device));
    }

    public function test_availability_counts_the_partial_first_hour_once_per_range(): void
    {
        $device = $this->device();
        $history = app(DeviceHistory::class);
        $history->record($device, [], now()->subDays(30)->subSecond());
        foreach ([1, 7, 30] as $days) {
            $history->missed($device, now()->subDays($days));
        }
        $history->record($device, [], now()->subDay()->subSecond());
        $history->record($device, [], now()->subDay()->addMinutes(39));
        $history->record($device, [], now());

        $this->assertSame(['day' => 66.66, 'week' => 60.0, 'month' => 50.0], $history->availability($device));
    }

    public function test_availability_includes_a_window_starting_on_the_hour(): void
    {
        $device = $this->device();
        $history = app(DeviceHistory::class);
        $this->travelTo('2027-02-12 11:00:00');
        $history->missed($device, now()->subDay());
        $history->record($device, [], now());

        $this->assertSame(['day' => 50.0, 'week' => 50.0, 'month' => 50.0], $history->availability($device));
    }

    public function test_only_a_device_that_does_not_answer_counts_as_missed(): void
    {
        $device = $this->device();
        $read = function (?int $status) use ($device): array {
            $this->travel(1)->hours();
            $this->answers($status);
            $device->refresh()->forceFill(['next_read_at' => now()])->save();
            $this->collect();

            return app(DeviceHistory::class)->availability($device);
        };
        $this->assertSame(100.0, $read(200)['day']);
        $this->assertSame(100.0, $read(401)['day']);
        $this->assertSame(50.0, $read(null)['day']);
    }

    public function test_the_responsible_administrator_is_named(): void
    {
        $device = $this->device();
        $url = self::URL."/{$device->extension->key}/devices/{$device->uuid}";
        $user = User::factory()->withTwoFactor()->create(['name' => 'Robin Example']);
        $this->put($url, $this->entered(['responsible' => (string) $user->id]))->assertSessionHasNoErrors();
        $user->forceFill(['disabled_at' => now()])->save();
        $this->put($url, $this->entered(['responsible' => (string) $user->id]))->assertSessionHasNoErrors();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('device.responsible.name', 'Robin Example'));
        $this->get('/admin/devices')->assertInertia(fn (Assert $page) => $page->where('devices.data.0.responsible', 'Robin Example'));

        $this->put($url, $this->entered())->assertSessionHasNoErrors();
        $this->assertNull($device->refresh()->responsible_id);
        $this->put($url, $this->entered(['responsible' => (string) $user->id]))->assertSessionHasErrors('responsible');
    }

    public function test_limits_are_checked_audited_and_only_for_managers(): void
    {
        $device = $this->device();
        $this->answers();
        $this->collect();
        $key = $device->refresh()->metrics[0]['key'];
        $url = self::URL."/{$device->extension->key}/devices/{$device->uuid}/limits";
        $this->put($url, ['metric' => $key, 'low_warning' => 30, 'high_warning' => 30])->assertSessionHasErrors('high_warning');
        $this->put($url, ['metric' => $key, 'high_warning' => 'hot'])->assertSessionHasErrors('high_warning');
        $this->put($url, ['metric' => $key, 'high_warning' => [1]])->assertSessionHasErrors('high_warning');
        $this->put($url, ['metric' => 'other', 'high_warning' => 1])->assertNotFound();
        $this->put($url, ['metric' => $key, 'high_warning' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0.0, (float) $device->refresh()->limits[$key]['high_warning']);
        $this->assertSame($key, AuditLog::query()->where('action', 'extension_device.limits_changed')->sole()->properties['metric']);
        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView])->create());
        $this->put($url, ['metric' => $key])->assertForbidden();
    }

    public function test_a_reply_does_not_end_a_hardware_problem_and_the_node_needs_no_package_files(): void
    {
        $admin = $this->notifications();
        $node = Node::factory()->create();
        $device = $this->device(changes: ['node' => $node->uuid]);
        foreach ([200, 500, 500, 500, 200] as $status) {
            $this->answers($status);
            $this->assertSame(1, $this->collect());
            $this->travel(5)->minutes();
        }

        Notification::assertSentToTimes($admin, AdminAlert::class, 3);
        $this->assertSame("device:{$device->id}:health", Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->open()->sole()->dedup_key);
        app(Extensions::class)->uninstall($device->extension);
        app()->setLocale('tr');
        $hardware = DeviceInventory::hardware($node, false);
        $this->assertSame('Sıcaklık sınırların dışında.', $hardware[0]['parts'][0]['problem']);
        $this->assertFalse($hardware[0]['is_enabled']);
        Notification::assertSentToTimes($admin, AdminAlert::class, 3);
    }

    public function test_only_the_third_consecutive_failure_is_announced_and_an_answer_ends_it(): void
    {
        $admin = $this->notifications();
        $location = Node::factory()->create()->cluster->location;
        $this->device(changes: ['location' => $location->uuid]);
        foreach ([500, 200, 500, null, 500, 500, 200] as $i => $status) {
            $this->answers($status, health: 'OK');
            $this->assertSame(1, $this->collect());
            $this->travel(5)->minutes();
            $this->assertCount($i < 4 ? 0 : ($i < 6 ? 1 : 2), Notification::sent($admin, AdminAlert::class));
        }

        $notice = Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->sole();
        $this->assertNotNull($notice->resolved_at);
        $this->assertStringContainsString($location->name, implode(' ', $notice->alert()->text('en')));
        $this->assertStringNotContainsString('192.0.2.10', (string) json_encode($notice));
    }

    public function test_a_failed_notification_leaves_the_reading_and_is_retried_even_when_not_due(): void
    {
        $admin = $this->notifications();
        $device = $this->device();
        $this->answers();
        Schema::rename('notices', 'unavailable_notices');
        try {
            $this->assertSame(1, $this->collect());
            $this->assertSame(StorageHealth::Critical, $device->refresh()->health);
            $this->assertNotNull($device->pending_notices);
            $this->assertSame(3, $device->readings()->count());
            Notification::assertNothingSent();
        } finally {
            Schema::rename('unavailable_notices', 'notices');
        }

        $this->assertSame(0, $this->collect());
        $this->assertNull($device->refresh()->pending_notices);
        $this->assertSame(0, $this->collect());
        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
        $message = Notification::sent($admin, AdminAlert::class)->sole();
        $this->assertTrue($message->deliverable());
        $message->delivery = -1; // A queued job whose transaction rolled back.
        $this->assertFalse($message->deliverable());
    }

    /** @return iterable<string, array{string}> */
    public static function stopped(): iterable
    {
        foreach (['pause', 'disable', 'uninstall', 'delete'] as $action) {
            yield $action => [$action];
        }
    }

    #[DataProvider('stopped')]
    public function test_stopping_monitoring_closes_the_notice_without_another_message(string $action): void
    {
        $admin = $this->notifications();
        $device = $this->device();
        $this->answers();
        $this->collect();
        $message = Notification::sent($admin, AdminAlert::class)->sole();
        $notice = Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->sole();
        $this->assertNull($notice->resolved_at);
        match ($action) {
            'pause' => $device->forceFill(['is_enabled' => false])->save(),
            'disable' => app(Extensions::class)->setEnabled($device->extension, false),
            'uninstall' => app(Extensions::class)->uninstall($device->extension),
            'delete' => $device->delete(),
        };
        $this->travel(2)->days();
        $this->assertSame(0, $this->collect());
        $this->assertNotNull($notice->refresh()->resolved_at);
        $this->assertFalse($message->deliverable());
        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
    }

    public function test_a_failure_never_repeats_the_sign_in(): void
    {
        File::replaceInFile('        $path =', "        throw new CollectFailed('Refused reader:secret.');\n        \$path =", $this->work.'/source/src/Extension.php');
        $this->answers();
        $device = $this->device();
        $this->assertSame(1, $this->collect());
        $this->assertSame('Refused …:….', $device->refresh()->error);
    }

    public function test_a_device_is_added_read_and_shown(): void
    {
        $this->answers();
        $device = $this->device();
        $this->assertSame(['1'], array_values($device->settings));
        $this->assertStringNotContainsString('secret', (string) $device->getRawOriginal('password'));

        $this->assertSame(1, $this->collect());
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('reader:secret')) && str_starts_with($request->url(), 'https://192.0.2.10/redfish/v1/'));
        $device->refresh();
        $this->assertSame([ExtensionDevice::OK, null, null], [$device->status, $device->error, $device->claimed_until]);
        $this->assertSame('2027-02-12 10:25:00', $device->next_read_at?->toDateTimeString());
        $this->assertSame(['readings' => 1], $device->state);
        $this->assertSame(0, $this->collect(), 'It is not due yet.');

        $this->travel(5)->minutes();
        $this->answers(degrees: 10);
        $this->assertSame(1, $this->collect());
        $this->assertSame(['readings' => 2], $device->refresh()->state);

        $metric = $device->metrics[0] ?? null;
        $this->assertNotNull($metric);
        $response = $this->get(self::URL."/{$device->extension->key}/devices/{$device->uuid}")->assertOk()->assertDontSee('"secret"', false);
        $response->assertInertia(fn (Assert $page) => $page->component('admin/extensions/Device')->where('device.status', 'ok')->where('device.has_password', true)
            ->missing('device.password')->has('device.metrics')->has('device.components')->where('device.health', $device->health->value));
        $points = fn (string $range): array => $this->getJson(self::URL."/{$device->extension->key}/devices/{$device->uuid}/readings?metric={$metric['key']}&range={$range}")->assertOk()->json('points');
        $this->assertCount(2, $points('day'));
        $this->assertEquals([$metric['value'] - 5, $metric['value'] - 10, $metric['value']], [$points('week')[0]['value'], $points('week')[0]['low'], $points('week')[0]['high']]);
        $this->assertCount(1, $points('year'));
        $this->assertSame('2027-02-12T10:00:00+00:00', $points('month')[0]['time']);
        $this->getJson(self::URL."/{$device->extension->key}/devices/{$device->uuid}/readings?metric=\"'&range=day")->assertStatus(422);

        $audit = AuditLog::query()->where('action', 'extension_device.created')->firstOrFail();
        $this->assertStringNotContainsString('reader', (string) json_encode($audit->properties));
    }

    /** @return iterable<string, array{int|null, string, int}> */
    public static function failures(): iterable
    {
        yield 'no answer' => [null, 'unreachable', 300];
        yield 'wrong password: asked again after an hour' => [401, 'denied', 3600];
        yield 'an answer it cannot use' => [500, 'failed', 300];
    }

    #[DataProvider('failures')]
    public function test_a_failed_reading_keeps_what_was_found_before(?int $status, string $expected, int $seconds): void
    {
        $this->answers();
        $device = $this->device();
        $this->collect();
        $before = $device->refresh()->metrics;

        $this->travel(5)->minutes();
        $this->answers($status);
        $this->collect();
        $device->refresh();
        $this->assertSame([$expected, $before], [$device->status, $device->metrics]);
        $this->assertNotNull($device->error);
        $this->assertSame((float) $seconds, now()->diffInSeconds($device->next_read_at));
        $this->assertSame('2027-02-12 10:20:00', $device->read_at?->toDateTimeString());
        // Only a device that does not answer leaves a reading, one without figures.
        $this->assertSame($expected === 'unreachable' ? 2 : 1, ExtensionReading::query()->where('resolution', 'raw')->count());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.devices', 1)->where('extensions.0.failing', 1));
    }

    /** @return iterable<string, array{Closure(ExtensionDevice): mixed}> */
    public static function interruptions(): iterable
    {
        yield 'the extension is disabled' => [fn (ExtensionDevice $device) => app(Extensions::class)->setEnabled($device->extension, false)];
        yield 'the extension is uninstalled' => [fn (ExtensionDevice $device) => app(Extensions::class)->uninstall($device->extension)];
        yield 'the device is deleted' => [fn (ExtensionDevice $device) => $device->delete()];
        yield 'another process took it' => [fn (ExtensionDevice $device) => $device->refresh()->forceFill(['claim' => 'another'])->save()];
        yield 'the device was changed' => [fn (ExtensionDevice $device) => $device->refresh()->forceFill(['claimed_until' => null])->save()];
    }

    #[DataProvider('interruptions')]
    public function test_a_reading_is_dropped_when_things_changed_meanwhile(Closure $change): void
    {
        $device = $this->device();
        $done = false;
        $this->answers(meanwhile: function () use (&$done, $change, $device): void {
            if (! $done) {
                $done = true;
                $change($device);
                // Not due again within this run.
                DB::table('extension_devices')->update(['next_read_at' => now()->addHour()]);
            }
        });
        $this->assertSame(0, $this->collect());
        $this->assertTrue($done);
        $this->assertSame(0, ExtensionReading::query()->count());
        $this->assertNull(ExtensionDevice::query()->find($device->id)?->read_at);
    }

    public function test_a_device_is_read_by_one_process_and_only_a_few_run(): void
    {
        $this->answers();
        $device = $this->device();
        $second = ExtensionDevice::query()->with('extension')->findOrFail($device->id);
        $reader = app(DeviceReader::class);
        $this->assertTrue($reader->read($device->load('extension')));
        $this->assertFalse($reader->read($second), 'Listed before the first took it.');

        $locks = array_map(fn (int $slot) => Cache::lock("read-extension-devices:{$slot}", 60), range(1, DeviceReader::SLOTS));
        array_map(fn ($lock) => $lock->get(), $locks);
        $this->assertNull($this->collect());
        array_map(fn ($lock) => $lock->release(), $locks);
    }

    public function test_disabled_extensions_and_devices_are_not_read(): void
    {
        $this->answers();
        $device = $this->device();
        $url = self::URL."/{$device->extension->key}";
        $this->put("{$url}/state", ['enabled' => false])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->collect());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'disabled'));
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('devices.data.0.reading', false));
        $this->post("{$url}/devices/{$device->uuid}/read")->assertStatus(409);

        $this->put("{$url}/state", ['enabled' => true]);
        $this->assertSame(1, $this->collect());
        $this->post("{$url}/devices/{$device->uuid}/read")->assertRedirect();
        $this->assertSame(1, $this->collect(), 'Read now does not wait for the interval.');

        $this->put("{$url}/devices/{$device->uuid}", $this->entered(['is_enabled' => false, 'password' => null]))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->collect());
        $this->assertSame(['extension.disabled', 'extension.enabled'], AuditLog::query()->whereIn('action', ['extension.disabled', 'extension.enabled'])->orderBy('id')->pluck('action')->all());
    }

    public function test_a_saved_password_goes_only_to_the_device_it_was_entered_for(): void
    {
        $device = $this->device();
        $url = self::URL."/{$device->extension->key}/devices/{$device->uuid}";
        $this->put($url, $this->entered(['name' => 'Rack 2', 'password' => null]))->assertSessionHasNoErrors();
        $this->assertSame(['Rack 2', 'secret'], [$device->refresh()->name, $device->password]);
        // Checked against a device someone else has changed since.
        $other = ExtensionDevice::query()->findOrFail($device->id);
        $other->forceFill(['host' => '192.0.2.12', 'password' => 'new'])->save();
        try {
            app(Devices::class)->save($device->extension, DevicePages::manifest($device->extension) ?? $this->fail(), $device, ['name' => 'x', 'host' => '192.0.2.10', 'port' => 443, 'username' => 'reader',
                'password' => null, 'public_key' => self::KEY, 'node_id' => null, 'location_id' => null, 'settings' => [], 'is_enabled' => true]);
            $this->fail('The password belongs to another address.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }
        $other->forceFill(['host' => '192.0.2.10', 'password' => 'secret'])->save();
        foreach ([['host' => '192.0.2.11'], ['port' => 8443], ['public_key' => null]] as $change) {
            $this->put($url, $this->entered([...$change, 'password' => null]))->assertSessionHasErrors('password');
        }
        $device->forceFill(['state' => ['session' => 'x']])->save();
        $this->put($url, $this->entered(['host' => '192.0.2.11', 'password' => 'other']))->assertSessionHasNoErrors();
        $this->assertSame(['192.0.2.11', 'other', null], [$device->refresh()->host, $device->password, $device->state]);
    }

    public function test_an_edit_checked_before_an_uninstall_brings_no_credentials_back(): void
    {
        $device = $this->device();
        $extension = $device->extension->load('currentVersion');
        $manifest = DevicePages::manifest($extension) ?? $this->fail();
        app(Extensions::class)->uninstall($extension->fresh() ?? $this->fail());
        $this->expectException(ValidationException::class);
        app(Devices::class)->save($extension, $manifest, $device, ['name' => 'x', 'host' => '192.0.2.10', 'port' => 443, 'username' => 'reader', 'password' => 'secret',
            'public_key' => self::KEY, 'node_id' => null, 'location_id' => null, 'settings' => [], 'is_enabled' => true]);
    }

    public function test_figures_with_numbers_as_keys_are_found_again(): void
    {
        $device = $this->device();
        $metric = fn (string $key, float $value): array => ['key' => $key, 'label' => 'Fan', 'value' => $value, 'unit' => 'rpm', 'component' => null];
        $history = app(DeviceHistory::class);
        $history->record($device, [$metric('0', 5.0), $metric('1', 7.0)], now());
        $this->assertSame([7.0, 7.0], [$history->series($device, '1', 'day')[0]['value'], $history->series($device, '1', 'year')[0]['value']]);
    }

    public function test_what_is_entered_is_checked(): void
    {
        $extension = $this->install($this->package(['settings' => [
            ['key' => 'level', 'type' => 'select', 'label' => ['en' => 'Level'], 'options' => ['low', 'high'], 'required' => true],
            ['key' => 'limit', 'type' => 'number', 'label' => ['en' => 'Limit']],
        ]]));
        $url = self::URL."/{$extension->key}/devices";
        foreach ([
            'host' => ['host' => '127.0.0.1'], 'port' => ['port' => 0], 'public_key' => ['public_key' => 'sha256//abc'], 'username' => ['username' => ''],
            'password' => ['password' => ''], 'settings.level' => ['settings' => ['level' => 'other']], 'settings.limit' => ['settings' => ['level' => 'low', 'limit' => 'many']],
        ] as $field => $change) {
            $this->post($url, $this->entered(['settings' => ['level' => 'low'], ...$change]))->assertSessionHasErrors($field);
        }
        $this->post($url, $this->entered(['settings' => []]))->assertSessionHasErrors('settings.level');
        $this->assertSame(0, ExtensionDevice::query()->count());
        $this->device($extension, ['settings' => ['level' => 'high', 'limit' => '1.5', 'unknown' => 'x']]);
        $this->assertEquals(['level' => 'high', 'limit' => 1.5], ExtensionDevice::query()->firstOrFail()->settings);
    }

    public function test_a_device_that_cannot_be_claimed_is_tried_once_per_run(): void
    {
        Exceptions::fake();
        $this->device();
        Schema::dropColumns('extension_devices', ['claim']);

        $this->assertSame(0, app(DeviceReader::class)->collect());

        Exceptions::assertReportedCount(1);
    }

    public function test_a_newer_version_replaces_the_installed_one(): void
    {
        $this->answers();
        $device = $this->device();
        $extension = $device->extension;
        $this->collect();
        $other = $this->install($this->package(['id' => 'second-device', 'name' => 'Second', 'dependencies' => [$extension->key => '<2.0.0']]));

        $inspect = fn ($file) => $this->from(self::URL)->post(self::URL.'/inspect', ['package' => $file])->getSession()->get('extension_inspection');
        $first = ['id' => $extension->key, 'name' => 'Sample sensors', 'dependencies' => []];
        $this->assertSame(['Version :version is installed. Choose a newer one.'], array_column($inspect($this->package([...$first, 'version' => '1.0.0']))['objections'], 'key'));
        $this->assertSame([':name needs version :range of it.'], array_column($inspect($this->package([...$first, 'version' => '2.0.0']))['objections'], 'key'));

        $new = $this->package([...$first, 'version' => '1.1.0', 'requests' => ['GET /redfish/v1/*', 'GET /new'],
            'settings' => [['key' => 'zone', 'type' => 'text', 'label' => ['en' => 'Zone'], 'required' => true]]]);
        $seen = $inspect($new);
        $this->assertSame([], $seen['objections']);
        $this->assertSame(['from' => '1.0.0', 'requests' => ['GET /new'], 'connection' => null, 'unencrypted' => false], $seen['changes']);
        $this->assertTrue($seen['expands']);
        $this->post(self::URL, ['package' => $new, 'digest' => $seen['digest'], 'from' => '1.0.0', 'expansion' => true])->assertSessionHasNoErrors();

        $extension->refresh();
        $this->assertSame('1.1.0', $extension->currentVersion?->version);
        $this->assertSame(['1.0.0', '1.1.0'], $extension->versions()->orderBy('id')->pluck('version')->all(), 'The version before is kept.');
        $this->assertDirectoryDoesNotExist($this->packages->path($extension->key, '1.0.0'));
        $this->assertSame('secret', $device->refresh()->password);
        $this->assertSame('1.0.0', AuditLog::query()->where('action', 'extension.updated')->firstOrFail()->properties['from']);

        // The new version asks for a setting the device does not have.
        $this->collect();
        $this->assertSame([ExtensionDevice::BLOCKED, 'The device needs settings. Edit it.'], [$device->refresh()->status, $device->error]);
        $this->get(self::URL."/{$extension->key}/devices/{$device->uuid}")->assertInertia(fn (Assert $page) => $page->where('device.error', 'The device needs these settings: Zone. Edit it.'));
        $this->put(self::URL."/{$extension->key}/devices/{$device->uuid}", $this->entered(['password' => null, 'settings' => ['zone' => 'a']]))->assertSessionHasNoErrors();
        $this->assertSame(ExtensionDevice::WAITING, $device->refresh()->status);
        $this->assertNotNull($other->fresh());
    }

    public function test_uninstalling_erases_the_credentials_and_keeps_the_history(): void
    {
        $this->answers();
        $device = $this->device();
        $extension = $device->extension;
        $this->collect();
        $url = self::URL."/{$extension->key}";
        $this->delete("{$url}/history", ['confirm' => $extension->key])->assertSessionHasErrors('package');

        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSame([null, null, null, false], [$device->refresh()->password, $device->username, $device->state, $device->is_enabled]);
        $this->assertSame(0, $extension->versions()->count());
        $this->assertSame(3, ExtensionReading::query()->count());
        $this->assertSame(0, $this->collect());
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('extension.state', 'uninstalled')->where('form', null)->has('devices.data', 1));
        $this->get("{$url}/devices/{$device->uuid}")->assertOk();
        $this->post("{$url}/devices", $this->entered())->assertStatus(409);

        // Another publisher may not take it over; the same one goes on with it.
        $foreign = $this->package(seed: 'x');
        $this->post(self::URL, ['package' => $foreign, 'digest' => $this->digest($foreign), 'trusted' => true])->assertSessionHasErrors('package');
        $this->assertSame($extension->id, $this->install($this->package())->id);
        $this->put("{$url}/devices/{$device->uuid}", $this->entered(['password' => null]))->assertSessionHasErrors('password');
        $this->put("{$url}/devices/{$device->uuid}", $this->entered())->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->assertSame(1, $this->collect());
        $this->assertSame(2, ExtensionReading::query()->where('resolution', 'raw')->count());

        $this->delete($url);
        $this->delete("{$url}/history", ['confirm' => 'other'])->assertSessionHasErrors('confirm');
        $this->delete("{$url}/history", ['confirm' => $extension->key])->assertSessionHasNoErrors()->assertRedirect(self::URL);
        $this->assertSame([0, 0, 0], [Extension::query()->count(), ExtensionDevice::query()->count(), ExtensionReading::query()->count()]);
        $this->assertSame(1, AuditLog::query()->where('action', 'extension.history_deleted')->firstOrFail()->properties['devices']);
    }

    public function test_a_device_is_deleted_with_its_history(): void
    {
        $this->answers();
        $device = $this->device();
        $this->collect();
        $this->delete(self::URL."/{$device->extension->key}/devices/{$device->uuid}")->assertRedirect(self::URL."/{$device->extension->key}");
        $this->assertSame([0, 0], [ExtensionDevice::query()->count(), ExtensionReading::query()->count()]);
    }

    public function test_old_readings_are_pruned_by_their_resolution(): void
    {
        $device = $this->device();
        foreach (['raw' => [29, 31], 'hour' => [31, 761], 'day' => [400, 761]] as $resolution => $ages) {
            foreach ($ages as $age) {
                (new ExtensionReading)->forceFill(['extension_device_id' => $device->id, 'resolution' => $resolution, 'starts_at' => now()->subDays($age), 'figures' => ['a' => 1]])->save();
            }
        }
        $this->artisan('model:prune', ['--model' => [ExtensionReading::class]])->assertSuccessful();
        $this->assertSame(['raw', 'hour', 'day'], ExtensionReading::query()->orderBy('id')->pluck('resolution')->all());
    }

    public function test_days_follow_the_time_zone_of_the_panel(): void
    {
        $device = $this->device();
        PanelSettings::save(['timezone' => 'Europe/Istanbul']);
        app(DeviceHistory::class)->record($device, [['key' => 'a', 'label' => 'A', 'value' => 1.0, 'unit' => 'watt', 'component' => null]], now()->setTime(22, 30));
        $this->assertSame('2027-02-12 21:00:00', ExtensionReading::query()->where('resolution', 'day')->firstOrFail()->starts_at->toDateTimeString());
    }

    public function test_the_certificate_of_a_device_is_shown_before_it_is_trusted(): void
    {
        try {
            DeviceCertificate::of('127.0.0.1', 443);
            $this->fail('This host itself is never a device.');
        } catch (RuntimeException) {
        }
        $route = @stream_socket_client('udp://192.0.2.1:9');
        $own = $route === false ? '' : (string) strstr((string) stream_socket_get_name($route, false), ':', true);
        if ($own === '' || str_starts_with($own, '127.')) {
            $this->markTestSkipped('This machine has no address of its own.');
        }
        try {
            DeviceCertificate::of($own, 443);
            $this->fail('Nor is one of its own addresses.');
        } catch (RuntimeException) {
        }
        // The device of this test runs on this machine.
        $this->app->bind(DeviceAddress::class, fn () => new class extends DeviceAddress
        {
            protected function own(): array
            {
                return [];
            }
        });
        // It prefers a weak DH group, as older controllers do.
        $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/extensions/tls-device.php', 'weak'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            [$port, $key] = explode(' ', trim((string) fgets($pipes[1])));
            $extension = $this->install($this->package());
            $page = self::URL."/{$extension->key}";
            $this->from($page)->post("{$page}/certificate", ['host' => $own, 'port' => $port])->assertSessionHasNoErrors()->assertRedirect($page);
            $this->get($page)->assertInertia(fn (Assert $page) => $page->where('certificate.public_key', $key)->where('certificate.subject', 'device')->where('certificate.host', $own));
        } finally {
            proc_terminate($process);
        }
        $this->post("{$page}/certificate", ['host' => '192.0.2.10', 'port' => 70000])->assertSessionHasErrors('port');
    }

    public function test_only_managers_change_devices_and_the_scope_is_kept(): void
    {
        $device = $this->device();
        $url = self::URL."/{$device->extension->key}";
        $node = Node::factory()->create();
        $this->put("{$url}/devices/{$device->uuid}", $this->entered(['node' => $node->uuid]))->assertSessionHasNoErrors();
        $this->assertSame($node->id, $device->refresh()->node_id);
        $this->assertSame(StorageHealth::Unknown, $device->health);

        $this->signIn($viewer = User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView])->create());
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('manage', false)->where('form', null)->has('devices.data', 1));
        $this->get("{$url}/devices/{$device->uuid}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('device.username', '')->where('device.has_password', true));
        $this->post("{$url}/devices", $this->entered())->assertForbidden();
        $this->put("{$url}/devices/{$device->uuid}", $this->entered())->assertForbidden();
        $this->delete("{$url}/history", ['confirm' => 'x'])->assertForbidden();
        $this->assertNotNull($viewer);

        // A change without a password confirmed lately.
        $this->signIn($this->manager())->id;
        $this->withSession(['auth.password_confirmed_at' => 0])->post("{$url}/devices", $this->entered())->assertRedirect(route('password.confirm'));

        $second = $this->signIn(User::factory()->withTwoFactor()->create());
        $foreign = $this->install($this->package(['id' => 'second-device']));
        $this->get(self::URL."/{$foreign->key}/devices/{$device->uuid}")->assertNotFound();
        $this->assertNotNull($second);
    }

    public function test_a_figure_that_recovers_from_one_end_is_not_yet_beyond_the_other(): void
    {
        $limit = ['label' => 'Voltage', 'unit' => 'volt', 'low_critical' => null, 'low_warning' => 90.0, 'high_warning' => 110.0, 'high_critical' => null];
        $volts = fn (float $value): array => [['key' => 'v', 'label' => 'Voltage', 'value' => $value, 'unit' => 'volt', 'component' => null]];
        $low = DeviceLimits::judge($volts(89), ['v' => $limit], []);
        $this->assertSame([], DeviceLimits::judge($volts(109), ['v' => $limit], $low));
        $this->assertSame('low', DeviceLimits::judge($volts(92), ['v' => $limit], $low)['v']['side']);
        $this->assertSame('high', DeviceLimits::judge($volts(110), ['v' => $limit], $low)['v']['side']);
        // Kept before the end was recorded.
        $this->assertNotSame([], DeviceLimits::judge($volts(109), ['v' => $limit], ['v' => ['label' => 'Voltage', 'health' => 'warning']]));
    }
}
