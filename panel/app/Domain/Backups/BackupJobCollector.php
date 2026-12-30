<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Notifications\AdminNotifier;
use App\Enums\NotificationEvent;
use App\Enums\StorageHealth;
use App\Models\BackupJob;
use App\Models\BackupJobRun;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Storage;
use App\Proxmox\Data\BackupJobConfig;
use App\Proxmox\Data\ClusterTask;
use App\Proxmox\Data\ReplicationStatus;
use App\Proxmox\Data\Upid;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The backup and replication jobs set up on Proxmox itself, their runs and what became
 * of them, read after each sync (docs/adr/0111). Read only: the panel never changes or
 * starts a job. Jobs without a guest of the resource pool are left out (docs/adr/0071).
 */
final readonly class BackupJobCollector
{
    /** A planned start without a run is overdue after this many seconds. */
    public const int OVERDUE_AFTER = 3600;

    /** Tasks of several nodes belong to one run when they started this close together. */
    private const int SAME_RUN = 600;

    /** How far from its planned time Proxmox may start a job. */
    private const int START_TOLERANCE = 120;

    private const int FIRST_LOOK_DAYS = 35;

    private const int KEEP_DAYS = 90;

    /** Logs read per sync to find out which job a task belongs to. */
    private const int LOGS_PER_SYNC = 100;

    public function __construct(private AdminNotifier $notifier) {}

    /**
     * @param  array<string, Node>  $nodes  by name
     * @param  list<string>  $online
     * @param  list<VmResource>  $guests
     */
    public function collect(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online, array $guests): void
    {
        $places = [];
        foreach ($guests as $guest) {
            if (! $guest->template) {
                $places[$guest->vmid] = $guest->node;
            }
        }

        $error = null;
        try {
            $this->replications($cluster, $client, $nodes, $online, $places);
        } catch (ProxmoxException $e) {
            $error = $e;
        }
        $this->backups($cluster, $client, $nodes, $online, $places);

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * @param  array<string, Node>  $nodes
     * @param  list<string>  $online
     * @param  array<int, string>  $places  the node of each guest
     */
    private function backups(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online, array $places): void
    {
        $known = BackupJob::query()->where('cluster_id', $cluster->id)->where('kind', BackupJob::BACKUP)->get()->toBase()->keyBy('external_id');
        /** @var array<string, array{0: BackupJob, 1: BackupJobConfig, 2: CarbonInterface|null}> $jobs */
        $jobs = [];

        foreach ($client->cluster()->backupJobs() as $config) {
            $job = $known->get($config->id);
            try {
                $covered = $client->cluster()->backupJobGuests($config->id);
            } catch (ProxmoxException $e) {
                if ($job === null) {
                    continue;
                }
                $covered = $job->guests;
            }
            $covered = array_values(array_intersect($covered, array_keys($places)));
            sort($covered);
            if ($covered === []) {
                continue;
            }

            // The start announced last time, which may have come and gone since the one still waited for.
            $announced = $job !== null && $job->schedule === $config->schedule ? $job->next_run_at : null;
            $next = $config->enabled && $config->nextRun !== null ? Carbon::createFromTimestamp($config->nextRun) : null;
            $job ??= (new BackupJob)->forceFill(['cluster_id' => $cluster->id, 'kind' => BackupJob::BACKUP, 'external_id' => $config->id]);
            if ($job->schedule !== $config->schedule || ! $config->enabled) {
                $job->forceFill(['due_at' => null, 'is_overdue' => false]);
            } elseif ($job->is_overdue && $job->due_at !== null && $job->next_run_at?->isPast() && $job->next_run_at->greaterThan($job->due_at)) {
                // The start after a missed one: a run that fails at once is found by it (jobByStart()).
                $job->due_at = $job->next_run_at;
            }
            $job->forceFill([
                'name' => $config->comment, 'schedule' => $config->schedule, 'enabled' => $config->enabled,
                'storage' => $config->options['storage'] ?? null, 'mode' => $config->options['mode'] ?? 'snapshot',
                'guests' => $covered, 'next_run_at' => $next, 'due_at' => $job->due_at ?? $next,
            ])->save();
            $jobs[$config->id] = [$job, $config, $announced];
        }

        $this->forget($known->except(array_keys($jobs)));
        if ($jobs === []) {
            return;
        }

        $unread = $this->runs($cluster, $client, $nodes, $online, $jobs);
        foreach ($jobs as [$job]) {
            $hidden = array_filter($job->guests, fn (int $vmid): bool => in_array($places[$vmid], $unread, true));
            $this->judgeBackup($job, $client, $online, $hidden !== []);
        }
    }

    /**
     * Records the tasks of the jobs' runs.
     *
     * @param  array<string, Node>  $nodes
     * @param  list<string>  $online
     * @param  array<string, array{0: BackupJob, 1: BackupJobConfig, 2: CarbonInterface|null}>  $jobs
     * @return list<string> nodes on which a run may have started that could not be seen
     */
    private function runs(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online, array $jobs): array
    {
        $ids = array_map(fn (array $entry): int => $entry[0]->id, array_values($jobs));
        $unfinished = BackupJobRun::query()->whereIn('backup_job_id', $ids)->whereNull('ended_at')->get();
        $checked = BackupJob::query()->whereIn('id', $ids)->max('checked_at');
        // More tasks than one sync reads: the next ones go on from the same time.
        $rest = "backup-jobs:{$cluster->id}:since";
        $unfinishedSince = Cache::get($rest);
        $more = false;
        $since = min([
            ...(is_int($unfinishedSince) ? [$unfinishedSince] : []),
            is_string($checked) ? min(now()->subDays(2)->getTimestamp(), Carbon::parse($checked)->getTimestamp() - 3600) : now()->subDays(self::FIRST_LOOK_DAYS)->getTimestamp(),
            ...$unfinished->map(fn (BackupJobRun $run): int => $run->started_at->getTimestamp() - 60)->all(),
        ]);
        $unread = array_values(array_diff(array_map(strval(...), array_keys($nodes)), $online));
        $logs = self::LOGS_PER_SYNC;

        foreach ($online as $node) {
            try {
                $tasks = $client->nodes()->scheduledBackupTasks($node, $since);
            } catch (ProxmoxException) {
                $unread[] = $node;

                continue;
            }

            $recorded = BackupJobRun::query()->whereIn('backup_job_id', $ids)->where('node', $node)
                ->where('started_at', '>=', Carbon::createFromTimestamp($since))->get()->keyBy('upid');

            foreach ($tasks as $task) {
                $run = $recorded->get($task->upid);
                if ($run === null) {
                    $other = "backup-jobs:{$cluster->id}:other:".hash('xxh128', $task->upid);
                    if (Cache::has($other)) {
                        continue;
                    }
                    if ($logs-- <= 0) {
                        $more = true;
                        $unread[] = $node;

                        continue;
                    }
                    try {
                        $line = $client->tasks()->backupCommand(Upid::parse($task->upid));
                    } catch (ProxmoxException) {
                        if ($task->isRunning()) {
                            $unread[] = $node;
                        }

                        continue;
                    }
                    $command = $line === null ? null : BackupJobCommand::parse($line);
                    if ($command === null && $task->isRunning()) {
                        // It may still wait for another backup before it writes what it does.
                        $unread[] = $node;

                        continue;
                    }
                    $job = $command === null ? $this->jobByStart($task, $node, $jobs) : $this->jobOf($command, $task, $jobs);
                    if ($job === null) {
                        Cache::put($other, true, now()->addDays(self::FIRST_LOOK_DAYS + 1));

                        continue;
                    }
                    $run = (new BackupJobRun)->forceFill([
                        'backup_job_id' => $job->id, 'upid' => $task->upid, 'node' => $node, 'started_at' => Carbon::createFromTimestamp($task->startTime),
                    ]);
                }
                $this->finish($client, $run, $task, $jobs);
            }

            // A node that lost power never wrote how its task ended.
            $listed = array_map(fn (ClusterTask $task): string => $task->upid, $tasks);
            foreach ($unfinished->where('node', $node) as $run) {
                if (! in_array($run->upid, $listed, true)) {
                    $run->forceFill(['ended_at' => now(), 'ok' => false, 'error' => 'unexpected status'])->save();
                }
            }
        }

        $more ? Cache::put($rest, $since, now()->addDays(self::FIRST_LOOK_DAYS + 1)) : Cache::forget($rest);

        BackupJobRun::query()->whereIn('backup_job_id', $ids)->where('started_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return array_values(array_unique($unread));
    }

    /**
     * The job of a task that ended before it wrote its command, as it does when the
     * storage cannot be reached: the one due at that time whose storage the error names.
     *
     * @param  array<string, array{0: BackupJob, 1: BackupJobConfig, 2: CarbonInterface|null}>  $jobs
     */
    private function jobByStart(ClusterTask $task, string $node, array $jobs): ?BackupJob
    {
        if (! $task->failed()) {
            return null;
        }
        $began = Carbon::createFromTimestamp($task->startTime);

        foreach ($jobs as [$job, $config, $start]) {
            // Proxmox names the guest of a task only when the job has a single one.
            $guests = preg_split('/[\s,;]+/', $config->options['vmid'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $near = fn (?CarbonInterface $due): bool => $due !== null && abs($due->getTimestamp() - $task->startTime) <= self::START_TOLERANCE;
            $fits = $job->enabled && ($near($job->due_at) || $near($start))
                && $job->storage !== null && str_contains((string) $task->status, "'{$job->storage}'")
                && in_array($config->options['node'] ?? $node, ['', $node], true)
                && (count($guests) === 1 ? $guests[0] : '') === (string) $task->id;
            // Of two such jobs each gets one of the tasks.
            if ($fits && ! $job->runs()->where('node', $node)->whereBetween('started_at', [$began->copy()->subSeconds(self::START_TOLERANCE), $began->copy()->addSeconds(self::START_TOLERANCE)])->exists()) {
                return $job;
            }
        }

        return null;
    }

    /**
     * The job a task ran for. Of jobs with the same options, the one that was due.
     *
     * @param  array<string, array{0: BackupJob, 1: BackupJobConfig, 2: CarbonInterface|null}>  $jobs
     */
    private function jobOf(BackupJobCommand $command, ClusterTask $task, array $jobs): ?BackupJob
    {
        if (! $command->isScheduled()) {
            return null;
        }

        $best = null;
        $job = null;
        foreach ($jobs as [$candidate, $config]) {
            $differences = $command->differences($config);
            if ($differences === null) {
                continue;
            }
            $rank = [$differences, abs(($candidate->due_at?->getTimestamp() ?? 0) - $task->startTime)];
            if ($best === null || $rank < $best) {
                [$best, $job] = [$rank, $candidate];
            }
        }

        return $job;
    }

    /** @param  array<string, array{0: BackupJob, 1: BackupJobConfig, 2: CarbonInterface|null}>  $jobs */
    private function finish(ProxmoxClient $client, BackupJobRun $run, ClusterTask $task, array $jobs): void
    {
        if ($run->exists && $run->ended_at !== null) {
            return;
        }

        $error = null;
        if ($task->failed()) {
            $error = $task->status;
            try {
                $failures = $client->tasks()->backupFailures(Upid::parse($task->upid));
                foreach ($jobs as [$job]) {
                    if ($job->id === $run->backup_job_id) {
                        // Guests outside the resource pool are not named.
                        $reasons = array_unique(array_intersect_key($failures, array_flip($job->guests)));
                        $error = $reasons === [] ? $error : implode('; ', array_slice($reasons, 0, 3));
                    }
                }
            } catch (ProxmoxException) {
                // The status of the task says enough.
            }
        }

        $run->forceFill([
            'ended_at' => $task->isRunning() ? null : Carbon::createFromTimestamp($task->endTime ?? $task->startTime),
            'ok' => $task->isRunning() ? null : ! $task->failed(),
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
        ])->save();
    }

    /**
     * @param  list<string>  $online
     * @param  bool  $hidden  whether a run may have started where the panel could not look
     */
    private function judgeBackup(BackupJob $job, ProxmoxClient $client, array $online, bool $hidden): void
    {
        $runs = self::grouped($job->runs()->limit(500)->get());
        $finished = $runs->filter(fn (array $run): bool => $run['ok'] !== null);
        $last = $finished->first();
        $failure = $finished->first(fn (array $run): bool => $run['ok'] === false);
        $wasFailure = $job->last_failure_at;

        $job->forceFill([
            'is_running' => $runs->first() !== null && $runs->first()['ok'] === null,
            'last_attempt_at' => $runs->first()['start'] ?? null,
            'last_success_at' => $finished->first(fn (array $run): bool => $run['ok'] === true)['start'] ?? null,
            'last_failure_at' => $failure['start'] ?? null,
            'last_duration' => $last['seconds'] ?? null,
            'last_error' => $last['error'] ?? null,
            'checked_at' => now(),
        ]);

        $due = $job->due_at;
        if ($due !== null && $due->isPast()) {
            if ($job->last_attempt_at?->greaterThanOrEqualTo($due->copy()->subMinutes(2))) {
                $job->forceFill(['due_at' => $job->next_run_at, 'is_overdue' => false]);
            } elseif (! $hidden) {
                // A missed start stays one until the job runs again.
                $job->is_overdue = $job->is_overdue || $due->copy()->addSeconds(self::OVERDUE_AFTER)->isPast();
            }
        }

        if ($last !== null) {
            $this->archives($job, $client, $last['start'], (int) $last['seconds'], $last['nodes'], $online);
        }

        $problems = [];
        if ($job->enabled && $last !== null && $last['ok'] === false) {
            $problems[] = ['severity' => 'critical', 'message' => 'The last run failed.', 'replace' => []];
        }
        if ($job->is_overdue) {
            $problems[] = ['severity' => 'warning', 'message' => 'It did not run when it was due.', 'replace' => []];
        }
        $missing = count($job->archives['missing'] ?? []);
        if ($job->enabled && $last !== null && $last['ok'] === true && $missing > 0) {
            $problems[] = ['severity' => 'warning', 'message' => 'Archives of the last run are missing for :count servers.', 'replace' => ['count' => $missing]];
        }

        $this->judge($job, $problems, $job->enabled && $last !== null, $job->last_failure_at?->getTimestamp() !== $wasFailure?->getTimestamp());
    }

    /**
     * The tasks of several nodes put together to runs, newest first.
     *
     * @param  Collection<int, BackupJobRun>  $tasks
     * @return Collection<int, array{start: CarbonInterface, seconds: int|null, ok: bool|null, error: string|null, nodes: list<string>}>
     */
    public static function grouped(Collection $tasks): Collection
    {
        /** @var list<non-empty-list<BackupJobRun>> $groups the first of each started it */
        $groups = [];
        foreach ($tasks->sortBy(fn (BackupJobRun $run): int => $run->started_at->getTimestamp()) as $run) {
            $last = array_key_last($groups);
            if ($last !== null && $run->started_at->getTimestamp() - $groups[$last][0]->started_at->getTimestamp() <= self::SAME_RUN
                && ! in_array($run->node, array_map(fn (BackupJobRun $run): string => $run->node, $groups[$last]), true)) {
                $groups[$last][] = $run;
            } else {
                $groups[] = [$run];
            }
        }

        /** @var list<array{start: CarbonInterface, seconds: int|null, ok: bool|null, error: string|null, nodes: list<string>}> $runs */
        $runs = array_map(function (array $tasks): array {
            $start = $tasks[0]->started_at;
            $group = collect($tasks);
            $running = $group->contains(fn (BackupJobRun $run): bool => $run->ended_at === null);

            return [
                'start' => $start,
                'seconds' => $running ? null : max(0, (int) $group->max(fn (BackupJobRun $run): int => (int) $run->ended_at?->getTimestamp()) - $start->getTimestamp()),
                'ok' => $running ? null : $group->every(fn (BackupJobRun $run): bool => $run->ok === true),
                'error' => $group->first(fn (BackupJobRun $run): bool => $run->error !== null)?->error,
                'nodes' => array_map(fn (BackupJobRun $run): string => $run->node, $tasks),
            ];
        }, array_reverse($groups));

        return collect($runs);
    }

    /**
     * Whether the storage has an archive of each guest from the last finished run. Read
     * after the run and once an hour, as archives may be deleted later.
     *
     * @param  list<string>  $nodes  where the run took place
     * @param  list<string>  $online
     */
    private function archives(BackupJob $job, ProxmoxClient $client, CarbonInterface $start, int $seconds, array $nodes, array $online): void
    {
        if ($job->storage === null) {
            $job->archives = null;

            return;
        }

        $run = $start->getTimestamp();
        $before = $job->archives !== null && $job->archives['run'] === $run ? $job->archives : null;
        if ($before !== null && $before['checked_at'] !== null && $before['checked_at'] > now()->getTimestamp() - 3500) {
            return;
        }

        // Servers added to the job since were not part of that run.
        $guests = $before === null ? $job->guests : array_values(array_intersect($before['guests'], $job->guests));
        $unread = ['run' => $run, 'guests' => $guests, 'expected' => $before['expected'] ?? null, 'missing' => $before['missing'] ?? [], 'checked_at' => $before['checked_at'] ?? null];
        $shared = Storage::query()->where('name', $job->storage)->where('is_shared', true)
            ->whereHas('node', fn ($query) => $query->where('cluster_id', $job->cluster_id))->exists();
        $nodes = $shared ? array_slice(array_values(array_intersect($nodes, $online)) ?: $online, 0, 1) : $nodes;
        if ($nodes === [] || array_diff($nodes, $online) !== []) {
            $job->archives = $unread;

            return;
        }

        $found = [];
        try {
            foreach ($nodes as $node) {
                foreach ($client->nodes()->backups($node, $job->storage) as $volume) {
                    if ($volume->vmid !== null && $volume->createdAt !== null && $volume->createdAt >= $run - 60
                        // A backup taken later by hand does not stand in for the run's own.
                        && $volume->createdAt <= $run + $seconds + 60) {
                        $found[$volume->vmid] = true;
                    }
                }
            }
        } catch (ProxmoxException) {
            $job->archives = $unread;

            return;
        }

        $job->archives = [
            'run' => $run, 'guests' => $guests, 'expected' => count($guests),
            'missing' => array_values(array_filter($guests, fn (int $vmid): bool => ! isset($found[$vmid]))),
            'checked_at' => now()->getTimestamp(),
        ];
    }

    /**
     * @param  array<string, Node>  $nodes
     * @param  list<string>  $online
     * @param  array<int, string>  $places
     */
    private function replications(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online, array $places): void
    {
        $known = BackupJob::query()->where('cluster_id', $cluster->id)->where('kind', BackupJob::REPLICATION)->get()->toBase()->keyBy('external_id');
        $seen = [];
        $read = [];
        $error = null;

        foreach ($online as $name) {
            $node = $nodes[$name] ?? null;
            if ($node === null) {
                continue;
            }
            try {
                $replications = $client->nodes()->replications($name);
            } catch (ProxmoxException $e) {
                $error = $e;

                continue;
            }
            $read[] = $node->id;
            foreach ($replications as $replication) {
                if (isset($places[$replication->vmid])) {
                    $seen[] = $replication->id;
                    $this->judgeReplication($known->get($replication->id) ?? (new BackupJob)->forceFill([
                        'cluster_id' => $cluster->id, 'kind' => BackupJob::REPLICATION, 'external_id' => $replication->id,
                    ]), $node, $replication);
                }
            }
        }

        $this->forget($known->except($seen)->filter(fn (BackupJob $job): bool => $job->node_id === null || in_array($job->node_id, $read, true)));

        if ($error !== null) {
            throw $error;
        }
    }

    private function judgeReplication(BackupJob $job, Node $node, ReplicationStatus $status): void
    {
        $time = fn (?int $unix): ?Carbon => $unix === null ? null : Carbon::createFromTimestamp($unix);
        $failed = $status->failures > 0;
        $next = $status->enabled ? $time($status->nextSync) : null;

        $job->forceFill([
            'node_id' => $node->id, 'name' => $status->comment, 'schedule' => $status->schedule, 'enabled' => $status->enabled,
            'target' => $status->target, 'guests' => [$status->vmid], 'next_run_at' => $next, 'due_at' => $next,
            'is_running' => $status->running,
            'is_overdue' => $next !== null && ! $status->running && $next->copy()->addSeconds(self::OVERDUE_AFTER)->isPast(),
            'last_attempt_at' => $time($status->lastTry), 'last_success_at' => $time($status->lastSync),
            'last_failure_at' => $failed ? $time($status->lastTry) : $job->last_failure_at,
            'last_duration' => $status->duration, 'last_error' => $failed && $status->error !== null ? mb_substr(trim($status->error), 0, 1000) : null,
            'checked_at' => now(),
        ]);

        $problems = [];
        if ($status->enabled && $failed) {
            $problems[] = [
                // Proxmox tries again after 5, 10 and 15 minutes, then every 30.
                'severity' => $status->failures >= 3 ? 'critical' : 'warning',
                'message' => 'The last :count attempts failed.', 'replace' => ['count' => $status->failures],
            ];
        }
        if ($job->is_overdue) {
            $problems[] = ['severity' => 'warning', 'message' => 'It did not run when it was due.', 'replace' => []];
        }

        // One outage is one incident, however often Proxmox tries again.
        $this->judge($job, $problems, $status->enabled && $status->lastTry !== null, false);
    }

    /**
     * @param  list<array{severity: string, message: string, replace: array<string, string|int>}>  $problems
     * @param  bool  $ran  whether anything is known about it yet
     * @param  bool  $news  whether it failed again since the last look
     */
    private function judge(BackupJob $job, array $problems, bool $ran, bool $news): void
    {
        $before = $job->exists ? $job->health : StorageHealth::Unknown;
        $health = StorageHealth::worst(array_map(fn (array $problem): StorageHealth => StorageHealth::from($problem['severity']), $problems), $ran ? StorageHealth::Ok : StorageHealth::Unknown);
        $job->forceFill(['health' => $health, 'health_problems' => $problems === [] ? null : $problems])->save();

        if ($health->isWorseThan($before) || ($news && $health === StorageHealth::Critical)) {
            $this->notifier->backupJobUnhealthy($job);
        } elseif ($health->rank() === 0 && $before->rank() > 0) {
            $this->notifier->recovered(NotificationEvent::BackupJobUnhealthy, self::key($job));
        }
    }

    public static function key(BackupJob $job): string
    {
        return "backup-job:{$job->id}";
    }

    /** @param  Collection<string, BackupJob>  $jobs  that Proxmox no longer has */
    private function forget(Collection $jobs): void
    {
        foreach ($jobs as $job) {
            $job->delete();
            $this->notifier->recovered(NotificationEvent::BackupJobUnhealthy, self::key($job));
        }
    }
}
