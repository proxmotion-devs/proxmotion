<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Domain\Backups\BackupJobCommand;
use App\Domain\Dashboard\Attention;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Notice;
use App\Models\PanelBackup;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Proxmox\Data\BackupJobConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/** Backup and replication jobs of Proxmox (docs/adr/0111), as PVE 9.3.1 answers a pool-limited token. */
class BackupJobTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    private User $admin;

    /** @var list<array<string, mixed>> */
    private array $jobs;

    /** @var array<string, list<int>> */
    private array $covered = ['nightly' => [101, 102, 999]];

    /** @var array<string, list<array<string, mixed>>|null> null: the node does not answer */
    private array $tasks = ['pve1' => [], 'pve2' => []];

    /** @var array<string, list<string>> log lines per UPID */
    private array $logs = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $archives = ['pve1' => [], 'pve2' => []];

    /** @var array<string, list<array<string, mixed>>|null> */
    private array $replications = ['pve1' => [], 'pve2' => []];

    private int $logReads = 0;

    private bool $unreadable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00', 'UTC'));
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->jobs = [$this->job('nightly', $this->at('2027-03-02 01:00:00'))];
        $node = fn (Request $request): string => preg_match('#/nodes/([^/]+)/#', $request->url(), $match) === 1 ? $match[1] : '';
        $down = fn () => Http::response(['data' => null, 'message' => 'no'], 500);

        $this->fakeProxmox([
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online'], ['node' => 'pve2', 'status' => 'online']]]),
            '*/api2/json/cluster/resources?type=vm' => Http::response(['data' => [
                ['id' => 'qemu/101', 'vmid' => 101, 'name' => 'a', 'node' => 'pve1', 'type' => 'qemu', 'template' => 0, 'status' => 'running', 'pool' => 'customers'],
                ['id' => 'qemu/102', 'vmid' => 102, 'name' => 'b', 'node' => 'pve2', 'type' => 'qemu', 'template' => 0, 'status' => 'running', 'pool' => 'customers'],
                ['id' => 'qemu/999', 'vmid' => 999, 'name' => 'private', 'node' => 'pve1', 'type' => 'qemu', 'template' => 0, 'status' => 'running', 'pool' => ''],
            ]]),
            '*/api2/json/cluster/backup/*/included_volumes' => function (Request $request) {
                preg_match('#/backup/([^/]+)/#', $request->url(), $match);
                if ($this->unreadable) {
                    return Http::response(['data' => ['children' => 'unavailable']]);
                }

                return Http::response(['data' => ['children' => array_map(fn (int $id): array => ['id' => $id, 'type' => 'qemu'], $this->covered[$match[1]] ?? [])]]);
            },
            '*/api2/json/cluster/backup' => fn () => Http::response(['data' => $this->jobs]),
            '*/api2/json/nodes/*/replication' => fn (Request $request) => $this->replications[$node($request)] === null ? $down() : Http::response(['data' => $this->replications[$node($request)]]),
            '*/api2/json/nodes/*/tasks?typefilter=vzdump*' => fn (Request $request) => $this->tasks[$node($request)] === null ? $down() : Http::response(['data' => $this->tasks[$node($request)]]),
            '*/api2/json/nodes/*/tasks/*/log?*' => function (Request $request) {
                $this->logReads++;
                preg_match('#/tasks/([^/]+)/log#', $request->url(), $match);

                return Http::response(['data' => array_map(fn (string $line): array => ['n' => 1, 't' => $line], $this->logs[rawurldecode($match[1])] ?? [])]);
            },
            '*/api2/json/nodes/*/storage/*/content?*' => fn (Request $request) => Http::response(['data' => $this->archives[$node($request)]]),
        ]);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1', 'resource_pool' => 'customers']);
    }

    private function at(string $time): int
    {
        return Carbon::parse($time, 'UTC')->getTimestamp();
    }

    /** @return array<string, mixed> */
    private function job(string $id, int $next, mixed ...$more): array
    {
        return ['id' => $id, 'type' => 'vzdump', 'schedule' => '01:00', 'enabled' => 1, 'mode' => 'snapshot', 'storage' => 'local', 'pool' => 'customers', 'next-run' => $next, ...$more];
    }

    /** A task of a job's run on a node; its UPID. */
    private function vzdump(string $node, int $start, ?int $end, ?string $status, string $command = 'vzdump --pool customers --quiet 1 --storage local --mode snapshot'): string
    {
        $upid = sprintf('UPID:%s:0011C2B4:%08X:%08X:vzdump::root@pam:', $node, count($this->logs) + 1, $start);
        array_unshift($this->tasks[$node], ['upid' => $upid, 'node' => $node, 'type' => 'vzdump', 'id' => '', 'user' => 'root@pam', 'starttime' => $start,
            // PVE calls a task that has not ended RUNNING here.
            ...($end === null ? ['status' => 'RUNNING'] : ['endtime' => $end, 'status' => $status])]);
        $this->logs[$upid] = ["INFO: starting new backup job: {$command}"];

        return $upid;
    }

    private function archive(string $node, int $vmid, int $time): void
    {
        $this->archives[$node][] = ['volid' => "local:backup/vzdump-qemu-{$vmid}-{$time}.vma.zst", 'vmid' => $vmid, 'ctime' => $time, 'size' => 1, 'content' => 'backup', 'format' => 'vma.zst'];
    }

    private function sync(?string $at = null): void
    {
        if ($at !== null) {
            $this->travelTo(Carbon::parse($at, 'UTC'));
        }
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function read(string $id = 'nightly'): BackupJob
    {
        return BackupJob::query()->where('external_id', $id)->sole();
    }

    public function test_a_run_is_put_together_from_the_tasks_of_its_nodes(): void
    {
        $this->sync();
        $this->assertSame([101, 102], $this->read()->guests, 'Guests outside the resource pool are left out.');
        $this->assertSame(StorageHealth::Unknown, $this->read()->health, 'It never ran.');

        $start = $this->at('2027-03-02 01:00:03');
        $this->vzdump('pve1', $start, $start + 60, 'OK');
        $this->vzdump('pve2', $start + 1, null, null);
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'))];
        $this->sync('2027-03-02 01:02:00');
        $this->assertTrue($this->read()->is_running);
        $this->assertNull($this->read()->last_success_at);
        $this->assertFalse($this->read()->is_overdue);

        $this->tasks['pve2'][0] = [...$this->tasks['pve2'][0], 'endtime' => $start + 90, 'status' => 'OK'];
        $this->archive('pve1', 101, $start + 1);
        $this->archive('pve2', 102, $start - 86400);
        $this->sync('2027-03-02 01:10:00');
        $job = $this->read();
        $this->assertFalse($job->is_running);
        $this->assertSame([$start, $start, 90, null], [$job->last_attempt_at?->getTimestamp(), $job->last_success_at?->getTimestamp(), $job->last_duration, $job->last_failure_at]);
        $this->assertSame([102], $job->archives['missing'] ?? null, 'Yesterday\'s archive is not of this run.');
        $this->assertSame(StorageHealth::Warning, $job->health);

        $this->archive('pve2', 102, $start + 2);
        $this->sync('2027-03-02 02:15:00');
        $this->assertSame([], $this->read()->archives['missing'] ?? null);
        $this->assertSame(StorageHealth::Ok, $this->read()->health);
        $this->assertSame(2, $this->logReads, 'The command of a known task is read once.');
        $this->assertNotNull(Notice::query()->where('event', NotificationEvent::BackupJobUnhealthy)->sole()->resolved_at);
    }

    public function test_a_failed_run_names_only_guests_of_the_pool_and_is_told_once(): void
    {
        $this->sync();
        $start = $this->at('2027-03-02 01:00:03');
        $upid = $this->vzdump('pve1', $start, $start + 5, 'job errors');
        array_push($this->logs[$upid], 'ERROR: Backup of VM 999 failed - private reason', 'ERROR: Backup of VM 101 failed - no space left');
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'))];
        $this->sync('2027-03-02 01:05:00');
        $this->sync('2027-03-02 01:10:00');

        $job = $this->read();
        $this->assertSame(StorageHealth::Critical, $job->health);
        $this->assertSame('no space left', $job->last_error);
        $this->assertNotNull($job->last_failure_at);
        $notice = Notice::query()->where('event', NotificationEvent::BackupJobUnhealthy)->sole();
        $this->assertSame(1, $notice->occurrences);
        $items = collect(app(Attention::class)->items($this->admin))->keyBy('key');
        $this->assertSame('critical', $items['backup-jobs']['level'] ?? null);

        // The job is deleted in Proxmox: the trouble went with it.
        $this->jobs = [];
        $this->sync('2027-03-02 01:15:00');
        $this->assertSame(0, BackupJob::query()->count());
        $this->assertNotNull($notice->refresh()->resolved_at);
    }

    public function test_a_run_that_fails_before_it_writes_its_command_is_found_by_its_time_and_storage(): void
    {
        $this->jobs = [
            $this->job('nightly', $this->at('2027-03-02 01:00:00'), storage: 'nas'),
            $this->job('second', $this->at('2027-03-02 01:00:00'), storage: 'nas', mode: 'stop'),
            $this->job('other', $this->at('2027-03-02 01:00:00')),
        ];
        $this->covered += ['second' => [101], 'other' => [101]];
        $this->sync();
        $start = $this->at('2027-03-02 01:00:00');
        $offline = "could not activate storage 'nas': storage 'nas' is not online";
        foreach ([$start, $start + 1, $start + 900] as $begin) {
            $this->logs[$this->vzdump('pve1', $begin, $begin, $offline)] = ["TASK ERROR: {$offline}"];
        }
        $this->sync('2027-03-02 01:20:00');
        $reads = $this->logReads;
        $this->sync('2027-03-02 01:25:00');

        foreach (['nightly', 'second'] as $id) {
            $this->assertSame(StorageHealth::Critical, $this->read($id)->health);
            $this->assertSame($offline, $this->read($id)->last_error);
            $this->assertSame(1, $this->read($id)->runs()->count());
        }
        $this->assertNull($this->read('other')->last_attempt_at, 'Its storage is not the one in the error.');
        $this->assertSame($reads, $this->logReads, 'The third task, at another time, is remembered.');
    }

    public function test_a_run_that_fails_at_once_after_a_missed_start_is_found(): void
    {
        $this->jobs = [$this->job('nightly', $this->at('2027-03-02 01:00:00'), storage: 'nas')];
        $this->sync();
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'), storage: 'nas')];
        $this->sync('2027-03-02 02:10:00');
        $this->assertTrue($this->read()->is_overdue);

        $this->jobs = [$this->job('nightly', $this->at('2027-03-04 01:00:00'), storage: 'nas')];
        $this->sync('2027-03-03 01:00:01');
        $this->assertTrue($this->read()->is_overdue, 'It has not run since.');
        $start = $this->at('2027-03-03 01:00:03');
        $offline = "could not activate storage 'nas': storage 'nas' is not online";
        $this->logs[$this->vzdump('pve1', $start, $start, $offline)] = ["TASK ERROR: {$offline}"];
        $this->sync('2027-03-03 01:05:00');

        $this->assertSame([StorageHealth::Critical, false, $offline], [$this->read()->health, $this->read()->is_overdue, $this->read()->last_error]);
    }

    public function test_a_planned_start_without_a_run_is_overdue_unless_the_panel_could_not_look(): void
    {
        $this->sync();
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'))];
        $this->sync('2027-03-02 01:30:00');
        $this->assertFalse($this->read()->is_overdue, 'An hour has not passed.');
        $this->tasks['pve2'] = null;
        $this->sync('2027-03-02 02:10:00');
        $this->assertFalse($this->read()->is_overdue, 'pve2 did not answer.');
        $this->tasks['pve2'] = [];
        $this->sync('2027-03-02 02:20:00');
        $this->assertTrue($this->read()->is_overdue);
        $this->assertSame(StorageHealth::Warning, $this->read()->health);

        // Paused on purpose.
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'), enabled: 0)];
        $this->sync('2027-03-02 02:30:00');
        $this->assertFalse($this->read()->is_overdue);
        $this->assertSame(StorageHealth::Unknown, $this->read()->health);
    }

    public function test_backups_started_by_hand_or_by_another_job_do_not_count(): void
    {
        $this->sync();
        $start = $this->at('2027-03-02 01:00:03');
        $this->vzdump('pve1', $start, $start + 5, 'OK', 'vzdump --pool customers --storage local --mode snapshot');
        $this->vzdump('pve1', $start, $start + 5, 'OK', 'vzdump 101 --storage local --mode snapshot --quiet 1');
        $this->sync('2027-03-02 01:05:00');
        $this->assertNull($this->read()->last_attempt_at);
        $this->sync('2027-03-02 01:10:00');
        $this->assertSame(2, $this->logReads);
    }

    public function test_the_command_of_a_task_is_matched_with_its_job(): void
    {
        $job = BackupJobConfig::fromArray(['id' => 'a', 'vmid' => '102,101', 'storage' => 'local', 'mode' => 'stop', 'notes-template' => "it's {{guestname}}", 'compress' => 'zstd', 'enabled' => 1, 'schedule' => '01:00']);
        $command = BackupJobCommand::parse("vzdump 101 102 --storage local --quiet 1 --mode stop --compress zstd --notes-template 'it'\\''s {{guestname}}'");
        $this->assertNotNull($command);
        $this->assertTrue($command->isScheduled());
        $this->assertSame(0, $command->differences($job));
        $this->assertSame(1, BackupJobCommand::parse("vzdump 101 102 --storage local --quiet 1 --mode stop --compress lzo --notes-template 'it'\\''s {{guestname}}'")?->differences($job));
        $this->assertNull(BackupJobCommand::parse('vzdump 101 --storage local --quiet 1 --mode stop')?->differences($job));
        $this->assertNull(BackupJobCommand::parse('vzdump 101 102 --storage other --quiet 1 --mode stop')?->differences($job));
        $this->assertNull(BackupJobCommand::parse('rm -rf /'));
    }

    public function test_replications_follow_what_their_source_node_says(): void
    {
        $now = $this->at('2027-03-01 11:55:00');
        $job = ['id' => '101-0', 'type' => 'local', 'guest' => 101, 'source' => 'pve1', 'target' => 'pve2', 'schedule' => '*/15', 'last_sync' => $now, 'last_try' => $now, 'next_sync' => $now + 900, 'fail_count' => 0, 'duration' => 3.8];
        $this->jobs = [];
        $this->replications['pve1'] = [$job, [...$job, 'id' => '999-0', 'guest' => 999]];
        $this->sync();
        $read = BackupJob::query()->sole();
        $this->assertSame(['101-0', StorageHealth::Ok, 4, 'pve2'], [$read->external_id, $read->health, $read->last_duration, $read->target]);

        foreach ([1 => StorageHealth::Warning, 3 => StorageHealth::Critical] as $failures => $health) {
            $this->replications['pve1'] = [[...$job, 'last_try' => $now + 900 * $failures, 'next_sync' => $now + 86400, 'fail_count' => $failures, 'error' => "command failed\n"]];
            $this->sync('2027-03-01 13:0'.$failures.':00');
            $this->assertSame($health, $read->refresh()->health);
            $this->assertSame('command failed', $read->last_error);
            $this->assertSame($now, $read->last_success_at?->getTimestamp());
        }
        $this->sync('2027-03-01 13:10:00');
        $this->assertSame(2, Notice::query()->where('event', NotificationEvent::BackupJobUnhealthy)->sole()->occurrences, 'Told again as it got worse, not with every try.');

        // The server moved: Proxmox turned the job around.
        $this->replications = ['pve1' => [], 'pve2' => [[...$job, 'source' => 'pve2', 'target' => 'pve1']]];
        $this->sync('2027-03-01 13:20:00');
        $this->assertSame([$read->id, 'pve2', 'pve1'], [BackupJob::query()->sole()->id, $read->refresh()->node?->name, $read->target]);

        // A node that does not answer keeps its jobs.
        $this->replications['pve2'] = null;
        $this->sync('2027-03-01 13:30:00');
        $this->assertSame(1, BackupJob::query()->count());
    }

    public function test_the_page_shows_each_kind_to_those_who_may_see_it(): void
    {
        $this->sync();
        $server = Server::factory()->create(['node_id' => Node::query()->where('name', 'pve1')->sole()->id, 'backup_slots' => 2, 'backup_schedule' => BackupSchedule::Daily]);
        (new Task)->forceFill(['server_id' => $server->id, 'type' => TaskType::CreateBackup, 'status' => TaskStatus::Failed, 'steps' => [], 'input' => ['kind' => BackupKind::Scheduled->value],
            'started_at' => now()->subMinutes(2), 'finished_at' => now()])->save();
        (new PanelBackup)->forceFill(['kind' => 'scheduled', 'status' => 'succeeded', 'panel_version' => '1.1.0', 'started_at' => now()->subSeconds(30), 'finished_at' => now(), 'verified_at' => now(), 'verify_ok' => true])->save();

        $this->actingAs($this->admin)->get('/admin/backup-jobs')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/backup-jobs/Index')
            ->has('jobs.data', 1)->where('jobs.data.0.guests', 2)->where('jobs.data.0.name', 'nightly')
            ->where('counts.all', 1)->where('counts.replication', 0)
            ->where('servers.scheduled', 1)->where('servers.last_duration', 120)->where('servers.last_success_at', null)
            ->where('panel.last_duration', 30)->where('panel.verify_ok', true)->where('panel.restore_tested_at', null));
        $this->get('/admin/backup-jobs?state=attention')->assertInertia(fn (Assert $page) => $page->has('jobs.data', 0));
        $this->get('/admin/backup-jobs?kind=other')->assertRedirect();

        $staff = User::factory()->withTwoFactor()->withPermissions([Permission::NodesView])->create();
        $this->actingAs($staff)->get('/admin/backup-jobs')->assertInertia(fn (Assert $page) => $page
            ->has('jobs.data', 1)->where('servers', null)->where('panel', null));
        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create())->get('/admin/backup-jobs')->assertForbidden();
    }

    public function test_a_backup_taken_after_the_run_does_not_stand_in_for_its_archive(): void
    {
        $this->sync();
        $start = $this->at('2027-03-02 01:00:03');
        $this->vzdump('pve1', $start, $start + 60, 'OK');
        $this->vzdump('pve2', $start + 1, $start + 90, 'OK');
        $this->archive('pve1', 101, $start + 1);
        $this->archive('pve2', 102, $start + 1800);
        $this->jobs = [$this->job('nightly', $this->at('2027-03-03 01:00:00'))];
        $this->sync('2027-03-02 01:40:00');

        $this->assertSame([102], $this->read()->archives['missing'] ?? null);
    }

    public function test_an_unreadable_list_of_guests_keeps_the_job_and_its_runs(): void
    {
        $this->sync();
        $start = $this->at('2027-03-02 01:00:00');
        $this->vzdump('pve1', $start, $start + 60, 'OK');
        $this->sync('2027-03-02 01:05:00');
        $this->assertSame(1, $this->read()->runs()->count());

        $this->unreadable = true;
        $this->sync('2027-03-02 01:10:00');
        $this->assertSame([101, 102], $this->read()->guests);
        $this->assertSame(1, $this->read()->runs()->count());
    }

    public function test_a_run_that_fails_at_once_soon_after_a_missed_start_is_found(): void
    {
        $job = fn (string $next): array => [$this->job('hourly', $this->at($next), schedule: 'hourly', storage: 'nas')];
        $this->covered = ['hourly' => [101]];
        $this->jobs = $job('2027-03-02 01:00:00');
        $this->sync();
        $this->jobs = $job('2027-03-02 02:00:00');
        $this->sync('2027-03-02 01:55:00');
        $this->assertFalse($this->read('hourly')->is_overdue);

        $this->jobs = $job('2027-03-02 03:00:00');
        $start = $this->at('2027-03-02 02:00:02');
        $offline = "could not activate storage 'nas': storage 'nas' is not online";
        $this->logs[$this->vzdump('pve1', $start, $start, $offline)] = ["TASK ERROR: {$offline}"];
        $this->sync('2027-03-02 02:05:00');

        $this->assertSame([StorageHealth::Critical, $offline], [$this->read('hourly')->health, $this->read('hourly')->last_error]);
    }

    public function test_runs_behind_more_tasks_than_one_look_reads_are_found_later(): void
    {
        $old = $this->at('2027-02-26 01:00:00');
        $this->vzdump('pve1', $old, $old + 60, 'OK');
        foreach (range(1, 120) as $minute) {
            $this->vzdump('pve1', $old + 3600 + $minute * 60, $old + 3630 + $minute * 60, 'OK', 'vzdump --all 1 --storage other --mode stop --quiet 1');
        }

        $this->sync();
        $this->assertNull($this->read()->last_success_at);
        $this->sync('2027-03-01 12:05:00');
        $this->assertSame($old, $this->read()->last_success_at?->getTimestamp());
    }
}
