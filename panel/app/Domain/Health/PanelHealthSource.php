<?php

declare(strict_types=1);

namespace App\Domain\Health;

use App\Domain\Errors\WorkerActivity;
use App\Domain\Extensions\DevicePages;
use App\Domain\Installation\Requirements;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Models\ExtensionDevice;
use App\Support\Broadcasting\ReverbFallback;
use App\Support\Time\InternetClock;
use App\Support\Time\InternetTime;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Number;
use PDOException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RedisException;
use Throwable;

class PanelHealthSource implements HealthSource
{
    /** @var array<string, true> The services other checks need that did not answer. */
    private array $silent = [];

    /** @return list<HealthCheck> */
    public function checks(): array
    {
        $checks = [];
        $this->silent = [];
        foreach ([
            'database' => fn () => $this->database(),
            'database_size' => fn () => $this->databaseSize(),
            'redis' => fn () => $this->redis(),
            'cache' => fn () => $this->cache(),
            'queue' => fn () => $this->queue(),
            'queue_age' => fn () => $this->queueAge(),
            'failed_jobs' => fn () => $this->failedJobs(),
            'worker' => fn () => $this->heartbeat('worker'),
            'scheduler' => fn () => $this->heartbeat('scheduler'),
            'devices' => fn () => $this->devices(),
            'clock' => fn () => $this->clock(),
            'reverb' => fn () => $this->reverb(),
            'console' => fn () => $this->console(),
            'storage_disk' => fn () => $this->disk('storage_disk', storage_path()),
            'backup_disk' => fn () => $this->disk('backup_disk', PanelBackupStore::directory()),
            'php' => fn () => $this->php(),
            'logs_size' => fn () => $this->directorySize('logs_size', storage_path('logs')),
            'storage_size' => fn () => $this->directorySize('storage_size', storage_path()),
        ] as $key => $collect) {
            array_push($checks, ...$this->collect($key, $collect));
        }
        array_push($checks, ...app(AgentHealthSource::class)->checks());

        return $checks;
    }

    /** @param Closure(): list<HealthCheck> $collect
     * @return list<HealthCheck>
     */
    private function collect(string $key, Closure $collect): array
    {
        try {
            return $collect();
        } catch (Throwable $e) {
            // One service that is down is one problem, not one for each check that needs it.
            if ($key !== 'redis' && isset($this->silent['redis']) && $e instanceof RedisException) {
                return [$this->result($key, 'unknown', 'Not checked: Redis does not answer.', 'Start Redis first. This check follows by itself.')];
            }

            if ($key !== 'database' && isset($this->silent['database']) && $e instanceof PDOException) {
                return [$this->result($key, 'unknown', 'Not checked: the database does not answer.', 'Start the database first. This check follows by itself.')];
            }

            // Exceptions may contain connection credentials, SQL or full paths: only their kind is shown.
            $reason = [new HealthDetail('Reason', class_basename($e))];

            if (in_array($key, ['database', 'redis'], true)) {
                $this->silent[$key] = true;

                return [$key === 'redis'
                    ? $this->result('redis', 'critical', 'Redis does not answer.', 'Start or restart redis-server (native) or the redis container (Compose), and check the REDIS_* settings.', details: $reason)
                    : $this->result('database', 'critical', 'The database does not answer.', 'Start or restart MariaDB (native) or the mariadb container (Compose), and check the DB_* settings.', details: $reason)];
            }

            return [$this->result($key, in_array($key, ['cache', 'queue'], true) ? 'critical' : 'unknown', 'Health observation unavailable.', 'Check this component configuration and the installation guide.', details: $reason)];
        }
    }

    /**
     * @param  array<string, string|int|float>  $parameters
     * @param  list<HealthDetail>  $details
     */
    private function result(string $key, string $status, string $message, string $hint = 'No action required.', array $parameters = [], ?string $observed = null, ?string $guide = null, array $details = []): HealthCheck
    {
        return new HealthCheck($key, $status, $message, $hint, $parameters, $observed ?? now()->toIso8601String(), $guide, $details);
    }

