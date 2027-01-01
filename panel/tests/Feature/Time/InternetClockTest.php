<?php

declare(strict_types=1);

namespace Tests\Feature\Time;

use App\Console\Commands\MeasureClock;
use App\Domain\Health\PanelHealthSource;
use App\Domain\Settings\PanelSettings;
use App\Support\Time\ClockedGoogle2FA;
use App\Support\Time\InternetClock;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** The panel's time corrected with internet time (docs/adr/0077). */
class InternetClockTest extends TestCase
{
    use RefreshDatabase;

    private const array SOURCES = ['https://a.example.com', 'https://b.example.com', 'https://c.example.com'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.time.internet' => true, 'proxmotion.time.sources' => self::SOURCES]);
        $this->clean();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        @unlink(InternetClock::file());
        InternetClock::forget();
    }

    /** @param  array<string, int|null>  $ahead  seconds the internet is ahead of this host, per host; null: no answer */
    private function internet(array $ahead): void
    {
        Http::fake(function (Request $request) use ($ahead) {
            $seconds = $ahead[(string) parse_url($request->url(), PHP_URL_HOST)] ?? null;

            if ($seconds === null) {
                throw new ConnectionException('unreachable');
            }

            return Http::response('', 200, ['Date' => gmdate('D, d M Y H:i:s', time() + $seconds).' GMT']);
        });
    }

    private function measure(): void
    {
        $command = $this->artisan('clock:measure');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful();
    }

    public function test_now_follows_the_internet_when_two_sources_agree(): void
    {
        $this->internet(['a.example.com' => -41, 'b.example.com' => -41]);
        $this->measure();
        InternetClock::install();

        foreach ([now(), Carbon::now(), CarbonImmutable::now('Europe/Istanbul'), Carbon::parse('now')] as $now) {
            $this->assertEqualsWithDelta(time() - 41, $now->getTimestamp(), 2);
        }

        $this->assertEqualsWithDelta(time() - 41 + 3600, now()->addHour()->getTimestamp(), 2);
        $this->assertEqualsWithDelta(time() - 41 - 86400, Carbon::parse('-1 day')->getTimestamp(), 2);
        // An absolute time stays what it is.
        $this->assertSame('2026-12-22 04:40:00', Carbon::parse('2026-12-22 04:40:00')->toDateTimeString());
        Http::assertSentCount(2);
    }

    public function test_a_source_that_lies_is_outvoted(): void
    {
        $this->internet(['a.example.com' => 86400, 'b.example.com' => 60, 'c.example.com' => 60]);
        $this->measure();

        $this->assertEqualsWithDelta(60_000, InternetClock::offsetMs(), 1500);
    }

    public function test_sources_that_disagree_or_do_not_answer_change_nothing(): void
    {
        $this->internet(['a.example.com' => 86400, 'b.example.com' => 60]);
        $this->assertTrue(MeasureClock::due());
        $this->measure();

        $this->assertSame(0, InternetClock::offsetMs());
        $this->assertSame('unknown', app(PanelHealthSource::class)->clock()[0]->status);
        // Not tried again every minute.
        $this->assertFalse(MeasureClock::due());
    }

    public function test_the_scheduler_goes_on_without_a_database(): void
    {
        PanelSettings::flush();
        Schema::drop('settings');

        $this->assertFalse(MeasureClock::due());
    }

    public function test_a_small_difference_is_left_alone(): void
    {
        InternetClock::record(1200, 'a.example.com, b.example.com');

        $this->assertSame(0, InternetClock::offsetMs());
        $this->assertSame('ok', app(PanelHealthSource::class)->clock()[0]->status);
    }

    public function test_a_measurement_published_during_the_read_applies_on_the_first_call(): void
    {
        $file = InternetClock::file();
        $app = $this->createStub(Application::class);
        // Publish while the reader resolves the path, after its cache check.
        $app->method('storagePath')->willReturnCallback(static function () use ($file): string {
            file_put_contents($file, json_encode([
                'offset_ms' => 41_000,
                'wall_ms' => InternetClock::wallMs(),
                'steady_ms' => hrtime(true) / 1_000_000,
            ], JSON_THROW_ON_ERROR));

            return $file;
        });
        $previous = Container::getInstance();
        try {
            Container::setInstance($app);
            $offset = InternetClock::offsetMs();
        } finally {
            Container::setInstance($previous);
        }

        $this->assertSame(41_000, $offset);
        $this->assertSame($offset, InternetClock::offsetMs());
    }

