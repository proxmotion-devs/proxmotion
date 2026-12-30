<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Dashboard\Attention;
use App\Domain\Errors\ErrorEnd;
use App\Domain\Installation\ComponentChecks;
use App\Domain\Installation\ComponentFeed;
use App\Domain\Installation\Components;
use App\Domain\Installation\Osv;
use App\Domain\Settings\PanelSettings;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ComponentChecksTest extends AdminTestCase
{
    private const PHP = ['ecosystem' => 'Packagist', 'name' => 'example/framework', 'version' => '1.0.0'];

    private const NPM = ['ecosystem' => 'npm', 'name' => 'ws', 'version' => '8.0.0'];

    private const HIT = ['vulns' => [['id' => 'GHSA-abcd-abcd-abcd']]];

    private const DETAIL = ['id' => 'GHSA-abcd-abcd-abcd', 'aliases' => ['CVE-2026-1234'], 'database_specific' => ['severity' => 'HIGH'], 'summary' => '<script>plain</script>'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->app->bind(ComponentFeed::class, fn () => new class extends ComponentFeed
        {
            protected function resolve(string $host): string
            {
                return '192.0.2.1';
            }
        });
        Http::preventStrayRequests();
        config(['proxmotion.version' => '1.0.5', 'proxmotion.update_channel' => 'stable', 'proxmotion.notifications.enabled' => true]);
        $this->mock(Components::class)->shouldReceive('installed')->andReturn([self::PHP, self::NPM]);
    }

    public function test_production_inventory_excludes_dev_and_the_proxy_itself(): void
    {
        $packages = (new Components)->installed();
        $names = array_column($packages, 'name');
        $this->assertContains('laravel/framework', $names);
        $this->assertContains('ws', $names);
        $this->assertContains('vue', $names);
        $this->assertNotContains('typescript', $names);
        $this->assertNotContains('phpunit/phpunit', $names);
        $this->assertNotContains('proxmotion-console-proxy', $names);
    }

    public function test_manual_check_uses_only_package_data_paginates_and_checks_the_newest_fix_on_the_host_channel(): void
    {
        $releases = array_map(fn (string $v): array => ['tag_name' => 'v'.$v, 'published_at' => '2026-12-22', 'draft' => false, 'prerelease' => str_contains($v, '-')], ['1.1.0-beta.1', '1.0.9', '1.0.8', '1.0.7']);
        Http::fakeSequence()->push($releases)
            ->push(['results' => [[...self::HIT, 'next_page_token' => 'more'], (object) []]])
            ->push(self::DETAIL)
            ->push(['results' => [['vulns' => [['id' => 'CVE-2026-1234'], ['id' => 'GHSA-1111-1111-1111']]]]])
            ->push(['id' => 'CVE-2026-1234'])->push(['id' => 'GHSA-1111-1111-1111', 'withdrawn' => '2026-11-01T00:00:00Z'])
            ->push(['release' => '1.0.9', 'packages' => [[...self::PHP, 'version' => '3.0'], self::NPM]])
            ->push(['results' => [['vulns' => [['id' => 'CVE-2026-1234']]]]])
            ->push('', 302, ['Location' => 'https://release-assets.githubusercontent.com/file'])
            ->push(['release' => '1.0.8', 'packages' => [[...self::PHP, 'version' => '2.0'], self::NPM]])
            ->push(['results' => [(object) []]]);
        $this->post('/admin/updates/check')->assertRedirect();
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page
            ->has('vulnerabilities.findings', 1)->where('vulnerabilities.findings.0.fixed', '1.0.8')
            ->where('vulnerabilities.findings.0.summary', '<script>plain</script>')
            ->where('vulnerabilities.findings.0.severity', 'high')->where('vulnerabilities.failed', false));
        $requests = Http::recorded()->pluck(0);
        $this->assertSame('https://api.osv.dev/v1/querybatch', $requests[1]->url());
        $php = ['package' => ['ecosystem' => 'Packagist', 'name' => 'example/framework'], 'version' => '1.0.0'];
        $this->assertSame(['queries' => [$php, ['package' => ['ecosystem' => 'npm', 'name' => 'ws'], 'version' => '8.0.0']]], $requests[1]->data());
        $this->assertSame(['queries' => [[...$php, 'page_token' => 'more']]], $requests[3]->data());
        $this->assertSame(['queries' => [[...$php, 'version' => '2.0']]], $requests->last()->data());
        $this->assertCount(11, $requests);
        $this->assertCount(2, app(ComponentFeed::class)->release('1.0.8'));
        Http::assertSentCount(11);
    }

    public function test_permission_and_mail_once_even_after_an_alias_change(): void
    {
        $admin = User::factory()->create(['notification_events' => ['component_vulnerability']]);
        $denied = User::factory()->withoutRole()->withTwoFactor()->create(['notification_events' => ['component_vulnerability']]);
        Http::fakeSequence()->push(['results' => [self::HIT, (object) []]])->push(self::DETAIL)
            ->push(['results' => [['vulns' => [['id' => 'CVE-2026-1234']]], (object) []]])
            ->push(['id' => 'CVE-2026-1234', 'database_specific' => ['severity' => 'CRITICAL']]);
        $this->artisan('components:check')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('components:check')->assertSuccessful();
        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
        Notification::assertSentTo($admin, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->replace === ['count' => 1]
            && $alert->lines[0] === [':package: :id', ['package' => 'example/framework 1.0.0', 'id' => 'GHSA-abcd-abcd-abcd']]);
        Notification::assertNotSentTo($denied, AdminAlert::class);
        $this->assertContains('vulnerabilities', array_column(app(Attention::class)->items($admin), 'key'));
        $this->assertNotContains('vulnerabilities', array_column(app(Attention::class)->items($denied), 'key'));
        $this->actingAs($denied)->get('/admin/updates')->assertForbidden();
        $this->post('/admin/updates/check')->assertForbidden();
    }

    public function test_a_finding_reaches_the_notification_centre_without_email(): void
    {
        config(['proxmotion.notifications.enabled' => false]);
        Http::fakeSequence()->push(['results' => [self::HIT, (object) []]])->push(self::DETAIL);
        $this->artisan('components:check')->assertSuccessful();
        $this->assertDatabaseHas('notices', ['event' => 'component_vulnerability']);
        Notification::assertNothingSent();
    }

    public function test_a_damaged_result_file_never_breaks_a_page(): void
    {
        Storage::disk('local')->put('component-checks.json', '{"findings":');
        $this->assertSame([], app(ComponentChecks::class)->serious());
        $this->assertNull(app(ComponentChecks::class)->page()['checked']);
    }

    public function test_partial_failures_keep_results_and_only_repeated_failure_opens_an_error_until_success(): void
    {
        Http::fakeSequence()->push(['results' => [self::HIT, (object) []]])->push(self::DETAIL)
            ->push(['results' => [self::HIT, (object) []]])->push('bad', 503)
            ->push(['results' => [(object) []]])->push(['results' => [(object) [], (object) []]]);
        $checks = app(ComponentChecks::class);
        $this->assertTrue($checks->check());
        $first = $checks->page();
        $this->travel(1)->day();
        $this->assertFalse($checks->check());
        $this->assertSame([...$first, 'failed' => true], $checks->page());
        $this->assertDatabaseMissing('error_groups', ['code' => 'component_check_failed']);
        $this->assertFalse($checks->check());
        $group = ErrorGroup::where('code', 'component_check_failed')->sole();
        $this->assertNull($group->recovered_at);
        $this->assertTrue($checks->check());
        $this->assertNotNull($group->refresh()->recovered_at);
        $this->assertSame([], $checks->page()['findings']);
    }

    public function test_a_check_that_ran_out_of_time_goes_on_with_what_it_read(): void
    {
        $hit = fn (string $id): array => ['id' => $id, 'modified' => '2026-12-22T10:00:00Z'];
        $batch = ['results' => [['vulns' => [$hit('CVE-2026-1'), $hit('CVE-2026-2')]], (object) []]];
        Http::fakeSequence()->push($batch)->push(['id' => 'CVE-2026-1'])->pushFailedConnection()
            ->push($batch)->push(['id' => 'CVE-2026-2']);
        $checks = app(ComponentChecks::class);
        $this->assertFalse($checks->check());
        $this->assertTrue($checks->check());
        Http::assertSentCount(5);
        $this->assertCount(2, $checks->page()['findings']);
    }

    public function test_turning_the_checks_off_ends_their_error(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        $checks = app(ComponentChecks::class);
        $checks->check();
        $checks->check();
        $this->assertNull(ErrorGroup::where('code', 'component_check_failed')->sole()->recovered_at);
        PanelSettings::save(['component_checks' => false]);
        $checks->check();
        $this->assertSame(ErrorEnd::Gone->value, ErrorGroup::where('code', 'component_check_failed')->sole()->getRawOriginal('recovered_by'));
    }

    public function test_disabled_and_missing_inventory_never_report_a_clean_check(): void
    {
        Http::fake();
        PanelSettings::save(['component_checks' => false]);
        $this->artisan('components:check')->assertSuccessful();
        $this->assertNull(app(ComponentChecks::class)->page()['checked']);
        PanelSettings::save(['component_checks' => true]);
        $this->mock(Components::class)->shouldReceive('installed')->andThrow(new RuntimeException);
        $this->artisan('components:check')->assertFailed();
        $this->assertTrue(app(ComponentChecks::class)->page()['unknown']);
        Http::assertNothingSent();
    }

    /** @return iterable<string,array{mixed}> */
    public static function hostile(): iterable
    {
        yield 'bad json' => ['{'];
        yield 'too large' => [str_repeat(' ', 524289).'{"results":[{},{}]}'];
        yield 'bad id' => [['results' => [['vulns' => [['id' => '../bad']]], (object) []]]];
        yield 'count' => [['results' => [['vulns' => array_fill(0, 257, ['id' => 'CVE-2026-1234'])], (object) []]]];
        yield 'error' => [['results' => [['error' => 'invalid'], (object) []]]];
        yield 'token' => [['results' => [['next_page_token' => []], (object) []]]];
    }

    #[DataProvider('hostile')]
    public function test_malformed_batches_fail_closed(mixed $response): void
    {
        Http::fakeSequence()->push($response);
        $this->assertFalse(app(ComponentChecks::class)->check());
        Http::assertSentCount(1);
    }

    public function test_no_asset_means_unknown_and_redirects_are_restricted(): void
    {
        Http::fakeSequence()->push(['results' => [self::HIT]])->push(self::DETAIL)
            ->push('', 404)->push('', 302, ['Location' => 'https://example.com/asset']);
        $rows = app(Osv::class)->check([self::PHP], ['1.0.9']);
        $this->assertNull($rows[0]['fixed']);
        $this->expectException(RuntimeException::class);
        app(ComponentFeed::class)->release('1.0.8');
    }

    /** @return iterable<string, array{string}> */
    public static function refusedAnswers(): iterable
    {
        yield 'private' => ["127.0.0.1 STREAM\n"];
        yield 'carrier' => ["100.64.1.1 STREAM\n"];
        yield 'metadata' => ["168.63.129.16 STREAM\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('refusedAnswers')]
    public function test_a_dns_answer_without_a_public_address_stops_before_http(string $answer): void
    {
        Process::fake(['*' => Process::result(output: $answer)]);
        Http::fake();
        try {
            (new ComponentFeed)->osv('querybatch');
            $this->fail('Expected the private address to be refused.');
        } catch (RuntimeException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_redirect_and_a_timeout_cannot_erase_findings(): void
    {
        Http::fakeSequence()->push(['results' => [self::HIT, (object) []]])->push(self::DETAIL)
            ->push('', 302, ['Location' => 'https://example.com/'])->pushFailedConnection();
        $checks = app(ComponentChecks::class);
        $this->assertTrue($checks->check());
        $this->assertFalse($checks->check());
        $this->assertFalse($checks->check());
        Http::assertSentCount(4);
        $this->assertSame(self::DETAIL['id'], $checks->page()['findings'][0]['id']);
    }

    /** Faked requests never reach Guzzle's cURL handler, which refuses options it does not know. */
    public function test_the_http_client_takes_the_options_of_a_request(): void
    {
        Http::swap(new Factory);
        $feed = new class extends ComponentFeed
        {
            protected function resolve(string $host): string
            {
                return '127.0.0.1';
            }
        };
        $this->expectException(ConnectionException::class);
        $feed->osv('querybatch', ['queries' => []]);
    }

    public function test_total_deadline_and_page_limit(): void
    {
        $page = ['results' => [['next_page_token' => 'more'], (object) []]];
        Http::fakeSequence()->push($page)->push(['results' => [$page['results'][0]]])
            ->push(['results' => [$page['results'][0]]])->push(['results' => [$page['results'][0]]]);
        $this->assertFalse(app(ComponentChecks::class)->check());
        Http::assertSentCount(4);
        $this->expectException(RuntimeException::class);
        (new ComponentFeed(0))->osv('querybatch');
    }
}