    /**
     * Facts that are nice to know: a check never fails because of them.
     *
     * @param  Closure(): list<HealthDetail>  $collect
     * @return list<HealthDetail>
     */
    private function details(Closure $collect): array
    {
        try {
            return $collect();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<HealthCheck> */
    public function devices(): array
    {
        $devices = ExtensionDevice::query()->inScope()->monitored()
            ->with(['extension:id,current_version_id', 'extension.currentVersion:id,manifest'])
            ->get(['extension_id', 'next_read_at', 'claimed_until']);
        if ($devices->isEmpty()) {
            return [$this->result('devices', 'unknown', 'No devices are being monitored.')];
        }

        $intervals = [];
        $overdue = 0;
        $now = now()->startOfSecond();
        foreach ($devices as $device) {
            $interval = $intervals[$device->extension_id] ??= DevicePages::manifest($device->extension)->intervalSeconds ?? 3600;
            if ($device->claimed_until?->isFuture() !== true && ($device->next_read_at === null || $device->next_read_at->lt($now->copy()->subSeconds(3 * $interval)))) {
                $overdue++;
            }
        }

        return [$overdue === 0
            ? $this->result('devices', 'ok', 'Device readings are on schedule.')
            : $this->result('devices', 'warning', 'Devices overdue by more than three reading intervals: :count',
                'Check that the scheduler runs extensions:collect every minute.', ['count' => $overdue])];
    }

    private static function milliseconds(float $since): string
    {
        return number_format((hrtime(true) - $since) / 1e6, 1).' ms';
    }

    /** @return list<HealthCheck> */
    public function database(): array
    {
        $version = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $details = $this->details(function (): array {
            $start = hrtime(true);
            DB::connection()->select('select 1');

            return [
                new HealthDetail('Answer time', self::milliseconds($start)),
                new HealthDetail('Driver', DB::connection()->getDriverName()),
            ];
        });

        return [$this->result('database', 'ok', 'Database reachable; server version :version.', parameters: ['version' => (string) $version], details: $details)];
    }

    /** @return list<HealthCheck> */
    public function databaseSize(): array
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = DB::connection()->getDatabaseName();
            if ($file === ':memory:') {
                return [$this->result('database_size', 'disabled', 'SQLite is in memory; no database file.')];
            }
            $size = filesize($file);
            if ($size === false) {
                throw new \RuntimeException;
            }

            return [$this->result('database_size', 'ok', 'Database file size: :size.', parameters: ['size' => Number::fileSize($size, 1)])];
        }
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [$this->result('database_size', 'unknown', 'Database sizing is unavailable for this driver.')];
        }
        $rows = DB::select('SELECT TABLE_NAME AS name, COALESCE(DATA_LENGTH, 0) AS data_bytes, COALESCE(INDEX_LENGTH, 0) AS index_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) DESC', [DB::connection()->getDatabaseName()]);
        $data = 0;
        $indexes = 0;
        $tables = [];
        foreach ($rows as $i => $row) {
            $data += (int) $row->data_bytes;
            $indexes += (int) $row->index_bytes;
            if ($i < 10) {
                $tables[] = new HealthDetail((string) $row->name, Number::fileSize((int) $row->data_bytes + (int) $row->index_bytes, 1));
            }
        }