    public function test_the_correction_ends_when_somebody_sets_the_clock(): void
    {
        InternetClock::record(-41_000, 'a.example.com, b.example.com');
        $this->assertSame(-41_000, InternetClock::offsetMs());
        $this->assertFalse(MeasureClock::due());

        // The host's clock was 41 seconds further on when it was measured, and has been set right since.
        $note = json_decode((string) file_get_contents(InternetClock::file()), true);
        file_put_contents(InternetClock::file(), json_encode([...$note, 'wall_ms' => $note['wall_ms'] + 41_000]));
        InternetClock::forget();

        $this->assertSame(0, InternetClock::offsetMs());
        $this->assertTrue(MeasureClock::due());
    }

    public function test_a_broken_note_is_ignored(): void
    {
        foreach (['', '{', '[]', '{"offset_ms":"x"}'] as $content) {
            file_put_contents(InternetClock::file(), $content);
            InternetClock::forget();
            $this->assertSame(0, InternetClock::offsetMs());
        }
    }

    public function test_system_health_names_the_difference(): void
    {
        InternetClock::record(-41_400, 'a.example.com, b.example.com');
        $check = app(PanelHealthSource::class)->clock()[0];

        $this->assertSame('warning', $check->status);
        $this->assertStringContainsString('ahead', $check->message);
        $this->assertSame(['seconds' => 41.4, 'source' => 'a.example.com, b.example.com'], $check->parameters);

        config(['proxmotion.time.internet' => false]);
        $this->assertSame('disabled', app(PanelHealthSource::class)->clock()[0]->status);
    }

    public function test_switching_internet_time_off_brings_the_servers_clock_back(): void
    {
        InternetClock::record(-600_000, 'a.example.com, b.example.com');
        PanelSettings::save(['internet_time' => false]);

        $this->assertTrue(MeasureClock::due());
        $this->measure();
        $this->assertSame(0, InternetClock::offsetMs());
        $this->assertFalse(MeasureClock::due());
    }

    public function test_two_factor_codes_follow_the_corrected_time(): void
    {
        $engine = app(Google2FA::class);
        $this->assertInstanceOf(ClockedGoogle2FA::class, $engine);

        $secret = $engine->generateSecretKey();
        $code = (new Google2FA)->oathTotp($secret, intdiv(time() - 600, 30));
        $this->assertFalse($engine->verifyKey($secret, $code));

        InternetClock::record(-600_000, 'a.example.com, b.example.com');
        InternetClock::install();
        $this->assertTrue($engine->verifyKey($secret, $code));
    }

    public function test_session_cookies_last_as_long_as_they_should_on_a_wrong_clock(): void
    {
        config(['proxmotion.session_lifetime_minutes' => 120, 'session.expire_on_close' => false]);

        foreach ([0, -10_800_000, 10_800_000] as $offset) {
            InternetClock::record($offset, 'a.example.com, b.example.com');
            InternetClock::install();

            $cookie = $this->get(route('login'))->assertOk()->getCookie((string) config('session.cookie'), false);
            $this->assertNotNull($cookie);
            $this->assertEqualsWithDelta(7200, $cookie->getMaxAge(), 5);
        }
    }

    public function test_a_heartbeat_from_before_the_clock_was_set_back_still_counts(): void
    {
        config(['queue.default' => 'redis']);
        Cache::put('health:scheduler', time() + 41, 600);
        $this->assertSame('ok', app(PanelHealthSource::class)->heartbeat('scheduler')[0]->status);

        Cache::put('health:scheduler', time() + 400, 600);
        $this->assertSame('critical', app(PanelHealthSource::class)->heartbeat('scheduler')[0]->status);
    }
}
