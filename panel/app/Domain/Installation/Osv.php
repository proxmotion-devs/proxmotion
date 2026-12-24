<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @phpstan-import-type Package from Components
 *
 * @phpstan-type Finding array{id:string,ids:list<string>,summary:string,severity:string,packages:list<Package>,fixed:?string,published:?string,fixes:list<string>}
 */
final class Osv
{
    private const LEVELS = ['unknown', 'low', 'medium', 'high', 'critical'];

    /** @var array<string, array{ids:list<string>,summary:string,severity:string,published:?string,fixes:list<string>}|null> */
    private array $details = [];

    public function __construct(private ComponentFeed $feed) {}

    /**
     * @param  list<Package>  $packages
     * @param  list<string>  $versions
     * @return list<Finding>
     */
    public function check(array $packages, array $versions): array
    {
        $findings = $this->query($packages);
        foreach ($versions as $version) {
            $needed = [];
            foreach ($findings as $finding) {
                if ($finding['fixed'] === null) {
                    foreach ($finding['packages'] as $package) {
                        $needed[self::key($package)] = true;
                    }
                }
            }
            if (! $needed) {
                break;
            }
            $candidates = array_values(array_filter($this->feed->release($version), fn (array $p): bool => isset($needed[self::key($p)])));
            $affected = $this->query($candidates);
            $present = array_map(self::key(...), $candidates);
            foreach ($findings as $i => $finding) {
                if ($finding['fixed'] !== null || array_diff(array_map(self::key(...), $finding['packages']), $present)) {
                    continue;
                }
                foreach ($affected as $other) {
                    if (array_intersect($finding['ids'], $other['ids'])) {
                        continue 2;
                    }
                }
                $findings[$i]['fixed'] = $version;
            }
        }

        return $findings;
    }

    /** @param Package $package */
    private static function key(array $package): string
    {
        return $package['ecosystem'].':'.$package['name'];
    }

    /**
     * @param  list<Package>  $packages
     * @return list<Finding>
     */
    private function query(array $packages): array
    {
        $groups = [];
        $total = 0;
        foreach (array_chunk($packages, 100) as $chunk) {
            $queries = array_map(static fn (array $p): array => [
                'package' => ['ecosystem' => $p['ecosystem'], 'name' => $p['name']], 'version' => $p['version'],
            ], $chunk);
            for ($page = 0; $queries; $page++) {
                if ($page >= 4) {
                    throw new RuntimeException;
                }
                $batch = $this->feed->osv('querybatch', ['queries' => array_values($queries)]);
                if (! is_array($batch->results ?? null) || count($batch->results) !== count($queries)) {
                    throw new RuntimeException;
                }
                $indexes = array_keys($queries);
                foreach ($batch->results as $i => $result) {
                    $index = $indexes[$i];
                    if (! is_object($result) || array_diff(array_keys((array) $result), ['vulns', 'next_page_token'])) {
                        throw new RuntimeException;
                    }
                    $hits = property_exists($result, 'vulns') ? $result->vulns : [];
                    if (! is_array($hits) || count($hits) > 256 || ($total += count($hits)) > 1024) {
                        throw new RuntimeException;
                    }
                    foreach ($hits as $hit) {
                        $id = self::id($hit->id ?? null);
                        if (! array_key_exists($id, $this->details)) {
                            if (count($this->details) >= 256) {
                                throw new RuntimeException;
                            }
                            // Kept, so a check of many advisories goes on where the previous one ran out of time.
                            $modified = is_string($hit->modified ?? null) ? $hit->modified : '';
                            $this->details[$id] = Cache::remember('components:advisory2:'.hash('xxh128', $id.' '.$modified), now()->addDays($modified === '' ? 1 : 30), fn (): array => [$this->detail($id)])[0];
                        }
                        if (($detail = $this->details[$id]) === null) {
                            continue;
                        }
                        $this->merge($groups, ['id' => $id, ...$detail, 'packages' => [$chunk[$index]], 'fixed' => null]);
                    }
                    if (! property_exists($result, 'next_page_token')) {
                        unset($queries[$index]);

                        continue;
                    }
                    $token = $result->next_page_token;
                    if (! is_string($token) || ! preg_match('/\A[!-~]{1,1024}\z/', $token)) {
                        throw new RuntimeException;
                    }
                    $queries[$index]['page_token'] = $token;
                }
            }
        }

        return array_values($groups);
    }

