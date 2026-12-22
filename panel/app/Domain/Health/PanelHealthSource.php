<?php

declare(strict_types=1);

namespace App\Domain\Health;

use App\Domain\Installation\Requirements;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Support\Broadcasting\ReverbFallback;
use App\Support\Time\InternetClock;
use App\Support\Time\InternetTime;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

class PanelHealthSource implements HealthSource
{
    /** @return list<HealthCheck> */
    public function checks(): array
    {
        $checks = [];
        foreach ([
            'database' => fn () => $this->database(),
            'database_size' => fn () => $this->databaseSize(),
            'cache' => fn () => $this->cache(),
            'redis' => fn () => $this->redis(),
            'queue' => fn () => $this->queue(),
            'queue_age' => fn () => $this->queueAge(),
            'failed_jobs' => fn () => $this->failedJobs(),
            'worker' => fn () => $this->heartbeat('worker'),
            'scheduler' => fn () => $this->heartbeat('scheduler'),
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
        } catch (Throwable) {
            // Exceptions may contain connection credentials, SQL or full paths.
            return [$this->result($key, in_array($key, ['database', 'cache', 'redis', 'queue'], true) ? 'critical' : 'unknown', 'Health observation unavailable.', 'Check this component configuration and the installation guide.')];
        }
    }

    /** @param array<string, string|int|float> $parameters */
    private function result(string $key, string $status, string $message, string $hint = 'No action required.', array $parameters = [], ?string $observed = null, ?string $guide = null): HealthCheck
    {
        return new HealthCheck($key, $status, $message, $hint, $parameters, $observed ?? now()->toIso8601String(), $guide);
    }

    /** @return list<HealthCheck> */
    public function database(): array
    {
        $version = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

        return [$this->result('database', 'ok', 'Database reachable; server version :version.', parameters: ['version' => (string) $version])];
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

            return [$this->result('database_size', 'ok', 'Database file size: :bytes bytes.', parameters: ['bytes' => $size])];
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
                $tables[] = $this->result('table_'.$i, 'ok', 'Table :table: :data bytes of data, :indexes bytes of indexes.', parameters: ['table' => (string) $row->name, 'data' => (int) $row->data_bytes, 'indexes' => (int) $row->index_bytes]);
            }
        }

        return [$this->result('database_size', 'ok', 'Database totals: :data bytes of data, :indexes bytes of indexes.', parameters: ['data' => $data, 'indexes' => $indexes]), ...$tables];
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
        foreach (array_unique($connections) as $connection) {
            if (Redis::connection($connection)->ping() === false) {
                throw new \RuntimeException;
            }
        }

        return [$this->result('redis', 'ok', 'Configured Redis connections are reachable.')];
    }

    /** @return list<HealthCheck> */
    public function queue(): array
    {
        $driver = config('queue.connections.'.config()->string('queue.default').'.driver');
        if (in_array($driver, ['sync', 'null'], true)) {
            return [$this->result('queue', 'critical', 'An asynchronous queue is not configured.', 'Configure Redis queues and start a queue worker.')];
        }
        $size = Queue::connection()->size();

        return [$this->result('queue', 'ok', 'Queue reachable; backlog: :count jobs.', parameters: ['count' => $size])];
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
        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return [$this->result('failed_jobs', 'unknown', 'Failed job count is unavailable.')];
        }
        $count = DB::connection(config('queue.failed.database'))->table(config()->string('queue.failed.table'))->count();

        return [$this->result('failed_jobs', $count > 0 ? 'warning' : 'ok', 'Failed jobs: :count.', 'Inspect failed jobs and their causes before retrying.', ['count' => $count])];
    }

    /** @return list<HealthCheck> */
    public function heartbeat(string $component): array
    {
        if ($component === 'worker' && in_array(config('queue.connections.'.config()->string('queue.default').'.driver'), ['sync', 'null'], true)) {
            return [new HealthCheck($component, 'critical', 'Worker heartbeat requires an asynchronous queue.', 'Configure Redis queues and start a queue worker.')];
        }
        $stamp = Cache::get('health:'.$component);
        // Redis gives numbers back as strings.
        $stamp = is_numeric($stamp) ? (int) $stamp : null;
        // A clock set right since then may put the last heartbeat a little into the future.
        $fresh = $stamp !== null && abs((int) now()->timestamp - $stamp) <= 180;

        return [new HealthCheck($component, $fresh ? 'ok' : 'critical', $fresh ? 'Heartbeat received within three minutes.' : 'Heartbeat missing or older than three minutes.', $component === 'worker' ? 'Start or restart proxmotion-worker (native) or the worker container (Compose).' : 'Start or restart proxmotion-scheduler (native) or the scheduler container (Compose).', observed_at: $stamp !== null ? Carbon::createFromTimestamp($stamp)->toIso8601String() : null)];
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

        return [$this->result($key, $percent < 5 ? 'critical' : ($percent < 15 ? 'warning' : 'ok'), 'Disk free: :free of :total bytes (:percent%).', 'Free disk space or expand this volume. These volumes may share the same filesystem.', ['free' => $free, 'total' => $total, 'percent' => round($percent, 1)])];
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

        return [$this->result('php', $ok ? 'ok' : 'critical', 'PHP :version; memory limit :limit; missing extensions: :missing.', 'Use a supported PHP version and install the required extensions. Worker PHP settings may differ.', ['version' => PHP_VERSION, 'limit' => (string) ini_get('memory_limit'), 'missing' => $missing === [] ? '-' : implode(', ', $missing)])];
    }

    /** @return list<HealthCheck> */
    public function directorySize(string $key, string $directory): array
    {
        // Bound traversal and cache it so polling cannot exhaust a large host.
        $observation = Cache::remember('health:size:'.$key, 300, function () use ($directory): array {
            $bytes = 0;
            $count = 0;
            $start = microtime(true);
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (++$count > 10000 || microtime(true) - $start > 1) {
                    throw new \RuntimeException;
                }
                if (! $file->isLink() && $file->isFile()) {
                    $bytes += $file->getSize();
                }
            }

            return ['bytes' => $bytes, 'at' => now()->toIso8601String()];
        });

        return [$this->result($key, 'ok', 'Directory size: :bytes bytes.', 'Review retention before removing old logs or stored data.', ['bytes' => $observation['bytes']], $observation['at'])];
    }
}
