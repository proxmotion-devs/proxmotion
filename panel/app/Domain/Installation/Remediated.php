<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use Illuminate\Support\Carbon;

/** Advisories a check no longer finds, because the version changed (docs/adr/0095 §4). */
final class Remediated
{
    private const int DAYS = 90;

    /**
     * @param  array<string, mixed>  $before  the previous snapshot
     * @param  array<int, array<string, mixed>>  $findings  what the check finds now
     * @return list<array{id: string, cve: string|null, name: string, on: string}>
     */
    public static function after(array $before, array $findings): array
    {
        $open = array_merge([], ...array_column($findings, 'ids'));
        $known = array_filter($before['remediated'] ?? [], fn (array $row): bool => ! in_array($row['id'], $open, true)
            && Carbon::parse($row['on'])->greaterThan(now()->subDays(self::DAYS)));

        foreach ($before['findings'] ?? [] as $row) {
            if (array_intersect($row['ids'], $open) === [] && ! in_array($row['id'], array_column($known, 'id'), true)) {
                $known[] = [
                    'id' => $row['id'],
                    'cve' => HostAdvisories::cve($row['ids']),
                    'name' => implode(', ', array_map(fn (array $package): string => "{$package['name']} {$package['version']}", $row['packages'])),
                    'on' => now()->toIso8601String(),
                ];
            }
        }

        return array_slice(array_values($known), -50);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<array{id: string, cve: string|null, name: string, on: string}>
     */
    public static function page(array $state): array
    {
        return array_values(array_reverse($state['remediated'] ?? []));
    }
}