    /**
     * A later advisory can bridge two previously disjoint groups.
     *
     * @param  array<int, Finding>  $groups
     * @param  Finding  $row
     */
    private function merge(array &$groups, array $row): void
    {
        foreach ($groups as $key => $group) {
            if (array_intersect($row['ids'], $group['ids'])) {
                $row['ids'] = array_values(array_unique([...$row['ids'], ...$group['ids']]));
                $dates = array_filter([$row['published'], $group['published']]);
                $row['published'] = $dates === [] ? null : min($dates);
                $row['fixes'] = array_values(array_unique([...$row['fixes'], ...$group['fixes']]));
                $row['packages'] = array_values(array_unique([...$row['packages'], ...$group['packages']], SORT_REGULAR));
                if (array_search($group['severity'], self::LEVELS, true) >= array_search($row['severity'], self::LEVELS, true)) {
                    $row['severity'] = $group['severity'];
                    $row['summary'] = $group['summary'];
                    $row['id'] = $group['id'];
                }
                unset($groups[$key]);
            }
        }
        $groups[] = $row;
    }

    private static function id(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{1,99}\z/', $value)) {
            throw new RuntimeException;
        }

        return $value;
    }

    /** @return array{ids:list<string>,summary:string,severity:string,published:?string,fixes:list<string>}|null */
    private function detail(string $id): ?array
    {
        $data = $this->feed->osv('vulns/'.$id);
        if (($data->id ?? null) !== $id) {
            throw new RuntimeException;
        }
        if (isset($data->withdrawn)) {
            if (! is_string($data->withdrawn) || ! preg_match('/^\d{4}-\d\d-\d\dT/', $data->withdrawn) || strtotime($data->withdrawn) === false) {
                throw new RuntimeException;
            }

            return null;
        }
        if (isset($data->database_specific) && ! is_object($data->database_specific)) {
            throw new RuntimeException;
        }
        $aliases = $data->aliases ?? [];
        $summary = $data->summary ?? $data->details ?? '';
        $level = $data->database_specific->severity ?? 'unknown';
        if (! is_array($aliases) || count($aliases) > 32 || ! is_string($summary) || ! is_string($level)) {
            throw new RuntimeException;
        }
        $severity = match (strtolower($level)) {
            'critical' => 'critical', 'high' => 'high', 'moderate', 'medium' => 'medium', 'low' => 'low', default => 'unknown',
        };

        return [
            'ids' => [$id, ...array_values(array_map(self::id(...), $aliases))],
            'summary' => Str::limit(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $summary)), 240),
            'severity' => $severity,
            'published' => is_string($data->published ?? null) && preg_match('/\A\d{4}-\d\d-\d\d/', $data->published, $day) ? $day[0] : null,
            'fixes' => self::fixes($data->affected ?? []),
        ];
    }

    /**
     * The versions that end the affected ranges of host software (docs/adr/0095);
     * for packages the panel offers its own releases instead.
     *
     * @return list<string>
     */
    private static function fixes(mixed $affected): array
    {
        $fixes = [];
        foreach (is_array($affected) ? $affected : [] as $entry) {
            if (($entry->package->ecosystem ?? null) !== 'Bitnami' || ! is_array($entry->ranges ?? null)) {
                continue;
            }
            foreach ($entry->ranges as $range) {
                foreach (is_array($range->events ?? null) ? $range->events : [] as $event) {
                    if (is_string($event->fixed ?? null) && preg_match('/\A\d[0-9.]{0,30}\z/', $event->fixed)) {
                        $fixes[] = $event->fixed;
                    }
                }
            }
        }

        return array_slice(array_values(array_unique($fixes)), 0, 64);
    }
}
