<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Published advisories and support periods of the software around the panel
 * (docs/adr/0095). It compares version numbers with public lists and points
 * to the vendors' guidance: nothing is scanned, tried or upgraded.
 *
 * @phpstan-import-type Software from HostSoftware
 *
 * @phpstan-type Cycle array{cycle: string, latest: string|null, ends: string|null, supported: bool, behind: bool}
 */
final class HostAdvisories
{
    private const string FILE = 'host-advisories.json';

    /** Runs with a time budget of their own: a check of many advisories goes on with those already kept. */
    private const int RUNS = 3;

    public function __construct(private HostSoftware $software) {}

    public function check(): bool
    {
        if (! PanelSettings::get('component_checks')) {
            return true;
        }

        return Cache::lock('panel:advisories:check', 180)->get(function (): bool {
            $state = $this->state();

            for ($run = 1; ; $run++) {
                try {
                    $found = $this->look(app(ComponentFeed::class));

                    break;
                } catch (Throwable) {
                    // Transport errors can contain URLs and response bodies. Never report them.
                    if ($run >= self::RUNS) {
                        $this->save([...$state, 'failed' => now()->toIso8601String()]);

                        return false;
                    }
                }
            }

            // A product mapping correction is not an installed patch.
            $state['findings'] = array_filter($state['findings'] ?? [], self::matchesProduct(...));
            $next = [
                'checked' => now()->toIso8601String(),
                ...$found,
                'remediated' => Remediated::after($state, $found['findings']),
                'announced' => $state['announced'] ?? [],
            ];
            $new = array_values(array_filter(self::notices($next), fn (array $notice): bool => ! in_array($notice['key'], $next['announced'], true)));
            $next['announced'] = array_slice(array_values(array_unique([...$next['announced'], ...array_column($new, 'key')])), -500);
            $this->save($next);

            if ($new !== []) {
                app(AdminNotifier::class)->hostAdvisories($new);
            } elseif ($this->serious() === []) {
                app(AdminNotifier::class)->recovered(NotificationEvent::ComponentVulnerability, 'host');
            }

            return true;
        }) === true;
    }

    /** @param array<string,mixed> $row */
    private static function matchesProduct(array $row): bool
    {
        // Bitnami also lists the separate NGINX Unit Java runtime under nginx.
        return $row['product'] !== 'nginx' || ($row['id'] !== 'BIT-nginx-2025-1695' && ! in_array('CVE-2025-1695', $row['ids'], true));
    }

    /** @return array{software: list<array<string, mixed>>, offered: list<array<string, mixed>>, findings: list<array<string, mixed>>} */
    private function look(ComponentFeed $feed): array
    {
        $installed = $this->software->installed();
        $offered = $this->software->offered();
        $cycles = [];

        foreach (array_unique([...array_map(fn (array $row): string => HostSoftware::PRODUCTS[$row['product']]['lifecycle'], $installed), ...array_column($offered, 'lifecycle')]) as $product) {
            $cycles[$product] = Cache::remember("host-software:lifecycle:{$product}", now()->addHours(12), fn (): array => self::cycles($feed->lifecycle($product)));
        }

        $packages = [];

        foreach ($installed as $row) {
            $name = HostSoftware::PRODUCTS[$row['product']]['osv'];

            if ($name !== null && $row['version'] !== null) {
                $packages[] = ['ecosystem' => 'Bitnami', 'name' => $name, 'version' => $row['version']];
            }
        }

        $findings = [];

        foreach ($packages === [] ? [] : (new Osv($feed))->check($packages, []) as $finding) {
            foreach ($finding['packages'] as $package) {
                $product = array_find_key(HostSoftware::PRODUCTS, fn (array $known): bool => $known['osv'] === $package['name']);
                if ($product === null || ! self::matchesProduct([...$finding, 'product' => $product])) {
                    continue;
                }

                $software = Arr::first($installed, fn (array $row): bool => $row['product'] === $product);
                $fixed = self::nextFix($finding['fixes'], $package['version']);
                $releases = $cycles[HostSoftware::PRODUCTS[$product]['lifecycle']];
                $release = $fixed === null ? null : Arr::first($releases, fn (array $cycle): bool => $cycle['latest'] === $fixed);
                $findings[] = [
                    'id' => $finding['id'], 'ids' => $finding['ids'], 'summary' => $finding['summary'], 'severity' => $finding['severity'],
                    'published' => $finding['published'], 'packages' => [['name' => HostSoftware::PRODUCTS[$product]['name'], 'version' => $package['version']]],
                    'product' => $product, 'fixed' => $fixed, 'fixedOn' => $release['released'] ?? null,
                    'applies' => ($software['packaged'] ?? true) ? 'potential' : 'applicable',
                ];
            }
        }

        return [
            'software' => array_map(fn (array $row): array => [...$row, 'support' => self::cycleOf($cycles[HostSoftware::PRODUCTS[$row['product']]['lifecycle']], $row['version'])], $installed),
            'offered' => array_map(fn (array $row): array => ['name' => $row['name'], 'support' => self::cycleOf($cycles[$row['lifecycle']], $row['version'])], $offered),
            'findings' => [...self::own($feed->ownAdvisories()), ...$findings],
        ];
    }

