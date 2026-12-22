<?php

declare(strict_types=1);

namespace Tests\Feature\Time;

use App\Domain\Backups\BackupSchedules;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\Settings\PanelSettings;
use App\Domain\Usage\TrafficPeriods;
use App\Models\User;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The time zone of Panel settings > General (docs/adr/0077). */
class PanelTimeZoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.time.zone' => 'Europe/Istanbul']);
    }

    public function test_windows_periods_and_schedules_follow_it(): void
    {
        config(['proxmotion.backups.window_start' => '01:00', 'proxmotion.backups.window_end' => '06:00']);

        $window = BackupSchedules::windowAt(CarbonImmutable::parse('2026-12-21 22:30:00', 'UTC'));
        $this->assertNotNull($window);
        $this->assertSame('2026-12-21T22:00:00+00:00', $window[0]->utc()->toIso8601String());
        $this->assertNull(BackupSchedules::windowAt(CarbonImmutable::parse('2026-12-22 04:00:00', 'UTC')));

        $this->assertSame('2027-01-01', TrafficPeriods::start(CarbonImmutable::parse('2026-12-31 21:30:00', 'UTC'))->toDateString());

        PanelSettings::save(['panel_backup_schedule' => 'daily', 'panel_backup_time' => '02:30']);
        $due = app(PanelBackups::class)->due(CarbonImmutable::parse('2026-12-21 23:45:00', 'UTC'));
        $this->assertSame('2026-12-21T23:30:00+00:00', $due?->utc()->toIso8601String());
    }

    public function test_pages_get_it_and_an_unknown_one_falls_back_to_utc(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->get(route('admin.settings.edit', 'general'))
            ->assertSee('<meta name="server-time" content="', false)
            ->assertInertia(fn (Assert $page) => $page->where('timezone', 'Europe/Istanbul')->where('settings.timezone', 'Europe/Istanbul')->has('timezones'));

        config(['proxmotion.time.zone' => 'Mars/Olympus']);
        $this->assertSame('UTC', PanelTime::zone());
    }
}
