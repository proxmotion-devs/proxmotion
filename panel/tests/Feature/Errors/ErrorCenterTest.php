<?php

declare(strict_types=1);

namespace Tests\Feature\Errors;

use App\Domain\Dashboard\Attention;
use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEnd;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\HealthErrors;
use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthSource;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Admin\PanelSettingsRequest;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The Errors page: who sees what, resolving for oneself, browser reports,
 * the bell and the mail (docs/adr/0073 §2, 4, 5).
 */
class ErrorCenterTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Opening the page looks at the panel's own health after the response; not in these tests.
        Cache::lock('errors:collect-page', 60)->get();
    }

    private function record(ErrorCode $code, ?Server $server = null, string $message = 'It broke'): ErrorGroup
    {
        app(ErrorRecorder::class)->capture(fn (): ErrorEvent => ErrorEvent::make($code, 'panel', null, $server, $message));

        return ErrorGroup::query()->where('code', $code->value)->where('subject_uuid', $server?->uuid)->sole();
    }

    /**
     * @return list<string>
     */
    private function listed(string $query = '', string $list = 'errors'): array
    {
        $codes = [];
        $this->get(route('admin.errors.index').$query)->assertOk()->assertInertia(function (Assert $page) use (&$codes, $list): void {
            $codes = array_column($page->toArray()['props'][$list]['data'], 'code');
        });

        return $codes;
    }

    public function test_the_page_explains_an_error_and_links_its_record(): void
    {
        $server = Server::factory()->create();
        $group = $this->record(ErrorCode::VmLocked, $server, '<b>locked</b>');

        $this->assertSame(['vm_locked'], $this->listed());
        $this->get(route('admin.errors.show', $group))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/errors/Show')
            ->where('error.title', 'The VM is locked in Proxmox')
            ->has('error.steps', 2)
            ->where('error.href', route('admin.servers.show', $server))
            ->where('samples.0.sample', '<b>locked</b>')
            ->where('canResolve', true));
    }

    public function test_filters_and_the_search_find_errors_literally(): void
    {
        $this->record(ErrorCode::VmLocked, message: '100% stuck');
        $this->record(ErrorCode::StorageFull, message: 'full');

        $this->assertSame(['vm_locked'], $this->listed('?q='.urlencode('100%')));
        $this->assertSame([], $this->listed('?q='.urlencode("_' or 1=1")));
        $this->assertSame(['storage_full'], $this->listed('?severity=critical'));
        $this->assertSame(['storage_full'], $this->listed('?code=storage_full'));
        $this->get(route('admin.errors.index').'?code=nope')->assertSessionHasErrors('code');
    }

    public function test_resolving_hides_only_what_was_seen_and_only_for_oneself(): void
    {
        $group = $this->record(ErrorCode::VmLocked);
        $other = User::factory()->withTwoFactor()->create();

        $this->post(route('admin.errors.resolve', $group), ['generation' => $group->generation])->assertRedirect();
        $this->assertSame([], $this->listed());
        $this->assertSame(['vm_locked'], $this->listed(list: 'past'));
        $this->actingAs($other)->assertSame(['vm_locked'], $this->listed());

        // It happens again.
        $this->record(ErrorCode::VmLocked);
        $this->actingAs($this->admin)->assertSame(['vm_locked'], $this->listed());

        // An occurrence after the page was opened is not hidden with it.
        $this->post(route('admin.errors.resolve', $group), ['generation' => 1]);
        $this->assertSame(['vm_locked'], $this->listed());

        $this->post(route('admin.errors.resolve', $group), ['generation' => 2]);
        $this->delete(route('admin.errors.reopen', $group))->assertRedirect();
        $this->assertSame(['vm_locked'], $this->listed());
        $this->assertSame([3, 1], [AuditLog::query()->where('action', 'error.resolved')->count(), AuditLog::query()->where('action', 'error.reopened')->count()]);
    }

    public function test_solved_errors_move_to_the_past_problems_with_how_that_was_confirmed(): void
    {
        $this->freezeSecond();
        // Opening the page looks at the health checks too.
        $source = Mockery::mock(HealthSource::class);
        $source->shouldReceive('checks')->andReturn([]);
        $this->app->instance(HealthSource::class, $source);
        $solved = $this->record(ErrorCode::VmLocked);
        $quiet = $this->record(ErrorCode::StorageFull);
        $this->travel(5)->minutes();
        app(ErrorRecorder::class)->recover('panel', by: ErrorEnd::Check);
        $quiet->refresh()->forceFill(['recovered_at' => now()->addMinute(), 'recovered_by' => 'quiet'])->save();

        $this->assertSame([], $this->listed());
        $this->assertSame(['storage_full', 'vm_locked'], $this->listed(list: 'past'));
        $this->assertSame(['storage_full'], $this->listed('?severity=critical', 'past'));
        $this->get(route('admin.errors.index'))->assertInertia(fn (Assert $page) => $page
            ->where('past.data.1.recovered_by', 'check')
            ->where('past.data.1.lasted', '5 minutes')
            // Not confirmed: it lasted until it was last seen.
            ->where('past.data.0.lasted', null));

        // It comes back: the time before is kept.
        $this->travel(1)->hours();
        $this->record(ErrorCode::VmLocked);
        $this->assertSame(['vm_locked'], $this->listed());
        $this->get(route('admin.errors.show', $solved))->assertInertia(fn (Assert $page) => $page
            ->has('episodes', 1)
            ->where('episodes.0.ended_by', 'check')
            ->where('episodes.0.lasted', '5 minutes')
            ->where('episodes.0.occurrences', 1)
            ->where('error.recovered_by', null)
            ->where('error.can_check', false));
    }

    public function test_past_problems_load_page_by_page(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->record(ErrorCode::VmLocked, Server::factory()->create());
        }

        ErrorGroup::query()->update(['recovered_at' => now(), 'recovered_by' => 'success']);
        $first = [];
        $this->get(route('admin.errors.index'))->assertInertia(function (Assert $page) use (&$first): void {
            $first = array_column($page->toArray()['props']['past']['data'], 'uuid');
        });
        $this->assertCount(20, $first);
        $next = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'admin/errors/Index',
            'X-Inertia-Partial-Data' => 'past',
        ])->get(route('admin.errors.index', ['past' => 2]))->assertOk();
        $second = array_column($next->json('props.past.data'), 'uuid');
        $this->assertCount(5, $second);
        $this->assertSame([], array_intersect($first, $second));
        $this->assertNull($next->json('scrollProps.past.nextPage'));
    }

    public function test_an_administrator_has_an_error_checked_now(): void
    {
        $status = 'critical';
        $source = Mockery::mock(HealthSource::class);
        $source->shouldReceive('checks')->andReturnUsing(function () use (&$status): array {
            return [new HealthCheck('storage_disk', $status, 'Free: 1 GB.', ''), new HealthCheck('redis', 'ok', 'Fine.', '')];
        });
        $this->app->instance(HealthSource::class, $source);
        app(HealthErrors::class)->collect();
        $disk = ErrorGroup::query()->where('source', 'health')->sole();
        $redis = $this->record(ErrorCode::RedisUnavailable);
        $other = $this->record(ErrorCode::VmLocked);

        $this->get(route('admin.errors.show', $disk))->assertInertia(fn (Assert $page) => $page->where('error.can_check', true));
        $this->post(route('admin.errors.check', $disk))->assertRedirect();
        $this->assertNull($disk->refresh()->recovered_at);
        $this->assertNull($redis->refresh()->recovered_at);

        // The service answers: asked for, it does not wait for quiet minutes.
        $this->post(route('admin.errors.check', $redis))->assertRedirect();
        $this->assertSame(ErrorEnd::Check, $redis->refresh()->recovered_by);

        $status = 'ok';
        $this->post(route('admin.errors.check', $disk))->assertRedirect();
        $this->assertSame(ErrorEnd::Check, $disk->refresh()->recovered_by);

        // The page was still open when it ended: it says so.
        $this->post(route('admin.errors.check', $disk))->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.message', __('This error is already solved.'));

        // Nothing can be looked at for the others.
        $this->post(route('admin.errors.check', $other))->assertForbidden();
    }

    public function test_a_service_the_host_agent_sees_as_well_is_one_error(): void
    {
        $status = 'critical';
        $source = Mockery::mock(HealthSource::class);
        $source->shouldReceive('checks')->andReturnUsing(function () use (&$status): array {
            return array_map(fn (string $key): HealthCheck => new HealthCheck($key, $status, 'Down.', ''),
                ['worker', 'scheduler', 'redis', 'database', 'host_proxmotion-worker', 'host_proxmotion-scheduler', 'host_redis-server', 'host_mariadb', 'host_nginx']);
        });
        $this->app->instance(HealthSource::class, $source);
        $open = fn (): array => ErrorGroup::query()->whereNull('recovered_at')->orderBy('operation')->pluck('operation')->all();

        app(HealthErrors::class)->collect();
        $this->assertSame(['database', 'host_nginx', 'host_proxmotion-scheduler', 'host_proxmotion-worker', 'redis'], $open());

        $status = 'ok';
        app(HealthErrors::class)->collect();
        $this->assertSame([], $open());
    }

    public function test_a_heartbeat_missing_while_its_service_runs_is_an_error(): void
    {
        $source = Mockery::mock(HealthSource::class);
        $source->shouldReceive('checks')->andReturn([new HealthCheck('scheduler', 'critical', 'Missing.', ''), new HealthCheck('host_proxmotion-scheduler', 'ok', 'Active.', '')]);
        $this->app->instance(HealthSource::class, $source);

        app(HealthErrors::class)->collect();
        $this->assertSame('scheduler', ErrorGroup::query()->sole()->operation);
    }

    public function test_what_a_health_check_says_is_read_in_the_administrators_language(): void
    {
        $text = 'This server\'s clock is :seconds seconds ahead of internet time (:source). The panel corrects its own time.';
        $source = Mockery::mock(HealthSource::class);
        $source->shouldReceive('checks')->andReturn([new HealthCheck('clock', 'warning', $text, '', ['seconds' => 41.5, 'source' => 'time.example.com'])]);
        $this->app->instance(HealthSource::class, $source);
        app(HealthErrors::class)->collect();
        $clock = ErrorGroup::query()->sole();
        $this->assertSame('This server\'s clock is 41.5 seconds ahead of internet time (time.example.com). The panel corrects its own time.', $clock->summary);

        $this->admin->forceFill(['locale' => 'tr'])->save();
        $this->get(route('admin.errors.show', $clock))->assertInertia(fn (Assert $page) => $page
            ->where('error.summary', 'Bu sunucunun saati internet saatinden 41.5 saniye ileri (time.example.com). Panel kendi saatini düzeltiyor.')
            ->where('error.parameters', ['check' => 'clock']));
    }

    public function test_checking_needs_the_permission_of_what_is_checked(): void
    {
        Queue::fake();
        $server = Server::factory()->create(['status' => ServerStatus::Active]);
        app(ErrorRecorder::class)->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::GuestDnsFailed, 'verification', 'dns', $server, 'No answer'));
        $error = ErrorGroup::query()->sole();
        $reader = User::factory()->withTwoFactor()->withPermissions([Permission::ErrorsView, Permission::ServersView])->create();

        $this->actingAs($reader)->post(route('admin.errors.check', $error))->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.errors.check', $error))->assertRedirect();
        $this->assertSame(TaskType::Verify, $server->tasks()->sole()->type);

        $server->forceFill(['status' => ServerStatus::Suspended])->save();
        $this->post(route('admin.errors.check', $error))->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.message', __('This error cannot be checked right now.'));
    }

    public function test_an_error_needs_the_permission_of_its_record(): void
    {
        $server = $this->record(ErrorCode::VmLocked, Server::factory()->create());
        $panel = $this->record(ErrorCode::DatabaseFailed);
        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ErrorsView, Permission::ServersView])->create());

        $this->assertSame(['vm_locked'], $this->listed());
        $this->get(route('admin.errors.show', $server))->assertOk();
        $this->get(route('admin.errors.show', $panel))->assertNotFound();
        $this->post(route('admin.errors.resolve', $server), ['generation' => 1])->assertForbidden();

        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create());
        $this->get(route('admin.errors.index'))->assertForbidden();
    }

    public function test_errors_outside_the_resource_scope_do_not_exist(): void
    {
        $inside = Server::factory()->create();
        $outside = Server::factory()->create();
        $seen = $this->record(ErrorCode::VmLocked, $inside);
        $hidden = $this->record(ErrorCode::VmLocked, $outside);
        $global = $this->record(ErrorCode::DatabaseFailed);
        $limited = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => 'node', 'scope_id' => $inside->node_id, 'effect' => 'include']);
        $this->actingAs($limited);

        $this->get(route('admin.errors.index'))->assertInertia(fn (Assert $page) => $page->has('errors.data', 1)->where('errors.data.0.uuid', $seen->uuid)->where('codes', ['vm_locked']));

        foreach ([$hidden, $global] as $group) {
            $this->get(route('admin.errors.show', $group))->assertNotFound();
            $this->post(route('admin.errors.resolve', $group), ['generation' => 1])->assertNotFound();
        }
    }

    public function test_the_bell_counts_unresolved_errors(): void
    {
        $group = $this->record(ErrorCode::DatabaseFailed);
        $alert = fn (): ?array => collect(app(Attention::class)->items($this->admin))->firstWhere('key', 'errors');

        $this->assertSame(['critical', 1], [$alert()['level'] ?? null, $alert()['count'] ?? null]);

        $this->post(route('admin.errors.resolve', $group), ['generation' => 1]);
        $this->assertNull($alert());
    }

    public function test_an_ignored_alert_returns_when_an_error_comes_back_not_on_repeats(): void
    {
        $signature = fn (): ?string => app(Attention::class)->signatures($this->admin)['errors'];
        $group = $this->record(ErrorCode::DatabaseFailed);
        $first = $signature();
        $this->record(ErrorCode::DatabaseFailed);
        $this->assertSame($first, $signature());

        $group->refresh()->forceFill(['recovered_at' => now()])->save();
        $this->assertNull($signature());
        $this->record(ErrorCode::DatabaseFailed);
        $recovered = $signature();
        $this->assertNotContains($recovered, [null, $first]);

        $this->post(route('admin.errors.resolve', $group), ['generation' => 3]);
        $this->record(ErrorCode::DatabaseFailed);
        $this->assertNotContains($signature(), [null, $first, $recovered]);
    }

    public function test_browser_reports_are_bounded_and_limited(): void
    {
        $report = ['message' => 'TypeError: x is undefined', 'asset' => 'app-1a2b.js', 'line' => 4, 'column' => 10];
        $this->postJson(route('admin.errors.browser'), $report)->assertNoContent();
        $this->assertSame(['asset' => 'app-1a2b.js', 'line' => '4:10'], ErrorGroup::query()->sole()->parameters);

        $this->postJson(route('admin.errors.browser'), [...$report, 'asset' => 'https://evil.example/x.js'])->assertUnprocessable();

        for ($i = 0; $i < 8; $i++) {
            $this->postJson(route('admin.errors.browser'), $report)->assertNoContent();
        }

        $this->postJson(route('admin.errors.browser'), $report)->assertTooManyRequests();
        auth()->logout();
        $this->postJson(route('admin.errors.browser'), $report)->assertUnauthorized();
    }

    public function test_a_serious_error_is_mailed_without_what_it_said(): void
    {
        Notification::fake();
        PanelSettings::save(['notifications_enabled' => true]);
        $this->record(ErrorCode::StorageFull, message: 'internal-host.example.com is full');

        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert): bool => ! str_contains((string) json_encode($alert->toMail($this->admin)->toArray()), 'internal-host'));
        $this->record(ErrorCode::MailDeliveryFailed);
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);
    }

    public function test_only_unrestricted_administrators_change_how_long_errors_are_kept(): void
    {
        $limited = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);

        $this->assertNotSame([], $this->retentionErrors($limited, 45));
        $this->assertSame([], $this->retentionErrors($limited, 90));
        $this->assertSame([], $this->retentionErrors($this->admin, 45));

        // An Owner sees every resource whatever the column says.
        $this->admin->forceFill(['scope_all' => false])->save();
        $this->assertSame([], $this->retentionErrors($this->admin, 45));
    }

    /**
     * @return list<string>
     */
    private function retentionErrors(User $user, int $days): array
    {
        $request = PanelSettingsRequest::create('/', 'PUT', ['error_retention_days' => $days]);
        $request->setUserResolver(fn (): User => $user);
        $validator = validator($request->all(), []);
        $request->withValidator($validator);

        return $validator->errors()->get('error_retention_days');
    }
}