    /**
     * Proxmotion's own advisories the installed version is affected by.
     *
     * @param  list<mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function own(array $rows): array
    {
        $current = config()->string('proxmotion.version');
        $found = [];

        foreach ($rows as $row) {
            $id = $row->ghsa_id ?? null;
            $cve = $row->cve_id ?? null;

            if (! is_string($id) || preg_match('/\AGHSA(?:-[a-z0-9]{4}){3}\z/', $id) !== 1) {
                throw new RuntimeException;
            }

            $fixed = null;

            foreach (is_array($row->vulnerabilities ?? null) ? $row->vulnerabilities : [] as $affected) {
                preg_match('/\d+\.\d+\.\d+(?:-(?:beta|rc)\.\d+)?/', (string) ($affected->patched_versions ?? ''), $version);
                $fixed ??= $version[0] ?? null;
            }

            if ($fixed !== null && version_compare($current, $fixed, '>=')) {
                continue;
            }

            $severity = $row->severity ?? null;
            $found[] = [
                'id' => $id, 'ids' => is_string($cve) && preg_match('/\ACVE-\d{4}-\d{4,8}\z/', $cve) === 1 ? [$id, $cve] : [$id],
                'summary' => Str::limit(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) ($row->summary ?? ''))), 240),
                'severity' => in_array($severity, ['critical', 'high', 'medium', 'low'], true) ? $severity : 'unknown',
                'published' => is_string($row->published_at ?? null) ? substr($row->published_at, 0, 10) : null,
                'packages' => [['name' => 'Proxmotion', 'version' => $current]], 'product' => 'proxmotion', 'fixed' => $fixed,
                // Without a fixed version it is not known which ones it reaches.
                'applies' => $fixed === null ? 'unknown' : 'applicable',
            ];
        }

        return $found;
    }

    /** @return list<array{cycle: string, latest: string|null, ends: string|null, ended: bool, released: string|null}> */
    private static function cycles(object $data): array
    {
        $releases = $data->result->releases ?? null;

        if (! is_array($releases) || count($releases) > 500) {
            throw new RuntimeException;
        }

        $cycles = [];

        foreach ($releases as $release) {
            $name = $release->name ?? null;
            $latest = $release->latest->name ?? null;
            $ends = $release->eolFrom ?? null;

            if (is_string($name) && preg_match('/\A[0-9][0-9.]{0,15}\z/', $name) === 1) {
                $cycles[] = [
                    'cycle' => $name,
                    'released' => is_string($release->latest->date ?? null) && preg_match('/^\d{4}-\d\d-\d\d$/D', $release->latest->date) ? $release->latest->date : null,
                    'latest' => is_string($latest) && preg_match('/\A[0-9][0-9.]{0,30}\z/', $latest) === 1 ? $latest : null,
                    'ends' => is_string($ends) && preg_match('/\A\d{4}-\d\d-\d\d\z/', $ends) === 1 ? $ends : null,
                    'ended' => ($release->isEol ?? false) === true,
                ];
            }
        }

        return $cycles;
    }

    /**
     * The support period of the branch a version belongs to: the longest name it starts with.
     *
     * @param  list<array{cycle: string, latest: string|null, ends: string|null, ended: bool, released: string|null}>  $cycles
     * @return Cycle|null
     */
    private static function cycleOf(array $cycles, ?string $version): ?array
    {
        $match = null;

        foreach ($version === null ? [] : $cycles as $cycle) {
            if (str_starts_with("{$version}.", "{$cycle['cycle']}.") && strlen($cycle['cycle']) > strlen($match['cycle'] ?? '')) {
                $match = $cycle;
            }
        }

        return $match === null ? null : [
            'cycle' => $match['cycle'],
            'latest' => $match['latest'],
            'ends' => $match['ends'],
            'supported' => ! $match['ended'],
            // "12" says nothing about the point release; a version as exact as the latest one does.
            'behind' => $match['latest'] !== null && substr_count((string) $version, '.') >= substr_count($match['latest'], '.') && version_compare((string) $version, $match['latest'], '<'),
        ];
    }

