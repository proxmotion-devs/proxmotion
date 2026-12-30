<?php

declare(strict_types=1);

namespace Tests\Feature\Errors;

use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorContext;
use App\Domain\Errors\ErrorEnd;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\ErrorSpool;
use App\Domain\Errors\ExceptionCodes;
use App\Domain\Errors\HealthErrors;
use App\Domain\Errors\OperationErrors;
use App\Domain\Errors\WorkerActivity;
use App\Domain\Health\HealthCheck;
use App\Domain\Health\PanelHealthSource;
use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\Servers\ServerVerifier;
use App\Enums\AppRunKind;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AppInstallation;
use App\Models\AppRecipe;
use App\Models\AppRun;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\IdempotencyKey;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\ServerCreator;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use RedisException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * What the error center records (docs/adr/0073 §1, 2, 4).
 */
class ErrorRecorderTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A test before may have ended inside a failing job.
        ErrorContext::endJob();

        File::deleteDirectory(ErrorSpool::directory());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory(ErrorSpool::directory()));
    }

    private function recorder(): ErrorRecorder
    {
        return app(ErrorRecorder::class);
    }

    private function capture(string $message = 'It broke', bool $condition = false, ?string $key = null): void
    {
        $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::Unknown, 'panel', message: $message, parameters: ['exception' => 'X'], key: $key, condition: $condition));
    }

    public function test_repeats_are_counted_with_one_sample_per_minute(): void
    {
        $this->freezeTime();
        $this->capture('Disk 1 broke');
        $this->capture('Disk 2 broke');
        $this->travel(2)->minutes();
        $this->capture('Disk 3 broke');
        $this->capture('Something else');

        $group = ErrorGroup::query()->where('summary', 'like', 'Disk%')->sole();
        $this->assertSame([3, 3, 2], [$group->occurrences, $group->generation, $group->samples()->count()]);
        $this->assertSame(2, ErrorGroup::query()->count());
    }

    public function test_one_failure_seen_twice_is_counted_once(): void
    {
        $this->capture(key: 'task:1');
        $this->capture(key: 'task:1');

        $this->assertSame(1, ErrorGroup::query()->sole()->occurrences);
    }

    public function test_a_lasting_state_is_counted_when_it_begins(): void
    {
        $this->capture(condition: true);
        $this->capture(condition: true);
        $this->assertSame(1, ErrorGroup::query()->sole()->occurrences);

        $this->recorder()->recover('panel');
        $this->assertNotNull(ErrorGroup::query()->sole()->recovered_at);

        $this->capture(condition: true);
        $group = ErrorGroup::query()->sole();
        $this->assertSame([2, null], [$group->occurrences, $group->recovered_at]);
    }

    public function test_a_lasting_state_says_how_long_and_how_often_it_was_seen(): void
    {
        // Not across the end of a second.
        $this->freezeSecond();
        $this->capture(condition: true);
        $this->assertNull(ErrorGroup::query()->sole()->lasting());

        $this->travel(5)->minutes();
        $this->capture(condition: true);
        $this->travel(5)->minutes();
        $this->assertSame('Ongoing for 10 minutes, seen in 2 checks', ErrorGroup::query()->sole()->lasting());

        $this->recorder()->recover('panel');
        $this->travel(1)->hours();
        $this->assertSame('Lasted 10 minutes, seen in 2 checks', ErrorGroup::query()->sole()->lasting());

        // It begins again: counted from there.
        $this->capture(condition: true);
        $this->assertNull(ErrorGroup::query()->sole()->lasting());
    }

    public function test_without_the_database_errors_wait_on_the_disk_and_are_recorded_once(): void
    {
        Schema::rename('error_groups', 'error_groups_gone');
        $this->capture('password=hunter2 while the database was down');
        Schema::rename('error_groups_gone', 'error_groups');

        $spool = (string) file_get_contents(ErrorSpool::directory().'/events.jsonl');
        $this->assertStringNotContainsString('hunter2', $spool);
        $this->assertSame(0, ErrorGroup::query()->count());

        $this->artisan('errors:collect')->assertSuccessful();
        $this->assertSame(1, ErrorGroup::query()->where('code', 'unknown_error')->sole()->occurrences);

        // The same line again, e.g. after a crash between recording and deleting it.
        file_put_contents(ErrorSpool::directory().'/events.jsonl', $spool."damaged\n");
        $this->artisan('errors:collect')->assertSuccessful();
        $this->assertSame(1, ErrorGroup::query()->where('code', 'unknown_error')->sole()->occurrences);
    }

    public function test_the_count_of_dropped_errors_waits_for_the_database_too(): void
    {
        app(ErrorSpool::class)->keepDropped(3);
        Schema::rename('error_groups', 'error_groups_gone');

        try {
            $this->artisan('errors:collect')->assertSuccessful();
        } finally {
            Schema::rename('error_groups_gone', 'error_groups');
        }

        $this->assertSame('3', file_get_contents(ErrorSpool::directory().'/dropped'));
        $this->artisan('errors:collect')->assertSuccessful();
        $this->assertSame(3, ErrorGroup::query()->where('code', 'errors_dropped')->sole()->occurrences);
    }

    public function test_an_error_about_a_server_waits_on_the_disk_too(): void
    {
        $this->buildInfrastructure();
        $server = Server::factory()->create();
        $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::PipelineStageFailed, 'task', 'reboot', $server, 'It broke'));
        ErrorGroup::query()->delete();

        Schema::rename('nodes', 'nodes_gone');
        Schema::rename('error_groups', 'error_groups_gone');
        $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::PipelineStageFailed, 'task', 'reboot', $server, 'It broke'));
        Schema::rename('error_groups_gone', 'error_groups');
        Schema::rename('nodes_gone', 'nodes');

        $this->artisan('errors:collect')->assertSuccessful();
        $group = ErrorGroup::query()->where('source', 'task')->sole();
        $this->assertSame([$server->uuid, $server->node_id, $server->cluster_id], [$group->subject_uuid, $group->node_id, $group->cluster_id]);
    }

    public function test_only_the_last_attempt_of_a_job_is_an_error(): void
    {
        config(['queue.default' => 'database']);
        FailingProbeJob::dispatch();

        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame(0, ErrorGroup::query()->count());

        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame(['queue_job_failed', 'FailingProbeJob', 1], array_values(ErrorGroup::query()->sole()->only(['code', 'operation', 'occurrences'])));
    }

    public function test_a_long_job_is_not_a_dead_worker(): void
    {
        $worker = fn (): ?ErrorGroup => ErrorGroup::query()->where('source', 'health')->where('operation', 'worker')->first();
        config(['queue.default' => 'redis']);
        WorkerActivity::started('redis');
        $this->travel(10)->minutes();
        Cache::put('health:scheduler', now()->timestamp, 600);
        app(HealthErrors::class)->collect();
        $this->assertNull($worker());
        // The page says so too, instead of asking for a restart that would end the job.
        $check = collect(app(PanelHealthSource::class)->checks())->firstOrFail(fn (HealthCheck $check): bool => $check->key === 'worker');
        $this->assertSame('unknown', $check->status);
        $this->assertStringContainsString('busy with a long job', $check->message);

        WorkerActivity::ended('redis');
        $this->travel(4)->minutes();
        Cache::put('health:scheduler', now()->timestamp, 600);
        app(HealthErrors::class)->collect();
        $this->assertSame('heartbeat_missed', $worker()?->code);
    }

    public function test_an_outage_ends_once_the_service_answers_again(): void
    {
        $failed = fn (int|string $state): PDOException => new class($state) extends PDOException
        {
            public function __construct(int|string $state)
            {
                parent::__construct('failed');
                $this->code = $state;
            }
        };
        $this->recorder()->report($failed(2002));
        $this->recorder()->report($failed('42S02'));
        $group = fn (string $summary): ErrorGroup => ErrorGroup::query()->where('summary', $summary)->sole();

        // It may still come and go.
        app(HealthErrors::class)->collect();
        $this->assertNull($group('SQLSTATE 2002')->recovered_at);

        $this->travel(11)->minutes();
        app(HealthErrors::class)->collect();
        $this->assertNotNull($group('SQLSTATE 2002')->recovered_at);
        // A missing table is not an outage: the database answers and it still fails.
        $this->assertNull($group('SQLSTATE 42S02')->recovered_at);

        $this->recorder()->report($failed(2002));
        $this->assertNull($group('SQLSTATE 2002')->recovered_at);
    }

    public function test_a_redis_outage_is_closed_by_the_code_of_its_check(): void
    {
        $this->recorder()->report(new RedisException('getaddrinfo for redis failed'));
        $this->recorder()->recoverOutage(ErrorCode::RedisUnavailable);
        $this->assertNull(ErrorGroup::query()->sole()->recovered_at);

        $this->travel(11)->minutes();
        $this->recorder()->recoverOutage(ErrorCode::DatabaseFailed);
        $this->assertNull(ErrorGroup::query()->sole()->recovered_at);
        $this->recorder()->recoverOutage(ErrorCode::RedisUnavailable);
        $this->assertNotNull(ErrorGroup::query()->sole()->recovered_at);
    }

    public function test_errors_nothing_reports_a_success_of_end_when_they_stay_away(): void
    {
        foreach (['web' => ErrorCode::WebRequestFailed, 'queue' => ErrorCode::QueueJobFailed, 'browser' => ErrorCode::BrowserRuntimeFailed, 'command' => ErrorCode::ScheduledCommandFailed] as $source => $code) {
            $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make($code, $source, 'operation'));
        }
        $open = fn (): array => ErrorGroup::query()->whereNull('recovered_at')->whereIn('source', ['web', 'queue', 'browser', 'command'])->orderBy('source')->pluck('source')->all();

        // What fails once a day, some minutes later each time, stays open.
        $this->travel(25)->hours();
        app(HealthErrors::class)->collect();
        $this->assertSame(['browser', 'command', 'queue', 'web'], $open());

        // A weekly command is closed by its next success only.
        $this->travel(12)->hours();
        app(HealthErrors::class)->collect();
        $this->assertSame(['command'], $open());
    }

    public function test_each_prune_is_an_operation_of_its_own(): void
    {
        $prune = function (string $model, int $exit): void {
            $task = app(Schedule::class)->command('model:prune', ['--model' => [$model]]);
            $task->exitCode = $exit;
            event($exit === 0 ? new ScheduledTaskFinished($task, 1.0) : new ScheduledTaskFailed($task, new RuntimeException('exit 1')));
        };

        $prune(Task::class, 1);
        $group = ErrorGroup::query()->sole();
        $this->assertSame('model:prune Task', $group->operation);
        $prune(IdempotencyKey::class, 0);
        $this->assertNull($group->refresh()->recovered_at);
        $prune(Task::class, 0);
        $this->assertNotNull($group->refresh()->recovered_at);
    }

    public function test_a_flood_of_new_errors_is_capped_and_says_so(): void
    {
        for ($i = 0; $i < 203; $i++) {
            $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::Unknown, 'panel', "operation-{$i}"));
        }

        $this->assertSame(200, ErrorGroup::query()->where('code', 'unknown_error')->count());
        $dropped = ErrorGroup::query()->where('code', 'errors_dropped')->sole();
        $this->assertSame([3, ['count' => '3']], [$dropped->occurrences, $dropped->parameters]);
    }

    public function test_capturing_never_throws(): void
    {
        $this->recorder()->capture(fn () => throw new RuntimeException('in the adapter'));

        $this->assertSame(0, ErrorGroup::query()->count());
    }

    public function test_exceptions_get_their_codes(): void
    {
        $codes = array_map(fn (\Throwable $e): ?string => ExceptionCodes::for($e)?->value, [
            new ProxmoxTlsVerificationFailed('x'), new ProxmoxUnreachable('x'), new ProxmoxAuthenticationFailed('x'),
            new TransportException('x'), new RedisException('x'), new PDOException('x'), new RuntimeException('x'),
        ]);

        $this->assertSame(['proxmox_tls_failed', 'proxmox_unreachable', 'proxmox_access_denied', 'mail_delivery_failed', 'redis_unavailable', 'database_failed', null], $codes);
        $this->assertSame(ErrorCode::NetworkBridgeMissing, ExceptionCodes::forMessage("bridge 'vmbr9' does not exist"));
        $this->assertSame(ErrorCode::StorageFull, ExceptionCodes::forMessage('write failed: No space left on device'));
        $this->assertSame(ErrorCode::VmLocked, ExceptionCodes::forMessage('VM is locked (backup)'));
        $this->assertTrue(is_a(ReverseDnsFailed::class, \Throwable::class, true) && is_a(PanelBackupFailed::class, \Throwable::class, true));
        $this->assertStringNotContainsString('secret', ExceptionCodes::message(new PDOException('insert secret')));
    }

    public function test_a_failed_request_is_recorded_with_the_reference_its_error_page_shows(): void
    {
        config(['app.debug' => false]);
        Route::get('error-probe', fn () => throw new RuntimeException('token=abcdef broke'))->name('error-probe')->middleware('web');

        $response = $this->get('error-probe?password=hunter2');

        $response->assertStatus(500);
        $group = ErrorGroup::query()->sole();
        $sample = ErrorOccurrence::query()->sole();
        $this->assertSame(['web_request_failed', 'error-probe'], [$group->code, $group->operation]);
        $response->assertInertia(fn ($page) => $page->component('errors/Show')->where('reference', $sample->correlation_id));
        // A repeat within the minute gets no sample, but its reference finds the error.
        $references = [];
        $this->get('error-probe')->assertInertia(function ($page) use (&$references): void {
            $references[] = $page->toArray()['props']['reference'];
        });
        $this->assertSame(1, ErrorOccurrence::query()->count());
        $this->assertSame([$sample->correlation_id, ...$references], explode(' ', (string) $group->refresh()->recent_references));
        $this->actingAs(User::factory()->withTwoFactor()->create())->get(route('admin.errors.index', ['q' => $references[0]]))
            ->assertInertia(fn ($page) => $page->has('errors.data', 1));
        $this->assertStringNotContainsString('hunter2', (string) json_encode([$group, $sample]));
        $this->assertStringNotContainsString('abcdef', (string) json_encode([$group, $sample]));
    }

    public function test_a_missing_page_and_a_refused_form_are_no_errors(): void
    {
        $this->get('no-such-page')->assertNotFound();
        $this->post('login', [])->assertSessionHasErrors();

        $this->assertSame(0, ErrorGroup::query()->count());
    }

    public function test_an_unreachable_gateway_names_bridge_and_vlan_and_recovers(): void
    {
        $this->buildInfrastructure();
        $this->ipv4Pool->forceFill(['vlan_tag' => 429])->save();
        $proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $proxmox->verifyOutput[100] = "hostname=web1.example.com\ndisk=42949672960\ngateway=203.0.113.1 fail\ndns=ok\n";

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $group = ErrorGroup::query()->where('code', 'guest_gateway_unreachable')->sole();
        $this->assertSame(['gateway' => '203.0.113.1', 'bridge' => 'vmbr0', 'vlan' => '429'], array_slice($group->parameters ?? [], 0, 3));
        $this->assertSame([$server->uuid, $this->node->id, 'servers.view'], [$group->subject_uuid, $group->node_id, $group->permission]);

        // The pool's gateway was mistyped: the right one answers.
        $this->ipv4Pool->forceFill(['gateway' => '203.0.113.254'])->save();
        $proxmox->verifyOutput[100] = "hostname=web1.example.com\ndisk=42949672960\ngateway=203.0.113.254 ok\ndns=ok\n";
        app(ServerVerifier::class)->verify($server);
        $this->assertNotNull($group->refresh()->recovered_at);
    }

    public function test_a_failed_server_operation_is_one_error_about_the_server(): void
    {
        $this->buildInfrastructure();
        // No template on Proxmox: the clone fails.
        (new FakeProxmoxCluster)->install();

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $this->assertSame(TaskStatus::Failed, $server->tasks()->sole()->status);
        $group = ErrorGroup::query()->sole();
        $this->assertSame(['task', Server::class, $server->uuid, 1], [$group->source, 'App\\Models\\'.$group->subject_type, $group->subject_uuid, $group->occurrences]);
    }

    public function test_a_terminated_server_leaves_no_open_errors_and_a_reinstalled_one_none_of_its_old_system(): void
    {
        $this->buildInfrastructure();
        $server = Server::factory()->create();
        $record = function (string $source, string $operation) use ($server): ErrorGroup {
            $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::PipelineStageFailed, $source, $operation, $server, 'It broke'));

            return ErrorGroup::query()->where('source', $source)->where('operation', $operation)->sole();
        };
        $done = function (TaskType $type) use ($server): void {
            $task = (new Task)->forceFill(['type' => $type, 'started_at' => now()])->setRelation('server', $server);
            app(OperationErrors::class)->taskSucceeded($task);
        };

        [$script, $hostname, $backup] = [$record('script', 'provisioned'), $record('task', 'change_hostname'), $record('task', 'create_backup')];
        $this->travel(1)->minutes();
        $done(TaskType::Reinstall);
        $new = $record('verification', 'dns');
        $this->assertNotNull($script->refresh()->recovered_at);
        $this->assertNotNull($hostname->refresh()->recovered_at);
        $this->assertNull($backup->refresh()->recovered_at);
        $this->assertNull($new->refresh()->recovered_at);

        $done(TaskType::Terminate);
        $this->assertSame(0, ErrorGroup::query()->whereNull('recovered_at')->count());
    }

    public function test_one_action_of_an_app_does_not_settle_another(): void
    {
        $this->buildInfrastructure();
        $installation = (new AppInstallation)->setRelation('recipe', (new AppRecipe)->forceFill(['slug' => 'wireguard']))->setRelation('server', Server::factory()->create());
        $run = fn (string $action): AppRun => (new AppRun)->forceFill(['uuid' => (string) Str::uuid(), 'kind' => AppRunKind::Action, 'action' => $action])->setRelation('installation', $installation);
        $errors = app(OperationErrors::class);

        $errors->appRunFailed($run('add_client'), 'It broke', null);
        $errors->appRunSucceeded($run('list_clients'));
        $this->assertNull(ErrorGroup::query()->sole()->recovered_at);
        $errors->appRunSucceeded($run('add_client'));
        $this->assertNotNull(ErrorGroup::query()->sole()->recovered_at);
    }

    public function test_a_delivered_message_ends_the_mail_error_and_no_other(): void
    {
        report(new TransportException('No route to the mail server'));
        report(new TransportException('Expected response code "250/251/252" but got code "550", with message "550 No such user".'));
        report(new RedisException('Connection refused'));
        $this->assertSame(3, ErrorGroup::query()->whereNull('recovered_at')->count());

        $this->travel(1)->minutes();
        Mail::raw('It works', fn (Message $message) => $message->to('admin@example.com'));

        $this->assertEqualsCanonicalizing(['mail_delivery_failed', 'redis_unavailable'], ErrorGroup::query()->whereNull('recovered_at')->pluck('code')->all());
        $over = ErrorGroup::query()->whereNotNull('recovered_at')->sole();
        $this->assertSame(['No route to the mail server', ErrorEnd::Success], [$over->summary, $over->recovered_by]);
    }

    public function test_old_samples_and_errors_are_deleted_and_counted_in_the_activity_log(): void
    {
        $this->capture('Old');
        $this->travel(31)->days();
        $this->capture('Newer');
        $this->artisan('errors:prune')->assertSuccessful();
        $this->assertSame([2, 1], [ErrorGroup::query()->count(), ErrorOccurrence::query()->count()]);

        $this->travel(60)->days();
        $this->artisan('errors:prune')->assertSuccessful();
        $this->assertSame('Newer', ErrorGroup::query()->sole()->summary);
        $this->assertSame(2, AuditLog::query()->where('action', 'errors.pruned')->count());
    }
}

class FailingProbeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function handle(): void
    {
        throw new RuntimeException('It broke');
    }
}
