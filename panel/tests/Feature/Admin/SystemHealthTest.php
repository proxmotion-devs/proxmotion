<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Errors\HealthErrors;
use App\Domain\Health\FailedJobs;
use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthSource;
use App\Domain\Health\Heartbeats;
use App\Domain\Health\PanelHealthSource;
use App\Domain\Installation\Requirement;
use App\Domain\Installation\Requirements;
use App\Enums\Permission;
use App\Jobs\HealthHeartbeat;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Support\Broadcasting\ReverbFallback;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PDOException;
use RedisException;
use RuntimeException;
use Tests\Concerns\ReadsNumbersAsStrings;

final class SystemHealthTest extends AdminTestCase
{
    use ReadsNumbersAsStrings;

    public function test_problems_come_first_and_link_their_error(): void
    {
        $source = Mockery::mock(PanelHealthSource::class);
        $source->shouldReceive('checks')->andReturn([
            new HealthCheck('database', 'ok', 'Fine.', ''),
            new HealthCheck('reverb', 'disabled', 'Off.', ''),
            new HealthCheck('console', 'unknown', 'Unknown.', ''),
            new HealthCheck('backup_disk', 'warning', 'Low.', ''),
            new HealthCheck('storage_disk', 'critical', 'Full.', ''),
            new HealthCheck('cache', 'ok', 'Fine.', ''),
        ]);
        $this->app->instance(HealthSource::class, $source);
        app(HealthErrors::class)->collect();
        $error = ErrorGroup::query()->where('operation', 'storage_disk')->sole();

        $this->get('/admin/system-health')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('checks', fn ($checks): bool => collect($checks)->pluck('key')->all() === ['storage_disk', 'backup_disk', 'console', 'database', 'cache', 'reverb'])
            ->where('problems.storage_disk.uuid', $error->uuid)
            ->where('problems.storage_disk.recovered_at', null)
            ->missing('problems.database'));