        return [$this->result('database_size', 'ok', 'Database size: :total (:data of data, :indexes of indexes). The largest tables are listed.', parameters: ['total' => Number::fileSize($data + $indexes, 1), 'data' => Number::fileSize($data, 1), 'indexes' => Number::fileSize($indexes, 1)], details: $tables)];
    }

    /** @return list<HealthCheck> */
    public function cache(): array
    {
        // A round trip, without altering application data.
        $key = 'health:probe:'.bin2hex(random_bytes(8));
        Cache::put($key, 1, 10);
        // Redis gives numbers back as strings.
        $ok = (int) Cache::get($key) === 1;
        Cache::forget($key);

        return [$this->result('cache', $ok ? 'ok' : 'critical', $ok ? 'Cache round trip succeeded.' : 'Cache round trip failed.', 'Check cache connectivity and configuration.')];
    }

    /** @return list<HealthCheck> */
    public function redis(): array
    {
        $connections = [];
        foreach ([['cache.stores.'.config()->string('cache.default'), 'connection'], ['queue.connections.'.config()->string('queue.default'), 'connection']] as [$path, $field]) {
            if (config($path.'.driver') === 'redis') {
                $connections[] = config($path.'.'.$field) ?: 'default';
            }
        }
        if (config('session.driver') === 'redis') {
            $connections[] = config('session.connection') ?: 'default';
        }
        if (config('app.maintenance.driver') === 'cache') {
            $store = config('app.maintenance.store') ?: config('cache.default');
            if (config('cache.stores.'.$store.'.driver') === 'redis') {
                $connections[] = config('cache.stores.'.$store.'.connection') ?: 'default';
            }
        }
        if ($connections === []) {
            return [$this->result('redis', 'disabled', 'Redis is not used by cache, queue or sessions.')];
        }
        $start = hrtime(true);
        foreach (array_unique($connections) as $connection) {
            if (Redis::connection($connection)->ping() === false) {
                throw new \RuntimeException;
            }
        }

        return [$this->result('redis', 'ok', 'Configured Redis connections are reachable.', details: [
            new HealthDetail('Answer time', self::milliseconds($start)),
            new HealthDetail('Connections', implode(', ', array_unique($connections))),
        ])];
    }

    /** @return list<HealthCheck> */
    public function queue(): array
    {
        $driver = config('queue.connections.'.config()->string('queue.default').'.driver');
        if (in_array($driver, ['sync', 'null'], true)) {
            return [$this->result('queue', 'critical', 'An asynchronous queue is not configured.', 'Configure Redis queues and start a queue worker.')];
        }
        $size = Queue::connection()->size();
        $details = $this->details(fn (): array => [
            new HealthDetail('Waiting', (string) Queue::connection()->pendingSize()),
            new HealthDetail('Planned for later', (string) Queue::connection()->delayedSize()),
            new HealthDetail('Running', (string) Queue::connection()->reservedSize()),
        ]);

        return [$this->result('queue', 'ok', 'Queue reachable; backlog: :count jobs.', parameters: ['count' => $size], details: $details)];
    }

    /** @return list<HealthCheck> */
    public function queueAge(): array
    {
        $path = 'queue.connections.'.config()->string('queue.default');
        $oldest = null;
        if (config($path.'.driver') === 'database') {
            $oldest = DB::connection(config($path.'.connection'))->table(config()->string($path.'.table'))->where('queue', config($path.'.queue'))->whereNull('reserved_at')->min('created_at');
        } elseif (config($path.'.driver') === 'redis') {
            $payload = Redis::connection(config($path.'.connection') ?: 'default')->lindex('queues:'.config()->string($path.'.queue'), 0);
            $decoded = is_string($payload) ? json_decode($payload, true) : null;
            $oldest = is_array($decoded) ? ($decoded['createdAt'] ?? null) : null;
            // An empty queue is null or, with phpredis, false.
            if (is_string($payload) && ! is_numeric($oldest)) {
                return [$this->result('queue_age', 'unknown', 'Oldest pending job age is unavailable.')];
            }
        } else {
            return [$this->result('queue_age', 'unknown', 'Oldest pending job age is unavailable.')];
        }

        return [$this->result('queue_age', 'ok', 'Oldest pending job: :seconds seconds; zero when empty.', parameters: ['seconds' => is_numeric($oldest) ? max(0, (int) now()->timestamp - (int) $oldest) : 0])];
    }

    /** @return list<HealthCheck> */
    public function failedJobs(): array
    {
        if (FailedJobs::table() === null) {
            return [$this->result('failed_jobs', 'unknown', 'Failed job count is unavailable.')];
        }
        $count = FailedJobs::table()->count();
        $details = $count === 0 ? [] : $this->details(fn (): array => $this->failures(FailedJobs::table()?->latest('id')->limit(FailedJobs::LIMIT)->get(['payload', 'failed_at'])->all() ?? []));

        return [$this->result('failed_jobs', $count > 0 ? 'warning' : 'ok', 'Failed jobs: :count.', 'The panel does not run these again. Their tasks, deliveries and backups show how they ended and can be retried there. Remove an entry once its cause is solved.', ['count' => $count], details: $details)];
    }

    /**
     * Which of the latest jobs failed how often, by the name of their class only.
     *
     * @param  array<array-key, object>  $jobs
     * @return list<HealthDetail>
     */
    private function failures(array $jobs): array
    {
        $names = array_count_values(array_map(FailedJobs::name(...), $jobs));
        arsort($names);
        $details = [new HealthDetail('Last failure', Carbon::parse((string) ($jobs[0]->failed_at ?? ''))->toIso8601String(), date: true)];

        foreach (array_slice($names, 0, 5, true) as $name => $times) {
            $details[] = new HealthDetail((string) $name, '×'.$times);
        }

        return $details;
    }

    /** @return list<HealthCheck> */
    public function heartbeat(string $component): array
    {
        if ($component === 'worker' && in_array(config('queue.connections.'.config()->string('queue.default').'.driver'), ['sync', 'null'], true)) {
            return [new HealthCheck($component, 'critical', 'Worker heartbeat requires an asynchronous queue.', 'Configure Redis queues and start a queue worker.')];
        }
        $stamp = Heartbeats::last($component);
        $fresh = Heartbeats::fresh($component);
        $observed = $stamp !== null ? Carbon::createFromTimestamp($stamp)->toIso8601String() : null;

        if ($component === 'worker' && ! $fresh && ! Heartbeats::workerIsJudged()) {
            return [Heartbeats::fresh('scheduler')
                ? new HealthCheck($component, 'unknown', 'Not checked yet: the scheduler has just started again.', 'Look again in three minutes.', observed_at: $observed)
                : new HealthCheck($component, 'unknown', 'Not checked: the scheduler, which asks the worker for its heartbeat, is not running.', 'Start the scheduler first. This check follows by itself.', observed_at: $observed)];
        }

        // Its heartbeat waits in the queue behind the job it is working on: restarting it would end that job.
        if ($component === 'worker' && ! $fresh && WorkerActivity::busy()) {
            return [new HealthCheck($component, 'unknown', 'Not checked: the worker is busy with a long job, and its heartbeat waits behind it.', 'Let the job finish. Start proxmotion-worker (native) or the worker container (Compose) only if it is not running. After 31 minutes, longer than any job may take, this check fails.', observed_at: $observed)];
        }

        return [new HealthCheck($component, $fresh ? 'ok' : 'critical', $fresh ? 'Heartbeat received within three minutes.' : 'Heartbeat missing or older than three minutes.', $component === 'worker' ? 'Start or restart proxmotion-worker (native) or the worker container (Compose).' : 'Start or restart proxmotion-scheduler (native) or the scheduler container (Compose).', observed_at: $observed)];
    }

    /**
     * This server's clock against internet time (docs/adr/0077).
     *
     * @return list<HealthCheck>
     */
    public function clock(): array
    {
        if (! InternetTime::enabled()) {
            return [$this->result('clock', 'disabled', 'Internet time is switched off; the panel trusts this server\'s clock.', 'Set PROXMOTION_INTERNET_TIME=true to compare it with internet time.')];
        }

        $note = InternetClock::note();

        if ($note === null) {
            return [$this->result('clock', 'unknown', 'This server\'s clock could not be compared with internet time.', 'Allow HTTPS requests to the time sources, or set PROXMOTION_TIME_SOURCES to servers this panel reaches.')];
        }

        $observed = Carbon::now()->subSeconds((int) InternetClock::age())->toIso8601String();

        if (abs($note['offset_ms']) < InternetClock::TOLERANCE_MS) {
            return [$this->result('clock', 'ok', 'This server\'s clock agrees with internet time (:source).', parameters: ['source' => $note['source']], observed: $observed)];
        }

        return [$this->result(
            'clock',
            'warning',
            $note['offset_ms'] < 0
                ? 'This server\'s clock is :seconds seconds ahead of internet time (:source). The panel corrects its own time.'
                : 'This server\'s clock is :seconds seconds behind internet time (:source). The panel corrects its own time.',
            'Turn on time synchronization on the host: "timedatectl set-ntp true" on Linux, "w32tm /resync" with the Windows Time service running on Windows. Containers take their time from the host.',
            ['seconds' => round(abs($note['offset_ms']) / 1000, 1), 'source' => $note['source']],
            $observed,
        )];
    }

    /** @return list<HealthCheck> */
    public function reverb(): array
    {
        if (ReverbFallback::missing(config()) !== []) {
            return [$this->result('reverb', 'unknown', 'Reverb settings are incomplete.', 'Configure Reverb credentials and check the Reverb service.')];
        }
        if (config('broadcasting.default') !== 'reverb') {
            return [$this->result('reverb', 'disabled', 'Reverb broadcasting is disabled.')];
        }
        $ready = filled(config('broadcasting.connections.reverb.key')) && filled(config('broadcasting.connections.reverb.secret')) && filled(config('broadcasting.connections.reverb.app_id'));

        return [$this->result('reverb', $ready ? 'ok' : 'unknown', $ready ? 'Reverb settings are present; service readiness is not observed.' : 'Reverb settings are incomplete.', 'Configure Reverb credentials and check the Reverb service.')];
    }

    /** @return list<HealthCheck> */
    public function console(): array
    {
        $secret = filled(config('proxmotion.console.proxy_secret'));
        $origins = filled(config('proxmotion.console.allowed_origins'));

        return [$this->result('console', ! $secret || (! $origins && app()->isProduction()) ? 'critical' : 'unknown', ! $origins && app()->isProduction() ? 'ALLOWED_ORIGINS must be set in production.' : ($secret ? 'Console proxy settings are present in PHP; proxy readiness is not observed.' : 'Console proxy secret is missing.'), 'Configure matching CONSOLE_PROXY_SECRET settings in the panel and proxy. Set the panel HTTPS origin in CONSOLE_PROXY_ALLOWED_ORIGINS (or APP_URL) and restart the proxy. For a stuck native upgrade, rerun the target release installer as described in the guide. The proxy may have a separate environment that PHP cannot inspect.', guide: 'docs/guides/native-install.md#console-proxy-fails-after-an-upgrade')];
    }

    /** @return list<HealthCheck> */
    public function disk(string $key, string $directory): array
    {
        // A backup directory need not exist until the first backup.
        while (! is_dir($directory) && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }
        [$free, $total] = $this->diskSpace($directory);
        if ($free === false || $total === false || $total <= 0) {
            throw new \RuntimeException;
        }
        $percent = $free / $total * 100;

        return [$this->result($key, $percent < 5 ? 'critical' : ($percent < 15 ? 'warning' : 'ok'), 'Free: :free of :total (:percent%).', 'Free disk space or expand this volume. These volumes may share the same filesystem.', ['free' => Number::fileSize($free, 1), 'total' => Number::fileSize($total, 1), 'percent' => round($percent, 1)])];
    }

    /** @return array{float|false, float|false} */
    public function diskSpace(string $directory): array
    {
        return [@disk_free_space($directory), @disk_total_space($directory)];
    }

    /** @return list<HealthCheck> */
    public function php(): array
    {
        $requirements = app(Requirements::class)->php();
        $missing = array_values(array_map(fn ($requirement): string => $requirement->label, array_filter($requirements, fn ($requirement): bool => $requirement->required && ! $requirement->passed)));
        $ok = ! Requirements::missing($requirements);

        return [$this->result('php', $ok ? 'ok' : 'critical', 'PHP :version; memory limit :limit; missing extensions: :missing.', 'Use a supported PHP version and install the required extensions. Worker PHP settings may differ.', ['version' => PHP_VERSION, 'limit' => (string) ini_get('memory_limit'), 'missing' => $missing === [] ? '-' : implode(', ', $missing)], details: [
            new HealthDetail('Largest upload', (string) ini_get('upload_max_filesize')),
            new HealthDetail('Largest request', (string) ini_get('post_max_size')),
            new HealthDetail('Longest request', (string) ini_get('max_execution_time').' s'),
            new HealthDetail('OPcache', extension_loaded('Zend OPcache') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL) ? __('On') : __('Off')),
        ])];
    }

    /** @return list<HealthCheck> */
    public function directorySize(string $key, string $directory, int $files = 10000): array
    {
        // Bound traversal and cache it, also a count that was cut short, so polling cannot exhaust a large host.
        $observation = Cache::remember('health:directory:'.$key, 300, function () use ($directory, $files): array {
            $bytes = 0;
            $count = 0;
            $whole = true;
            $start = microtime(true);
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (++$count > $files || microtime(true) - $start > 1) {
                    $whole = false;
                    break;
                }
                if (! $file->isLink() && $file->isFile()) {
                    $bytes += $file->getSize();
                }
            }

            return ['bytes' => $bytes, 'whole' => $whole, 'at' => now()->toIso8601String()];
        });
        $message = $observation['whole'] ? 'Directory size: :size.' : 'Directory size: more than :size; counting all of it would take too long.';

        return [$this->result($key, 'ok', $message, 'Review retention before removing old logs or stored data.', ['size' => Number::fileSize($observation['bytes'], 1)], $observation['at'])];
    }
}
