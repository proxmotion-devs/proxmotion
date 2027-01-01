<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Dashboard\Attention;
use App\Domain\Installation\AgentClient;
use App\Domain\Installation\ComponentFeed;
use App\Domain\Installation\HostSoftware;
use App\Enums\OsPlatform;
use App\Models\OsTemplate;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/** Advisories and support periods of the host software (docs/adr/0095). */
final class HostAdvisoriesTest extends AdminTestCase
{
    /** @var list<array{product: string, version: string|null, packaged: bool}> */
    private array $installed = [
        ['product' => 'redis', 'version' => '8.0.0', 'packaged' => false],
        ['product' => 'php', 'version' => '8.4.1', 'packaged' => true],
        ['product' => 'nginx', 'version' => null, 'packaged' => false],
    ];

    /** @var list<array<string, mixed>> */
    private array $own = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        Http::preventStrayRequests();
        config(['proxmotion.version' => '1.0.8', 'proxmotion.notifications.enabled' => true]);
        $this->app->bind(ComponentFeed::class, fn () => new class extends ComponentFeed
        {
            protected function resolve(string $host): string
            {
                return '192.0.2.1';
            }
        });
        $this->partialMock(HostSoftware::class, function ($mock) {
            $mock->shouldReceive('installed')->andReturnUsing(fn () => $this->installed);
            $mock->shouldReceive('offered')->andReturn([['name' => 'Debian 12', 'lifecycle' => 'debian', 'version' => '12']]);
        });
        Http::fake(function ($request) {
            $url = $request->url();
            $lifecycle = fn (array $releases) => Http::response(['result' => ['releases' => $releases]]);
            $advisory = fn (string $id, string $name, string $severity, array $fixed) => Http::response([
                'id' => $id, 'aliases' => ["CVE-2026-{$severity[0]}000"], 'summary' => '<b>text</b>', 'published' => '2026-05-31T05:59:53Z',
                'database_specific' => ['severity' => $severity === '9' ? 'Critical' : 'High'],
                'affected' => [['package' => ['ecosystem' => 'Bitnami', 'name' => $name], 'ranges' => [['type' => 'SEMVER', 'events' => array_map(fn ($v) => ['fixed' => $v], $fixed)]]]],
            ]);

            return match (true) {
                str_ends_with($url, '/products/redis') => $lifecycle([['name' => '8.0', 'isEol' => false, 'eolFrom' => null, 'latest' => ['name' => '8.0.6']]]),
                str_ends_with($url, '/products/php') => $lifecycle([['name' => '8.4', 'isEol' => true, 'eolFrom' => '2026-01-01', 'latest' => ['name' => '8.4.20']], ['name' => '8', 'isEol' => false]]),
                str_ends_with($url, '/products/debian') => $lifecycle([['name' => '12', 'isEol' => false, 'eolFrom' => '2028-06-30', 'latest' => ['name' => '12.9']]]),
                str_contains($url, 'endoflife.date') => $lifecycle([]),
                str_contains($url, '/security-advisories') => Http::response($this->own),
                str_ends_with($url, '/querybatch') => Http::response(['results' => array_map(fn (array $query) => match ("{$query['package']['name']} {$query['version']}") {
                    'nginx 1.30.9' => ['vulns' => [['id' => 'BIT-nginx-2025-1695'], ['id' => 'BIT-nginx-2']]],
                    'redis 8.0.0' => ['vulns' => [['id' => 'BIT-redis-1']]],
                    'php 8.4.1' => ['vulns' => [['id' => 'BIT-php-1']]],
                    default => (object) [],
                }, $request['queries'])]),
                str_ends_with($url, '/BIT-nginx-2025-1695') => $advisory('BIT-nginx-2025-1695', 'nginx', '8', []),
                str_ends_with($url, '/BIT-nginx-2') => $advisory('BIT-nginx-2', 'nginx', '9', []),
                str_ends_with($url, '/BIT-redis-1') => $advisory('BIT-redis-1', 'redis', '9', ['7.4.4', '8.0.2', '8.2.1']),
                str_ends_with($url, '/BIT-php-1') => $advisory('BIT-php-1', 'php', '8', ['8.4.9']),
                default => Http::response('', 500),
            };
        });
    }

    public function test_unit_java_is_not_an_nginx_web_server_finding(): void
    {
        Storage::disk('local')->put('host-advisories.json', json_encode(['findings' => [['id' => 'BIT-nginx-2025-1695', 'product' => 'nginx', 'ids' => ['CVE-2025-1695'], 'packages' => [['name' => 'nginx', 'version' => '1.30.9']]]]], JSON_THROW_ON_ERROR));
        $this->installed = [['product' => 'nginx', 'version' => '1.30.9', 'packaged' => false]];
        $this->artisan('advisories:check')->assertSuccessful();
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page->where('hostSoftware.software.0.open', 1)->where('hostSoftware.findings.0.id', 'BIT-nginx-2')->where('hostSoftware.remediated', []));
    }

    public function test_the_page_classifies_advisories_and_support_periods(): void
    {
        $this->artisan('advisories:check')->assertSuccessful();

        $this->get('/admin/updates')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('hostSoftware.software.0', fn ($row) => $row['name'] === 'Redis' && $row['open'] === 1 && $row['support']['behind'] === true && $row['support']['latest'] === '8.0.6' && $row['support']['supported'] === true)
            ->where('hostSoftware.software.1.support', fn ($row) => $row['cycle'] === '8.4' && $row['supported'] === false)
            ->where('hostSoftware.software.2', fn ($row) => $row['version'] === null && $row['support'] === null && $row['compared'] === false)
            ->where('hostSoftware.offered.0.support', fn ($row) => $row['ends'] === '2028-06-30' && $row['behind'] === false)
            ->has('hostSoftware.findings', 2)
            // An image of the makers applies; a distribution's package may hold the fix already.
            ->where('hostSoftware.findings.0', fn ($row) => $row['cve'] === 'CVE-2026-9000' && $row['fixed'] === '8.0.2' && $row['applies'] === 'applicable' && $row['published'] === '2026-05-31' && $row['summary'] === '<b>text</b>')
            ->where('hostSoftware.findings.1', fn ($row) => $row['applies'] === 'potential' && $row['fixed'] === '8.4.9'));

        // Only names and versions leave the panel.
        $sent = Http::recorded()->pluck(0);
        $this->assertSame([], $sent->filter(fn ($request) => ! in_array(parse_url($request->url(), PHP_URL_HOST), ['endoflife.date', 'api.osv.dev', 'api.github.com'], true))->all());
        $this->assertEqualsCanonicalizing(['queries'], array_keys($sent->first(fn ($request) => str_ends_with($request->url(), 'querybatch'))->data()));
    }

    public function test_what_applies_alerts_and_mails_once_and_is_remediated_by_a_new_version(): void
    {
        $admin = User::factory()->create(['notification_events' => ['component_vulnerability']]);
        $denied = User::factory()->withoutRole()->withTwoFactor()->create();
        $this->artisan('advisories:check')->assertSuccessful();
        $this->artisan('advisories:check')->assertSuccessful();

        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
        $item = collect(app(Attention::class)->items($admin))->firstWhere('key', 'host-software');
        $this->assertSame(['critical', 2, ['Redis 8.0.0', 'PHP 8.4.1']], [$item['level'], $item['count'], array_column($item['subjects'], 'name')]);
        $this->assertNull(collect(app(Attention::class)->items($denied))->firstWhere('key', 'host-software'));

        $this->installed[0]['version'] = '8.0.6';
        $this->artisan('advisories:check')->assertSuccessful();
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page
            ->has('hostSoftware.findings', 1)
            ->where('hostSoftware.remediated.0', fn ($row) => $row['cve'] === 'CVE-2026-9000' && $row['name'] === 'Redis 8.0.0'));
        $this->assertSame(['warning', 1], array_values(array_intersect_key(collect(app(Attention::class)->items($admin))->firstWhere('key', 'host-software'), ['level' => 1, 'count' => 1])));
    }

    public function test_own_advisories_count_until_the_fixed_version(): void
    {
        $this->own = [
            ['ghsa_id' => 'GHSA-aaaa-bbbb-cccc', 'cve_id' => null, 'severity' => 'high', 'summary' => 'Old', 'published_at' => '2026-10-01T00:00:00Z', 'vulnerabilities' => [['patched_versions' => '1.0.8']]],
            ['ghsa_id' => 'GHSA-dddd-eeee-ffff', 'cve_id' => 'CVE-2026-7777', 'severity' => 'high', 'summary' => 'New', 'published_at' => '2026-12-01T00:00:00Z', 'vulnerabilities' => [['patched_versions' => '1.0.9']]],
            ['ghsa_id' => 'GHSA-gggg-hhhh-iiii', 'cve_id' => null, 'severity' => 'low', 'summary' => 'Open', 'published_at' => '2026-12-02T00:00:00Z', 'vulnerabilities' => []],
        ];
        $this->installed = [];
        $this->artisan('advisories:check')->assertSuccessful();
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page
            ->has('hostSoftware.findings', 2)
            ->where('hostSoftware.findings.0', fn ($row) => $row['cve'] === 'CVE-2026-7777' && $row['fixed'] === '1.0.9' && $row['applies'] === 'applicable')
            ->where('hostSoftware.findings.1.applies', 'unknown'));
    }

    public function test_a_failed_check_keeps_the_last_result(): void
    {
        $this->artisan('advisories:check')->assertSuccessful();
        Cache::flush();
        $this->own = [['ghsa_id' => 'nonsense']];
        $this->artisan('advisories:check')->assertFailed();
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page
            ->has('hostSoftware.findings', 2)->where('hostSoftware.failed', fn ($value) => $value !== null));

        Storage::disk('local')->put('host-advisories.json', '{"findings":');
        $this->get('/admin/updates')->assertOk()->assertInertia(fn (Assert $page) => $page->where('hostSoftware.checked', null));
    }

    public function test_the_inventory_reads_what_the_software_says_of_itself(): void
    {
        Process::fake(['*' => Process::result("v22.3.1\n")]);
        OsTemplate::factory()->create(['distribution' => 'debian', 'version' => '12']);
        OsTemplate::factory()->create(['distribution' => 'windows', 'version' => 'Server 2022', 'platform' => OsPlatform::Windows]);
        HostSoftware::seen(Request::create('/', server: ['SERVER_SOFTWARE' => 'nginx/1.28.0']));
        $software = new HostSoftware(app(AgentClient::class));
        $versions = array_column($software->installed(), 'version', 'product');

        $this->assertSame(PHP_VERSION, $versions['php']);
        $this->assertSame(['1.28.0', '22.3.1'], [$versions['nginx'], $versions['nodejs']]);
        $this->assertContains(['name' => 'Windows Server 2022', 'lifecycle' => 'windows-server', 'version' => '2022'], $software->offered());
        $this->assertContains('debian', array_column($software->offered(), 'lifecycle'));

        // Whatever else a server or proxy calls itself is not taken.
        HostSoftware::seen(Request::create('/', server: ['SERVER_SOFTWARE' => 'nginx/1.2<script>']));
        $this->assertSame('1.28.0', Cache::get('host-software:nginx'));
    }
}