    /** @param  list<string>  $fixes */
    private static function nextFix(array $fixes, string $version): ?string
    {
        $later = array_values(array_filter($fixes, fn (string $fix): bool => version_compare($fix, $version, '>')));
        usort($later, fn (string $a, string $b): int => version_compare($a, $b));

        return $later[0] ?? null;
    }

    /**
     * What administrators are told about: serious advisories that apply for
     * sure, and products nobody supports any more.
     *
     * @param  array<string, mixed>  $state
     * @return list<array{key: string, name: string, detail: string|null, critical: bool}>
     */
    private static function notices(array $state): array
    {
        $notices = [];

        foreach ($state['findings'] ?? [] as $row) {
            if ($row['applies'] === 'applicable' && in_array($row['severity'], ['critical', 'high'], true)) {
                $notices[] = ['key' => $row['id'], 'name' => "{$row['packages'][0]['name']} {$row['packages'][0]['version']}", 'detail' => self::cve($row['ids']) ?? $row['id'], 'critical' => true];
            }
        }

        foreach ($state['software'] ?? [] as $row) {
            if (($row['support']['supported'] ?? true) === false) {
                $name = HostSoftware::PRODUCTS[$row['product']]['name'];
                $notices[] = ['key' => "eol:{$row['product']}:{$row['support']['cycle']}", 'name' => "{$name} {$row['version']}", 'detail' => 'No longer supported by its makers', 'critical' => false];
            }
        }

        return $notices;
    }

    /** @return list<array{key: string, name: string, detail: string|null, critical: bool}> */
    public function serious(): array
    {
        return PanelSettings::get('component_checks') ? self::notices($this->state()) : [];
    }

    /** @return array<string, mixed> */
    public function page(Request $request): array
    {
        HostSoftware::seen($request);
        $state = $this->state();
        $findings = $state['findings'] ?? [];

        return [
            'enabled' => (bool) PanelSettings::get('component_checks'),
            'compose' => PanelUpdates::inContainer(),
            'checked' => $state['checked'] ?? null,
            'failed' => $state['failed'] ?? null,
            'software' => array_map(fn (array $row): array => [
                'product' => $row['product'],
                'name' => HostSoftware::PRODUCTS[$row['product']]['name'],
                'version' => $row['version'],
                'support' => $row['support'],
                // Whether published advisories are compared with this product at all.
                'compared' => HostSoftware::PRODUCTS[$row['product']]['osv'] !== null && $row['version'] !== null,
                'open' => count(array_filter($findings, fn (array $finding): bool => $finding['product'] === $row['product'])),
                'guidance' => HostSoftware::PRODUCTS[$row['product']]['guidance'],
            ], $state['software'] ?? []),
            'offered' => $state['offered'] ?? [],
            'findings' => array_map(fn (array $row): array => [
                ...array_diff_key($row, ['ids' => 1, 'packages' => 1]),
                'cve' => self::cve($row['ids']),
                'name' => "{$row['packages'][0]['name']} {$row['packages'][0]['version']}",
                'url' => $row['product'] === 'proxmotion'
                    ? "https://github.com/proxmotion-devs/proxmotion/security/advisories/{$row['id']}"
                    : 'https://osv.dev/vulnerability/'.rawurlencode($row['id']),
            ], self::sorted($findings)),
            'remediated' => Remediated::page($state),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $findings): array
    {
        $order = ['critical', 'high', 'medium', 'low', 'unknown'];
        usort($findings, fn (array $a, array $b): int => [array_search($a['severity'], $order, true), $b['published']] <=> [array_search($b['severity'], $order, true), $a['published']]);

        return $findings;
    }

    /** @param  list<string>  $ids */
    public static function cve(array $ids): ?string
    {
        return Arr::first($ids, fn (string $id): bool => str_starts_with($id, 'CVE-'));
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        // Read on every admin page for the alerts: a damaged file means not checked yet.
        $state = json_decode((string) Storage::disk('local')->get(self::FILE), true, 32);

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $state */
    private function save(array $state): void
    {
        $path = Storage::disk('local')->path(self::FILE);
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($state, JSON_THROW_ON_ERROR), 0600);
    }
}
