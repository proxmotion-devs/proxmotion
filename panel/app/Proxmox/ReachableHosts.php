<?php

declare(strict_types=1);

namespace App\Proxmox;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which API hosts of a cluster did not answer a moment ago. Without it every
 * request waited for a dead first host again before it tried the next one:
 * eleven seconds each once a node of a cluster was gone (PVE 9.3.1, 2026-12-28).
 * Such a host is tried last for a while, never left out.
 */
final class ReachableHosts
{
    private const int SECONDS = 120;

    /**
     * @param  list<string>  $hosts
     * @return list<string> in their order, those that did not answer lately last
     */
    public static function order(array $hosts, int $port): array
    {
        if (count($hosts) < 2) {
            return $hosts;
        }

        try {
            $down = array_values(array_filter($hosts, fn (string $host): bool => Cache::has(self::key($host, $port))));
        } catch (Throwable) {
            return $hosts;
        }

        return [...array_values(array_diff($hosts, $down)), ...$down];
    }

    public static function failed(string $host, int $port): void
    {
        try {
            Cache::put(self::key($host, $port), true, self::SECONDS);
        } catch (Throwable) {
            // Only slower without it.
        }
    }

    private static function key(string $host, int $port): string
    {
        return 'proxmox-host-down:'.hash('sha256', "{$host}:{$port}");
    }
}
