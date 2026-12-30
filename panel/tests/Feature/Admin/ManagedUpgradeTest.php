<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Health\AgentHealthSource;
use App\Domain\Installation\AgentClient;
use App\Domain\Installation\ManagedUpgrades;
use App\Enums\Permission;
use App\Jobs\SubmitHostUpgrade;
use App\Models\AuditLog;
use App\Models\HostUpgrade;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionMethod;
use RuntimeException;

/** Installing an update through the host agent (ADR 0072), with the agent faked. */
final class ManagedUpgradeTest extends AdminTestCase
{
    private FakeAgent $agent;

    private string $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['proxmotion.version' => '1.0.8-beta.1', 'proxmotion.update_channel' => null, 'proxmotion.compose_version' => null]);
        Http::fake(fn () => Http::response([
            ['tag_name' => 'v1.0.8-beta.2', 'prerelease' => true, 'draft' => false, 'published_at' => '2026-12-22', 'body' => ''],
        ]));
        $this->post('/admin/updates/check');

        $this->plan = (string) Str::uuid();
        $this->agent = new FakeAgent($this->plan);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->app->bind(ManagedUpgrades::class, PassingManagedUpgrades::class);
    }

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        return [...['target' => '1.0.8-beta.2', 'confirm_version' => '1.0.8-beta.2', 'password' => 'password', 'plan' => $this->plan, 'channel' => 'beta'], ...$overrides];
    }

    /** The agent on the host judges the expiry by the host's clock, which may run behind internet time. */
    public function test_a_request_to_the_agent_expires_by_the_clock_of_the_host(): void
    {
        $socket = sys_get_temp_dir().'/agent-'.Str::random(8).'.sock';
        config(['proxmotion.agent_socket' => $socket]);
        $agent = Process::start([PHP_BINARY, '-r', '
            $server = stream_socket_server("unix://".$argv[1]);
            $client = stream_socket_accept($server, 10);
            $request = json_decode(fgets($client), true);
            fwrite($client, json_encode(["protocol" => 1, "ok" => true, "result" => ["left" => $request["expires"] - time()]])."\n");
        ', $socket]);

        try {
            for ($i = 0; $i < 100 && ! file_exists($socket); $i++) {
                usleep(50_000);
            }

            $this->travel(1)->hours();
            $left = (new AgentClient)->request('health.read')['left'];
        } finally {
            $agent->stop();
            @unlink($socket);
        }

        $this->assertLessThanOrEqual(300, $left);
        $this->assertGreaterThan(200, $left);
    }

    public function test_the_page_offers_the_signed_plan_of_the_agent(): void
    {
        $this->get('/admin/updates?channel=beta')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('target', '1.0.8-beta.2')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('agentPlan.status', 'signed')
                ->where('agentPlan.plan', $this->plan)));
    }

    public function test_without_the_agent_the_plan_is_unavailable(): void
    {
        $this->agent->down = true;

        $this->get('/admin/updates?channel=beta')->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('agentPlan.status', 'unavailable')));
    }

    /** The updater container answers on the same socket (ADR 0072). */
    public function test_a_compose_install_is_upgraded_through_its_updater(): void
    {
        config(['proxmotion.compose_version' => '1.0.8-beta.1']);

        $this->post('/admin/updates/install', $this->form())->assertRedirect(route('admin.updates.index'));

        $this->assertNotSame('failed', HostUpgrade::query()->sole()->status);
    }

    public function test_system_health_shows_the_updater_only_where_it_is_turned_on(): void
    {
        config(['proxmotion.compose_version' => '1.0.8-beta.1', 'proxmotion.agent_socket' => sys_get_temp_dir().'/none-'.Str::random(8)]);
        $this->assertSame([], (new AgentHealthSource(new AgentClient))->checks());

        // Left behind by a container that was killed.
        config(['proxmotion.agent_socket' => (string) tempnam(sys_get_temp_dir(), 'agent')]);
        $check = (new AgentHealthSource(new AgentClient))->checks()[0];
        $this->assertSame(['host_agent', 'unknown', 'The updater container does not answer.'], [$check->key, $check->status, $check->message]);
    }

    public function test_an_install_needs_the_typed_version_and_the_password(): void
    {
        Queue::fake();

        $this->post('/admin/updates/install', $this->form(['confirm_version' => '1.0.8-beta.1']))->assertSessionHasErrors('confirm_version');
        $this->post('/admin/updates/install', $this->form(['password' => 'wrong']))->assertSessionHasErrors('password');
        $this->post('/admin/updates/install', $this->form(['target' => '1.0.8;reboot', 'confirm_version' => '1.0.8;reboot']))->assertSessionHasErrors('target');

        Queue::assertNothingPushed();
        $this->assertSame(0, HostUpgrade::query()->count());
    }

    public function test_an_install_needs_the_permission_and_an_unrestricted_scope(): void
    {
        Queue::fake();
        $healthOnly = User::factory()->withPermissions([Permission::SystemHealthView])->withTwoFactor()->create();
        $this->actingAs($healthOnly)->post('/admin/updates/install', $this->form())->assertForbidden();

        // The permission alone is not enough: upgrades change the whole host.
        $scoped = User::factory()->withPermissions([Permission::UpdatesManage])->withTwoFactor()->create();
        $scoped->forceFill(['scope_all' => false])->save();
        DB::table('user_scopes')->insert(['user_id' => $scoped->id, 'scope_type' => AccessScope::NODE, 'scope_id' => Node::factory()->create()->id, 'effect' => AccessScope::INCLUDE]);
        $this->actingAs($scoped)->post('/admin/updates/install', $this->form())->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_an_install_is_queued_started_followed_and_audited(): void
    {
        $this->post('/admin/updates/install', $this->form())->assertRedirect(route('admin.updates.index'));

        $upgrade = HostUpgrade::query()->sole();
        $this->assertSame('succeeded', $upgrade->status);
        $this->assertSame(['upgrade.start' => 1], array_count_values(array_filter($this->agent->actions, fn (string $action): bool => $action === 'upgrade.start')));
        $this->assertSame(
            ['panel.upgrade_requested', 'panel.upgrade_started', 'panel.upgrade_succeeded'],
            AuditLog::query()->where('action', 'like', 'panel.upgrade_%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_only_one_upgrade_runs_at_a_time(): void
    {
        Queue::fake();
        $this->post('/admin/updates/install', $this->form())->assertSessionHasNoErrors();
        $this->post('/admin/updates/install', $this->form())->assertSessionHasErrors('target');

        Queue::assertPushed(SubmitHostUpgrade::class, 1);
    }

    public function test_an_upgrade_whose_job_was_lost_is_followed_again(): void
    {
        Queue::fake();
        $this->post('/admin/updates/install', $this->form())->assertSessionHasNoErrors();
        $upgrade = HostUpgrade::query()->sole();

        app(ManagedUpgrades::class)->resume();
        Queue::assertPushed(SubmitHostUpgrade::class, 1);

        foreach (['queued' => 2, 'running' => 3, 'succeeded' => 3] as $status => $jobs) {
            $upgrade->forceFill(['status' => $status])->save();
            HostUpgrade::query()->toBase()->update(['updated_at' => now()->subMinutes(4)]);
            app(ManagedUpgrades::class)->resume();
            app(ManagedUpgrades::class)->resume();
            Queue::assertPushed(SubmitHostUpgrade::class, $jobs);
        }
    }

    public function test_the_end_of_an_upgrade_two_jobs_follow_is_recorded_once(): void
    {
        $this->post('/admin/updates/install', $this->form())->assertRedirect();
        $upgrade = HostUpgrade::query()->sole();
        $finish = new ReflectionMethod(SubmitHostUpgrade::class, 'finish');

        // The slower job read the upgrade before the other one ended it.
        $finish->invoke(new SubmitHostUpgrade($upgrade->id), $upgrade->forceFill(['status' => 'running']), 'failed', null, null);

        $this->assertSame('succeeded', HostUpgrade::query()->sole()->status);
        $this->assertFalse(AuditLog::query()->where('action', 'panel.upgrade_failed')->exists());
    }

    public function test_a_failed_start_fails_the_upgrade(): void
    {
        $this->agent->refuseStart = true;

        $this->post('/admin/updates/install', $this->form());

        $this->assertSame('failed', HostUpgrade::query()->sole()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'panel.upgrade_failed')->exists());
    }
}

/** Every Update Center check passes; the rest of ManagedUpgrades::ready() is real. */
class PassingManagedUpgrades extends ManagedUpgrades
{
    protected function preflightPassed(string $target, string $channel): bool
    {
        return true;
    }
}

final class FakeAgent extends AgentClient
{
    public bool $down = false;

    public bool $refuseStart = false;

    /** @var list<string> */
    public array $actions = [];

    private bool $started = false;

    public function __construct(private string $plan) {}

    public function request(string $action, array $parameters = [], ?string $requestId = null): array
    {
        $this->actions[] = $action;
        if ($this->down) {
            throw new RuntimeException('Host agent unavailable.');
        }

        return match ($action) {
            'upgrade.plan' => ['plan' => $this->plan, 'version' => $parameters['version'], 'status' => 'signed', 'expires' => now()->timestamp + 300],
            'upgrade.start' => $this->refuseStart ? throw new RuntimeException('Host agent refused the request.') : $this->start(),
            'operation.status' => $this->started
                ? ['operation' => $this->plan, 'phase' => 'succeeded', 'exit_status' => 0, 'finished_at' => now()->timestamp, 'logs' => ['done']]
                : throw new RuntimeException('Host agent refused the request.'),
            default => throw new RuntimeException('Host agent refused the request.'),
        };
    }

    /** @return array<string, string> */
    private function start(): array
    {
        $this->started = true;

        return ['operation' => $this->plan];
    }
}
