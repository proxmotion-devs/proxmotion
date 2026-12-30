<?php

declare(strict_types=1);

namespace Tests\Feature\Energy;

use App\Domain\Access\AccessScope;
use App\Domain\Energy\EnergyOverview;
use App\Domain\Energy\EnergyRecorder;
use App\Domain\Extensions\DeviceHistory;
use App\Domain\Extensions\Devices;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\EnergyHour;
use App\Models\EnergyTariff;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\Node;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Extensions\ExtensionTestCase;

/** What devices consumed and what it costs (docs/adr/0110). */
final class EnergyTest extends ExtensionTestCase
{
    private Extension $extension;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-11 00:00:00');
        $this->signIn(User::query()->firstOrFail());
        $this->extension = $this->install($this->package());
        $this->node = Node::factory()->create();
    }

    /** @param array<string, mixed> $changes */
    private function device(array $changes = []): ExtensionDevice
    {
        $device = new ExtensionDevice;
        $device->forceFill([
            'extension_id' => $this->extension->id, 'name' => 'Node BMC', 'node_id' => $this->node->id, 'host' => 'bmc.example.com', 'port' => 443,
            'settings' => [], 'health' => 'ok', 'status' => 'ok', 'next_read_at' => now(), 'metrics' => [$this->watts(350)], ...$changes,
        ])->save();

        return $device->refresh();
    }

    /** @return array{key: string, label: string, value: float, unit: string, component: string|null} */
    private function watts(float $value, string $key = 'power.input_watts'): array
    {
        return ['key' => $key, 'label' => 'Input power', 'value' => $value, 'unit' => 'watt', 'component' => null];
    }

    /** @return array{key: string, label: string, value: float, unit: string, component: string|null} */
    private function meter(float $value): array
    {
        return ['key' => 'energy.consumed_kwh', 'label' => 'Meter', 'value' => $value, 'unit' => 'kwh', 'component' => null];
    }

    /** @param array{key: string, label: string, value: float, unit: string, component: string|null} ...$metrics */
    private function read(ExtensionDevice $device, string $at, array ...$metrics): void
    {
        app(DeviceHistory::class)->record($device, array_values($metrics), CarbonImmutable::parse($at, 'UTC'), 300);
    }

    /** Every five minutes at the same power, both ends included. */
    private function constant(ExtensionDevice $device, string $from, string $to, float $watts = 350): void
    {
        $end = CarbonImmutable::parse($to, 'UTC');
        for ($at = CarbonImmutable::parse($from, 'UTC'); $at->lte($end); $at = $at->addMinutes(5)) {
            (new EnergyRecorder)->record($device, [$this->watts($watts)], $at, 300);
        }
    }

    /** @return array<string, mixed> */
    private function tariff(array $changes = []): array
    {
        return [...['target' => 'location:'.$this->node->cluster->location->uuid, 'valid_from' => '2027-01-01', 'currency' => 'TRY', 'price' => '9.90',
            'vat' => '20', 'inclusive' => false, 'billing_day' => 1], ...$changes];
    }

    /** @return array<string, float> kWh by hour */
    private function hours(): array
    {
        return EnergyHour::query()->orderBy('starts_at')->get()
            ->mapWithKeys(fn (EnergyHour $hour): array => [(string) $hour->getAttribute('starts_at') => round((float) $hour->getAttribute('kwh_units') / EnergyRecorder::PER_KWH, 6)])->all();
    }

    public function test_a_day_of_constant_power_costs_what_it_should(): void
    {
        $this->post('/admin/energy/tariffs', $this->tariff())->assertSessionHasNoErrors();
        $this->constant($this->device(), '2027-03-10 00:00', '2027-03-11 00:00');

        $this->assertCount(24, $this->hours());
        $this->assertSame([0.35], array_values(array_unique($this->hours())));
        $this->get('/admin/energy?period=custom&from=2027-03-10&to=2027-03-10')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/energy/Index')->where('summary.kwh', '8.40')->where('summary.methods', ['estimated'])
            ->where('summary.amounts', [['currency' => 'TRY', 'kwh' => '8.40', 'net' => '83.16', 'vat' => '16.63', 'gross' => '99.79']])
            ->where('summary.coverage', fn (int|float $percent): bool => (float) $percent === 100.0)
            ->where('daily', [['date' => '2027-03-10', 'kwh' => '8.40']])->has('devices.data', 1)->where('devices.data.0.figure', 'power.input_watts'));
        // Nine of ten days have no readings: nothing is projected from one.
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.projection', null));
    }

    public function test_a_month_is_projected_only_with_enough_coverage(): void
    {
        $this->constant($this->device(), '2027-03-01 00:00', '2027-03-11 00:00');
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.projection', '260.40')
            ->where('summary.amounts', [['currency' => null, 'kwh' => '84.00', 'net' => null, 'vat' => null, 'gross' => null]]));
    }

    public function test_the_projection_of_two_devices_is_the_sum_of_theirs(): void
    {
        foreach (['First', 'Second'] as $name) {
            $this->constant($this->device(['name' => $name]), '2027-03-01 00:00', '2027-03-11 00:00');
        }
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.projection', '520.80')->where('devices.data.0.projection', '260.40'));
    }

    public function test_a_meter_counts_differences_and_a_reset_adds_nothing(): void
    {
        $device = $this->device(['metrics' => [$this->meter(100), $this->watts(350)]]);
        $this->read($device, '2027-03-10 10:00', $this->meter(100.0), $this->watts(9000));
        $this->read($device, '2027-03-10 10:05', $this->meter(100.5), $this->watts(9000));
        $this->read($device, '2027-03-10 10:10', $this->meter(3.0), $this->watts(9000));
        $this->read($device, '2027-03-10 10:15', $this->meter(3.25), $this->watts(9000));
        // The same reading again, and one from before it.
        $this->read($device, '2027-03-10 10:15', $this->meter(99.0), $this->watts(9000));
        $this->read($device, '2027-03-10 10:12', $this->meter(99.0), $this->watts(9000));

        $hour = EnergyHour::query()->sole();
        $this->assertSame(['2027-03-10 10:00:00' => 0.75], $this->hours());
        $this->assertSame('measured', $hour->getAttribute('method'));
        $this->assertSame(600, (int) $hour->getAttribute('seconds'));
        $this->assertTrue((bool) $hour->getAttribute('reset'));
        $this->assertFalse((bool) $hour->getAttribute('gap'));
    }

    public function test_power_adds_nothing_over_a_gap_and_a_meter_is_marked_uncertain(): void
    {
        $device = $this->device();
        $this->read($device, '2027-03-10 10:30', $this->watts(1000));
        $this->read($device, '2027-03-10 12:30', $this->watts(1000));
        $this->assertSame([0.0, 0.0, 0.0], array_values($this->hours()));
        $this->assertSame(0, (int) EnergyHour::query()->sum('seconds'));
        $this->assertSame(3, EnergyHour::query()->where('gap', true)->where('uncertain', false)->count());

        EnergyHour::query()->delete();
        $other = $this->device(['metrics' => [$this->meter(1)]]);
        $this->read($other, '2027-03-10 10:30', $this->meter(1));
        $this->read($other, '2027-03-10 12:30', $this->meter(5));
        $this->assertSame([1.0, 2.0, 1.0], array_values($this->hours()));
        $this->assertSame(7200, (int) EnergyHour::query()->sum('seconds'));
        $this->assertSame(3, EnergyHour::query()->where('gap', true)->where('uncertain', true)->count());
    }

    public function test_days_begin_at_local_midnight_also_inside_an_hour_and_when_clocks_change(): void
    {
        PanelSettings::save(['timezone' => 'Asia/Kolkata']);
        $device = $this->device();
        $this->read($device, '2027-03-09 18:25', $this->watts(1200));
        $this->read($device, '2027-03-09 18:35', $this->watts(1200));
        $this->assertSame(['2027-03-09 18:00:00' => 0.1, '2027-03-09 18:30:00' => 0.1], $this->hours());
        $this->get('/admin/energy?period=custom&from=2027-03-09&to=2027-03-10')->assertInertia(fn (Assert $page) => $page
            ->where('daily', [['date' => '2027-03-09', 'kwh' => '0.10'], ['date' => '2027-03-10', 'kwh' => '0.10']]));

        // 28 March 2027 has 23 hours in Berlin.
        EnergyHour::query()->delete();
        PanelSettings::save(['timezone' => 'Europe/Berlin']);
        $this->travelTo('2027-03-30 12:00:00');
        $this->constant($this->device(['name' => 'Berlin']), '2027-03-27 23:00', '2027-03-28 22:00', 1000);
        $this->get('/admin/energy?period=custom&from=2027-03-28&to=2027-03-28')->assertInertia(fn (Assert $page) => $page
            ->where('daily', [['date' => '2027-03-28', 'kwh' => '23.00']])
            ->where('devices.data.0.coverage', fn (int|float $percent): bool => (float) $percent === 100.0));
    }

    public function test_prices_keep_to_their_dates_and_currencies_are_never_added(): void
    {
        $this->post('/admin/energy/tariffs', $this->tariff(['price' => '1', 'vat' => '0']))->assertSessionHasNoErrors();
        $this->post('/admin/energy/tariffs', $this->tariff(['price' => '2', 'vat' => '0', 'valid_from' => '2027-03-10']))->assertSessionHasNoErrors();
        $this->constant($this->device(), '2027-03-09 12:00', '2027-03-10 12:00', 1000);
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.amounts.0.net', '36.00'));

        // The node's own rate replaces that of its location from its date on.
        $this->post('/admin/energy/tariffs', $this->tariff(['target' => 'node:'.$this->node->uuid, 'price' => '1.20', 'currency' => 'EUR', 'inclusive' => true,
            'valid_from' => '2027-03-10']))->assertSessionHasNoErrors();
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.kwh', '24.00')->where('summary.amounts', [
            ['currency' => 'TRY', 'kwh' => '12.00', 'net' => '12.00', 'vat' => '0.00', 'gross' => '12.00'],
            ['currency' => 'EUR', 'kwh' => '12.00', 'net' => '12.00', 'vat' => '2.40', 'gross' => '14.40'],
        ]));
        $this->get(route('admin.nodes.show', $this->node))->assertInertia(fn (Assert $page) => $page->where('energy.kwh', '24.00')->has('energy.amounts', 2));
    }

    public function test_changing_a_rate_that_applied_needs_a_confirmation_and_is_audited(): void
    {
        $this->post('/admin/energy/tariffs', $this->tariff())->assertSessionHasNoErrors();
        $this->post('/admin/energy/tariffs', $this->tariff())->assertSessionHasErrors('valid_from');
        $this->post('/admin/energy/tariffs', $this->tariff(['currency' => 'XXX', 'price' => '1.1234567', 'vat' => '101', 'billing_day' => 29]))
            ->assertSessionHasErrors(['currency', 'price', 'vat', 'billing_day']);
        $rate = EnergyTariff::query()->sole();
        $url = "/admin/energy/tariffs/{$rate->uuid}";
        $this->put($url, $this->tariff(['price' => '5']))->assertSessionHasErrors('confirm');
        $this->delete($url)->assertSessionHasErrors('confirm');
        $this->assertSame('9.90', $rate->refresh()->price);
        $this->put($url, $this->tariff(['price' => '5', 'confirm' => true]))->assertSessionHasNoErrors();
        $this->assertSame('5', $rate->refresh()->price);
        $this->delete($url, ['confirm' => true])->assertSessionHasNoErrors();
        $this->assertSame(0, EnergyTariff::query()->count());

        $this->post('/admin/energy/tariffs', $this->tariff(['valid_from' => '2027-04-01']))->assertSessionHasNoErrors();
        $this->delete('/admin/energy/tariffs/'.EnergyTariff::query()->sole()->uuid)->assertSessionHasNoErrors();
        $this->assertSame(['energy.tariff_added', 'energy.tariff_updated', 'energy.tariff_deleted', 'energy.tariff_added', 'energy.tariff_deleted'],
            AuditLog::query()->where('action', 'like', 'energy.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_source_is_chosen_by_hand_and_a_change_starts_a_new_interval(): void
    {
        $device = $this->device(['metrics' => [$this->watts(100), $this->watts(200, 'outlet.1')]]);
        $this->read($device, '2027-03-10 10:00', $this->watts(100), $this->watts(200, 'outlet.1'));
        $url = "/admin/energy/devices/{$device->uuid}";
        $this->put($url, ['source' => '@missing'])->assertSessionHasErrors('source');
        $this->put($url, ['source' => '@outlet.1'])->assertSessionHasNoErrors();
        $device->refresh();
        $this->read($device, '2027-03-10 10:05', $this->watts(100), $this->watts(200, 'outlet.1'));
        $this->assertSame([], $this->hours());
        $this->read($device, '2027-03-10 10:10', $this->watts(100), $this->watts(200, 'outlet.1'));
        $this->assertSame([0.016667], array_values($this->hours()));
        $this->put($url, ['source' => 'none'])->assertSessionHasNoErrors();
        $this->read($device->refresh(), '2027-03-10 10:15', $this->watts(100), $this->watts(200, 'outlet.1'));
        $this->assertSame([0.016667], array_values($this->hours()));
        $this->assertSame(2, AuditLog::query()->where('action', 'energy.source_changed')->count());

        // Another address is another device.
        $this->put($url, ['source' => 'auto']);
        $this->read($device->refresh(), '2027-03-10 10:20', $this->watts(100));
        $this->assertNotNull($device->refresh()->energy_at);
        app(Devices::class)->save($this->extension, $this->extension->currentVersion->parsedManifest(), $device, [
            ...$device->only(['name', 'node_id', 'location_id', 'port', 'public_key', 'settings', 'is_enabled']), 'host' => 'other.example.com', 'username' => 'reader', 'password' => 'secret']);
        $this->assertNull($device->refresh()->energy_at);
    }

    public function test_permissions_and_scope_hold_on_every_page(): void
    {
        $device = $this->device();
        $this->constant($device, '2027-03-10 00:00', '2027-03-10 02:00');
        $this->post('/admin/energy/tariffs', $this->tariff())->assertSessionHasNoErrors();
        $rate = EnergyTariff::query()->sole();

        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::NodesView, Permission::ReportsView, Permission::ReportsExport])->create());
        foreach (['/admin/energy', '/admin/reports/energy', '/admin/reports/energy/energy.csv'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->get('/admin/reports/capacity')->assertOk();
        $this->get(route('admin.nodes.show', $this->node))->assertInertia(fn (Assert $page) => $page->where('energy', null));

        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::EnergyView])->create());
        $this->get('/admin/energy')->assertOk()->assertInertia(fn (Assert $page) => $page->where('editor', null)->where('devices.data.0.choices', []));
        $this->put("/admin/energy/devices/{$device->uuid}", ['source' => 'none'])->assertForbidden();
        $this->delete("/admin/energy/tariffs/{$rate->uuid}", ['confirm' => true])->assertForbidden();

        $limited = User::factory()->withTwoFactor()->withPermissions([Permission::EnergyView, Permission::EnergyManage, Permission::ReportsView, Permission::ReportsExport])
            ->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => AccessScope::NODE, 'scope_id' => Node::factory()->create()->id, 'effect' => AccessScope::INCLUDE]);
        $this->signIn($limited);
        $this->get('/admin/energy')->assertOk()->assertInertia(fn (Assert $page) => $page->has('devices.data', 0)->where('summary.kwh', null)->has('editor.tariffs.data', 0));
        $this->put("/admin/energy/devices/{$device->uuid}", ['source' => 'none'])->assertNotFound();
        $this->delete("/admin/energy/tariffs/{$rate->uuid}", ['confirm' => true])->assertNotFound();
        $this->post('/admin/energy/tariffs', $this->tariff(['valid_from' => '2027-02-01']))->assertNotFound();
        $this->assertStringNotContainsString('Node BMC', $this->get('/admin/reports/energy/energy.csv')->assertOk()->streamedContent());
        $this->assertSame(1, EnergyTariff::query()->count());
    }

    public function test_the_report_has_a_line_per_device_and_day(): void
    {
        $this->post('/admin/energy/tariffs', $this->tariff())->assertSessionHasNoErrors();
        $this->constant($this->device(['name' => '=Node BMC']), '2027-03-09 00:00', '2027-03-10 12:00');
        $this->get('/admin/reports/energy')->assertOk()->assertInertia(fn (Assert $page) => $page->has('tables.0.rows', 2)
            ->where('tables.0.rows.0.day', '2027-03-09')->where('tables.0.rows.0.kwh', '8.40')->where('tables.0.rows.0.gross', '99.79')
            ->where('tables.0.rows.1.coverage', fn (int|float $percent): bool => (float) $percent === 50.0));
        $csv = $this->get('/admin/reports/energy/energy.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=Node BMC", $csv);
        $this->assertStringContainsString('83.16', $csv);
    }

    public function test_ranges_are_checked_and_old_hours_pruned(): void
    {
        foreach (['period=custom', 'period=custom&from=2027-03-10&to=2027-03-09', 'period=custom&from=2027-03-10&to=2027-03-12', 'period=custom&from=2020-01-01&to=2020-02-01', 'period=year'] as $query) {
            $this->getJson('/admin/energy?'.$query)->assertUnprocessable();
        }
        foreach (['today', 'month', 'cycle', 'last'] as $period) {
            $this->get('/admin/energy?period='.$period)->assertOk();
        }
        $this->constant($this->device(), '2027-03-10 00:00', '2027-03-10 02:00');
        $this->travelTo('2029-03-10 01:30:00');
        (new EnergyHour)->pruneAll();
        $this->assertSame(['2027-03-10 01:00:00'], array_keys($this->hours()));
    }

    public function test_devices_measured_for_different_times_are_projected_each_by_its_own(): void
    {
        $this->constant($this->device(['name' => 'First']), '2027-03-01 00:00', '2027-03-11 00:00', 1000);
        $this->constant($this->device(['name' => 'Second']), '2027-03-03 00:00', '2027-03-11 00:00', 100);
        $this->get('/admin/energy')->assertInertia(fn (Assert $page) => $page->where('summary.projection', '818.40'));
    }

    public function test_a_device_that_is_moved_takes_no_past_cost_with_it(): void
    {
        $other = Node::factory()->create(['name' => 'pve9']);
        $this->post('/admin/energy/tariffs', $this->tariff(['price' => '1']))->assertSessionHasNoErrors();
        $this->post('/admin/energy/tariffs', $this->tariff(['price' => '3', 'target' => 'location:'.$other->cluster->location->uuid]))->assertSessionHasNoErrors();
        $device = $this->device();
        $this->constant($device, '2027-03-09 00:00', '2027-03-10 00:00', 1000);
        $device->forceFill(['node_id' => $other->id])->save();
        $this->constant($device->refresh(), '2027-03-10 00:05', '2027-03-11 00:00', 1000);

        $this->get('/admin/energy?period=custom&from=2027-03-09&to=2027-03-09')->assertInertia(fn (Assert $page) => $page->where('summary.amounts.0.net', '24.00'));
        $this->get('/admin/reports/energy')->assertInertia(fn (Assert $page) => $page->where('tables.0.rows.0.node', $this->node->name)
            ->where('tables.0.rows.0.net', '24.00')->where('tables.0.rows.1.node', 'pve9'));
        $this->assertSame('24.00', app(EnergyOverview::class)->node($this->node)['kwh'] ?? null);
        $this->assertSame('24.00', app(EnergyOverview::class)->node($other)['kwh'] ?? null);

        // Whoever may see only the new place does not learn the name of the old one.
        $scoped = User::factory()->withTwoFactor()->withPermissions([Permission::EnergyView, Permission::ReportsView])->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $scoped->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $other->id, 'effect' => AccessScope::INCLUDE]);
        $this->signIn($scoped);
        $this->get('/admin/reports/energy')->assertOk()->assertInertia(fn (Assert $page) => $page->where('tables.0.rows.0.node', null)->where('tables.0.rows.1.node', 'pve9'));
    }
}
