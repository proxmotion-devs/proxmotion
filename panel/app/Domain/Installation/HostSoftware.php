<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Models\Cluster;
use App\Models\OsTemplate;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * The versions of the software around the panel, as far as it can see them
 * without scanning anything (docs/adr/0095 §1): what PHP, the database,
 * Redis and nginx say about themselves. Unknown stays unknown.
 *
 * @phpstan-type Software array{product: string, version: string|null, packaged: bool}
 */
class HostSoftware
{
    /** What is shown, and its name in OSV's Bitnami list and on endoflife.date. */
    public const array PRODUCTS = [
        'php' => ['name' => 'PHP', 'osv' => 'php', 'lifecycle' => 'php', 'guidance' => 'https://www.php.net/supported-versions.php'],
        'mariadb' => ['name' => 'MariaDB', 'osv' => 'mariadb', 'lifecycle' => 'mariadb', 'guidance' => 'https://mariadb.com/kb/en/security/'],
        'mysql' => ['name' => 'MySQL', 'osv' => 'mysql', 'lifecycle' => 'mysql', 'guidance' => 'https://www.oracle.com/security-alerts/'],
        'redis' => ['name' => 'Redis', 'osv' => 'redis', 'lifecycle' => 'redis', 'guidance' => 'https://github.com/redis/redis/security/advisories'],
        'nginx' => ['name' => 'nginx', 'osv' => 'nginx', 'lifecycle' => 'nginx', 'guidance' => 'https://nginx.org/en/security_advisories.html'],
        'nodejs' => ['name' => 'Node.js', 'osv' => 'node', 'lifecycle' => 'nodejs', 'guidance' => 'https://nodejs.org/en/blog/vulnerability'],
        'docker' => ['name' => 'Docker', 'osv' => null, 'lifecycle' => 'docker-engine', 'guidance' => 'https://docs.docker.com/security/security-announcements/'],
        'debian' => ['name' => 'Debian', 'osv' => null, 'lifecycle' => 'debian', 'guidance' => 'https://www.debian.org/security/'],
        'ubuntu' => ['name' => 'Ubuntu', 'osv' => null, 'lifecycle' => 'ubuntu', 'guidance' => 'https://ubuntu.com/security/notices'],
        'proxmox-ve' => ['name' => 'Proxmox VE', 'osv' => null, 'lifecycle' => 'proxmox-ve', 'guidance' => 'https://pve.proxmox.com/wiki/Roadmap'],
    ];

    /** Operating systems of OS templates endoflife.date knows, by the system's slug. */
    private const array GUESTS = [
        'debian' => 'debian', 'ubuntu' => 'ubuntu', 'almalinux' => 'almalinux', 'rocky' => 'rocky-linux', 'fedora' => 'fedora',
        'centos' => 'centos-stream', 'opensuse-leap' => 'opensuse', 'freebsd' => 'freebsd',
    ];

    public function __construct(private readonly AgentClient $agent) {}

    /** @return list<Software> */
    public function installed(): array
    {
        $container = PanelUpdates::inContainer();
        $database = self::attempt(fn (): string => (string) (DB::selectOne('select version() as version')->version ?? ''));
        $rows = [
            ['php', PHP_VERSION, ! $container],
            [$database !== null && ! str_contains($database, 'MariaDB') ? 'mysql' : 'mariadb', $database, $database === null || preg_match('/\+deb|ubuntu0/', $database) === 1],
            ['redis', self::attempt(self::redis(...)), ! $container],
            ['nginx', Cache::get('host-software:nginx'), ! $container],
            ['nodejs', self::attempt(fn (): string => Process::timeout(3)->run(['node', '--version'])->throw()->output()) ?? Cache::get('host-software:nodejs'), false],
        ];

        if ($container) {
            $rows[] = ['docker', self::attempt(fn (): string => (string) ($this->agent->present() ? ($this->agent->request('health.read')['docker'] ?? '') : '')), true];
        }

        // In a container this is the image's system: the host's own is not visible.
        $system = self::attempt(fn (): array => parse_ini_string((string) file_get_contents('/etc/os-release'), false, INI_SCANNER_RAW) ?: []) ?? [];

        if (in_array($system['ID'] ?? null, ['debian', 'ubuntu'], true)) {
            $rows[] = [$system['ID'], trim((string) ($system['VERSION_ID'] ?? ''), '"'), true];
        }

        foreach (Cluster::query()->whereNotNull('pve_version')->distinct()->orderBy('pve_version')->pluck('pve_version') as $version) {
            $rows[] = ['proxmox-ve', $version, true];
        }

        return array_map(fn (array $row): array => ['product' => $row[0], 'version' => self::version($row[1]), 'packaged' => $row[2]], $rows);
    }

    /**
     * The operating systems administrators offer, for their support periods.
     *
     * @return list<array{name: string, lifecycle: string, version: string}>
     */
    public function offered(): array
    {
        $rows = [];

        foreach (OsTemplate::query()->where('is_active', true)->with('osVersion.operatingSystem')->get() as $template) {
            $system = $template->osVersion?->operatingSystem;

            if ($system === null) {
                continue;
            }

            $name = "{$system->name} {$template->version}";
            // "Windows" with "Server 2022", or "Windows Server" with "2022"; the desktop editions have a date per edition.
            $lifecycle = stripos($name, 'windows server') === 0 ? 'windows-server' : (self::GUESTS[$system->slug] ?? null);

            if ($lifecycle !== null && preg_match('/\d+(?:\.\d+)*/', $template->version, $version) === 1) {
                $rows["{$lifecycle} {$version[0]}"] = ['name' => $name, 'lifecycle' => $lifecycle, 'version' => $version[0]];
            }
        }

        return array_values($rows);
    }

    /** nginx names itself with every request it hands to PHP; only then is its version known. */
    public static function seen(Request $request): void
    {
        $server = $request->server('SERVER_SOFTWARE');

        if (is_string($server) && preg_match('~\Anginx/(\d+(?:\.\d+){1,3})\z~', $server, $version) === 1 && Cache::get('host-software:nginx') !== $version[1]) {
            Cache::put('host-software:nginx', $version[1], now()->addDays(60));
        }
    }

    /** The console proxy names the Node.js it runs on when it redeems a ticket. */
    public static function proxySeen(Request $request): void
    {
        $version = self::version($request->header('X-Node-Version'));

        if ($version !== null) {
            Cache::put('host-software:nodejs', $version, now()->addDays(60));
        }
    }

    private static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\d{1,5}(?:\.\d{1,8}){0,3}/', Str::limit($value, 200), $version) === 1 ? $version[0] : null;
    }

    private static function redis(): string
    {
        $found = '';
        $info = Redis::connection()->command('info');
        array_walk_recursive($info, function (mixed $value, string|int $key) use (&$found): void {
            $found = $key === 'redis_version' ? (string) $value : $found;
        });

        return $found;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private static function attempt(Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }
}