        // Without the Errors page there is nothing to link.
        $user = User::factory()->withTwoFactor()->withPermissions([Permission::SystemHealthView])->create();
        $this->actingAs($user)->get('/admin/system-health')->assertInertia(fn (Assert $page) => $page->where('problems', []));
    }

    public function test_permission_and_unrestricted_scope_are_required_before_collecting(): void
    {
        $source = Mockery::mock(PanelHealthSource::class);
        $source->shouldNotReceive('checks');
        $this->app->instance(PanelHealthSource::class, $source);
        $user = User::factory()->withTwoFactor()->withPermissions([])->create();
        $this->actingAs($user)->get('/admin/system-health')->assertForbidden();
        $user = User::factory()->withTwoFactor()->withPermissions([Permission::SystemHealthView])->create(['scope_all' => false]);
        $this->actingAs($user)->get('/admin/system-health')->assertForbidden();
    }

    public function test_page_exposes_only_safe_observations(): void
    {
        config(['proxmotion.console.proxy_secret' => 'secret-console-value', 'broadcasting.connections.reverb.secret' => 'secret-reverb-value']);
        $response = $this->get('/admin/system-health')->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component('admin/SystemHealth')->has('checks', fn (Assert $checks) => $checks->each(fn (Assert $check) => $check->hasAll(['key', 'status', 'details'])->etc())));
        $response->assertDontSee('secret-console-value')->assertDontSee('secret-reverb-value')->assertDontSee(storage_path());
    }

    public function test_database_size_and_failures_are_isolated_and_sanitized(): void
    {
        $source = app(PanelHealthSource::class);
        $this->assertSame('ok', $source->database()[0]->status);
        $this->assertSame('disabled', $source->databaseSize()[0]->status);
        $fake = Mockery::mock(PanelHealthSource::class)->makePartial();
        $fake->shouldReceive('database')->andThrow(new RuntimeException('password=secret /private/path'));
        $checks = collect($fake->checks())->keyBy('key');
        $this->assertSame('critical', $checks['database']->status);
        $this->assertSame('unknown', $checks['host_agent']->status);
        $this->assertStringNotContainsString('password=secret', json_encode($checks, JSON_THROW_ON_ERROR));
    }

    public function test_mysql_sizes_include_indexes_totals_and_only_ten_largest_tables(): void
    {
        DB::shouldReceive('connection->getDriverName')->andReturn('mysql');
        DB::shouldReceive('connection->getDatabaseName')->andReturn('panel_test');
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $rows[] = (object) ['name' => 'table_'.$i, 'data_bytes' => 20, 'index_bytes' => 10];
        }
        DB::shouldReceive('select')->once()->with(Mockery::type('string'), ['panel_test'])->andReturn($rows);
        $checks = app(PanelHealthSource::class)->databaseSize();
        $this->assertCount(1, $checks);
        $this->assertSame(['total' => '360.0 B', 'data' => '240.0 B', 'indexes' => '120.0 B'], $checks[0]->parameters);
        $this->assertCount(10, $checks[0]->details);
        $this->assertSame(['table_0', '30.0 B'], [$checks[0]->details[0]->label, $checks[0]->details[0]->value]);
    }

    public function test_worker_and_scheduler_heartbeats_detect_stale_and_missing_work(): void
    {
        config(['queue.default' => 'redis']);
        $source = app(PanelHealthSource::class);
        foreach (['scheduler', 'worker'] as $component) {
            // The scheduler runs while the worker is looked at.
            Cache::put('health:scheduler', now()->timestamp);
            Cache::forget('health:'.$component);
            $this->assertSame('critical', $source->heartbeat($component)[0]->status);
            $this->assertNull($source->heartbeat($component)[0]->observed_at);
            Cache::put('health:'.$component, now()->timestamp);
            $this->assertSame('ok', $source->heartbeat($component)[0]->status);
            Cache::put('health:'.$component, now()->subSeconds(181)->timestamp);
            $this->assertSame('critical', $source->heartbeat($component)[0]->status);
        }
        (new HealthHeartbeat)->handle();
        $this->assertSame('ok', $source->heartbeat('worker')[0]->status);
        config(['queue.default' => 'sync']);
        $this->assertSame('critical', $source->heartbeat('worker')[0]->status);
    }

    public function test_a_stopped_scheduler_does_not_accuse_the_worker(): void
    {
        config(['queue.default' => 'redis']);
        $source = app(PanelHealthSource::class);
        Heartbeats::beat('scheduler');
        Heartbeats::beat('worker');

        $this->travel(4)->minutes();
        $this->assertSame('critical', $source->heartbeat('scheduler')[0]->status);
        $this->assertSame('unknown', $source->heartbeat('worker')[0]->status);

        // Back again: the worker has three minutes to answer its first heartbeat.
        Heartbeats::beat('scheduler');
        $this->assertSame('ok', $source->heartbeat('scheduler')[0]->status);
        $this->assertSame('unknown', $source->heartbeat('worker')[0]->status);

        foreach (range(1, 4) as $ignored) {
            $this->travel(1)->minutes();
            Heartbeats::beat('scheduler');
        }

        $this->assertSame('critical', $source->heartbeat('worker')[0]->status);
        Heartbeats::beat('worker');
        $this->assertSame('ok', $source->heartbeat('worker')[0]->status);
    }

    public function test_one_service_that_is_down_is_one_problem(): void
    {
        foreach ([['redis', RedisException::class, ['cache', 'queue', 'queueAge']], ['database', PDOException::class, ['databaseSize', 'cache', 'failedJobs']]] as [$service, $exception, $others]) {
            $fake = Mockery::mock(PanelHealthSource::class)->makePartial();

            foreach ([$service, ...$others] as $method) {
                $fake->shouldReceive($method)->andThrow(new $exception('Connection refused at secret-host'));
            }

            $checks = collect($fake->checks())->keyBy('key');
            $this->assertSame('critical', $checks[$service]->status);

            foreach ($others as $method) {
                $this->assertSame('unknown', $checks[Str::snake($method)]->status, $method);
                $this->assertStringStartsWith('Not checked:', $checks[Str::snake($method)]->message);
            }

            $this->assertStringNotContainsString('secret-host', json_encode($checks, JSON_THROW_ON_ERROR));
        }
    }

    private function failJob(string $job, string $exception): void
    {
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => json_encode(['displayName' => $job, 'data' => 'payload-secret']), 'exception' => $exception, 'failed_at' => now()]);
    }

    public function test_failed_jobs_are_listed_by_cause_and_removed(): void
    {
        $trace = "\nStack trace:\n#0 /var/www/panel/app/X.php(3): send('trace-secret')";
        $this->failJob('App\\Jobs\\DeliverWebhook', "RuntimeException: Delivery 12 failed, Bearer abcdef123456 in /var/www/panel/app/X.php:3{$trace}");
        $this->failJob('App\\Jobs\\DeliverWebhook', "RuntimeException: Delivery 13 failed, Bearer abcdef123456 in /var/www/panel/app/X.php:3{$trace}");
        $this->failJob('App\\Jobs\\SyncCluster', "Illuminate\\Database\\QueryException: SQLSTATE[23000]: Integrity (SQL: insert into x values (sql-secret)) in /var/www/panel/vendor/Connection.php:8{$trace}");

        $groups = FailedJobs::groups();
        $this->assertSame([['SyncCluster', 'QueryException', 'SQLSTATE 23000', 1], ['DeliverWebhook', 'RuntimeException', 'Delivery 13 failed, [removed]', 2]],
            array_map(fn (array $group): array => [$group['job'], $group['exception'], $group['cause'], $group['count']], $groups));

        $response = $this->get('/admin/system-health')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('failedJobs', 2)->where('failedJobs.1.count', 2)->where('canRemoveFailedJobs', true));
        foreach (['payload-secret', 'trace-secret', 'sql-secret', 'abcdef123456', '/var/www'] as $secret) {
            $response->assertDontSee($secret);
        }

        // One that fails after the page was loaded stays.
        $this->failJob('App\\Jobs\\DeliverWebhook', "RuntimeException: Delivery 14 failed, Bearer abcdef123456 in /var/www/panel/app/X.php:3{$trace}");
        $url = "/admin/system-health/failed-jobs/{$groups[1]['key']}?until={$groups[1]['until']}";
        $this->from('/admin/system-health')->delete($url)->assertRedirect('/admin/system-health');
        $this->assertSame([1, 1], array_column(FailedJobs::groups(), 'count'));
        $entry = AuditLog::query()->where('action', 'failed_jobs.removed')->sole();
        $this->assertSame(2, $entry->properties['count']);

        $this->delete("/admin/system-health/failed-jobs/{$groups[1]['key']}")->assertSessionHasErrors('until');

        // Seeing the checks is not seeing errors, and removing needs its own permission.
        $viewer = User::factory()->withTwoFactor()->withPermissions([Permission::SystemHealthView])->create();
        $this->actingAs($viewer)->get('/admin/system-health')->assertInertia(fn (Assert $page) => $page->where('failedJobs', []));
        $this->delete($url)->assertForbidden();
    }

    public function test_an_unreadable_failure_still_gets_a_group(): void
    {
        $this->failJob('not a class!', 'garbage');
        $this->assertSame(['—', '—', ''], [FailedJobs::groups()[0]['job'], FailedJobs::groups()[0]['exception'], FailedJobs::groups()[0]['cause']]);
        config(['queue.failed.driver' => 'null']);
        $this->assertSame([], FailedJobs::groups());
    }

    public function test_the_worker_heartbeat_is_queued_at_once(): void
    {
        Queue::fake();
        $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'health:worker');
        $event->run($this->app);

        // While the event still exists, as in a schedule:run that lasts a minute.
        Queue::assertPushed(HealthHeartbeat::class, 1);
    }

    public function test_the_native_host_agent_is_not_asked_for_in_docker(): void
    {
        config(['proxmotion.container' => true]);

        $this->assertNotContains('host_agent', array_column(app(PanelHealthSource::class)->checks(), 'key'));
    }

    public function test_numbers_redis_gives_back_as_strings_are_healthy(): void
    {
        $this->useStringNumberCache();
        config(['queue.default' => 'redis']);
        $source = app(PanelHealthSource::class);
        $this->assertSame('ok', $source->cache()[0]->status);
        (new HealthHeartbeat)->handle();
        $this->assertSame('ok', $source->heartbeat('worker')[0]->status);
        $this->assertNotNull($source->heartbeat('worker')[0]->observed_at);

        // phpredis answers false for an empty list.
        Redis::shouldReceive('connection->lindex')->andReturn(false);
        $this->assertSame(['ok', 0], [$source->queueAge()[0]->status, $source->queueAge()[0]->parameters['seconds']]);
    }

    public function test_cache_redis_queue_and_failed_job_observations(): void
    {
        $source = app(PanelHealthSource::class);
        $this->assertSame('ok', $source->cache()[0]->status);
        $this->assertSame('disabled', $source->redis()[0]->status);
        config(['queue.default' => 'redis']);
        Redis::shouldReceive('connection->ping')->andReturn(true);
        $this->assertSame('ok', $source->redis()[0]->status);
        Queue::shouldReceive('connection->size')->andReturn(4);
        $this->assertSame(4, $source->queue()[0]->parameters['count']);
        Redis::shouldReceive('connection->lindex')->andReturn(json_encode(['createdAt' => now()->subSeconds(45)->timestamp]));
        $this->assertSame(45, $source->queueAge()[0]->parameters['seconds']);
        config(['queue.default' => 'sync']);
        $this->assertSame('critical', $source->queue()[0]->status);
        $this->assertSame('unknown', $source->queueAge()[0]->status);
        $this->assertSame('ok', $source->failedJobs()[0]->status);
        DB::table('failed_jobs')->insert(['uuid' => 'test', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'sensitive', 'failed_at' => now()]);
        DB::table('failed_jobs')->insert(['uuid' => 'test-2', 'connection' => 'redis', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\SyncCluster']), 'exception' => 'sensitive', 'failed_at' => now()]);
        $failed = $source->failedJobs()[0];
        $this->assertSame('warning', $failed->status);
        $this->assertSame(['Last failure', 'SyncCluster', '—'], array_column($failed->details, 'label'));
        $this->assertStringNotContainsString('sensitive', json_encode($failed, JSON_THROW_ON_ERROR));
        config(['queue.failed.driver' => null]);
        $this->assertSame('unknown', $source->failedJobs()[0]->status);
    }

    public function test_reverb_and_console_configuration_never_return_values(): void
    {
        $source = app(PanelHealthSource::class);
        config(['broadcasting.default' => 'log']);
        $this->assertSame('disabled', $source->reverb()[0]->status);
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => '', 'broadcasting.connections.reverb.secret' => null]);
        $this->assertSame('unknown', $source->reverb()[0]->status);
        ReverbFallback::apply(config());
        $this->assertSame('log', config('broadcasting.default'));
        $this->assertSame('unknown', $source->reverb()[0]->status);
        config([ReverbFallback::CONFIG_KEY => [], 'broadcasting.default' => 'reverb']);
        config(['broadcasting.connections.reverb.key' => 'secret-key', 'broadcasting.connections.reverb.secret' => 'secret-value', 'broadcasting.connections.reverb.app_id' => 'id']);
        $this->assertSame('ok', $source->reverb()[0]->status);
        $this->app->detectEnvironment(fn () => 'production');
        config(['proxmotion.console.allowed_origins' => null]);
        $this->assertSame('critical', $source->console()[0]->status);
        config(['proxmotion.console.allowed_origins' => 'https://example.com', 'proxmotion.console.proxy_secret' => 'secret-value']);
        $this->assertSame('unknown', $source->console()[0]->status);
        $this->assertStringNotContainsString('secret-value', json_encode([$source->console(), $source->reverb()], JSON_THROW_ON_ERROR));
    }

    public function test_php_missing_requirements_and_collector_failures(): void
    {
        $requirements = Mockery::mock(Requirements::class);
        $requirements->shouldReceive('php')->andReturn([new Requirement('PHP extension zip', false)]);
        $this->app->instance(Requirements::class, $requirements);
        $this->assertSame('critical', app(PanelHealthSource::class)->php()[0]->status);
        foreach (['databaseSize' => 'database_size', 'cache' => 'cache', 'redis' => 'redis', 'queue' => 'queue', 'queueAge' => 'queue_age', 'failedJobs' => 'failed_jobs', 'php' => 'php'] as $method => $key) {
            $fake = Mockery::mock(PanelHealthSource::class)->makePartial();
            $fake->shouldReceive($method)->andThrow(new RuntimeException('password=hidden-credential'));
            $checks = collect($fake->checks())->keyBy('key');
            $this->assertContains($checks[$key]->status, ['critical', 'unknown']);
            $this->assertStringNotContainsString('hidden-credential', json_encode($checks, JSON_THROW_ON_ERROR));
        }
    }

    public function test_disks_apply_thresholds_and_sizes_do_not_return_paths(): void
    {
        $source = Mockery::mock(PanelHealthSource::class)->makePartial();
        $source->shouldReceive('diskSpace')->andReturn([20.0, 100.0], [14.0, 100.0], [4.0, 100.0]);
        foreach (['ok', 'warning', 'critical'] as $status) {
            $this->assertSame($status, $source->disk('storage_disk', storage_path())[0]->status);
        }
        $real = app(PanelHealthSource::class);
        $this->assertSame('ok', $real->php()[0]->status);
        $this->assertSame('ok', $real->directorySize('logs_size', storage_path('logs'))[0]->status);
        $large = $real->directorySize('large', app_path(), files: 5)[0];
        $this->assertSame(['ok', 'Directory size: more than :size; counting all of it would take too long.'], [$large->status, $large->message]);
        // Kept as well: a directory that is too large is not counted again at every poll.
        $this->assertSame($large->message, $real->directorySize('large', app_path())[0]->message);
        $fake = Mockery::mock(PanelHealthSource::class)->makePartial();
        $fake->shouldReceive('diskSpace')->andReturn([false, false]);
        $fake->shouldReceive('directorySize')->andThrow(new RuntimeException('secret-path'));
        $checks = collect($fake->checks())->keyBy('key');
        $this->assertSame('unknown', $checks['storage_disk']->status);
        $this->assertSame('unknown', $checks['logs_size']->status);
    }
}
