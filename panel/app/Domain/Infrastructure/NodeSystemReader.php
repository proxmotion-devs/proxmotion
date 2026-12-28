<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Models\Node;
use App\Proxmox\Data\NodePackage;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Keeps what Proxmox says about each online node's own system after a sync:
 * versions, kernels, how it was started, its processor (docs/adr/0098). Only
 * read, never changed. What cannot be read never fails the sync and keeps its
 * last known value.
 */
final readonly class NodeSystemReader
{
    /** Listing packages makes the node read its package database, so not at every sync. */
    private const int PACKAGE_MINUTES = 60;

    /** The start is worked out from the uptime, which is a few seconds off from one read to the next. */
    private const int BOOT_TOLERANCE_SECONDS = 120;

    /** Nodes whose packages one sync reads, those read longest ago first: a node takes a few seconds, a sync has minutes. */
    private const int PACKAGE_NODES = 10;

    /**
     * @param  array<string, Node>  $nodes  the synced nodes by name
     * @param  list<string>  $online  names of the nodes that answered
     */
    public function read(ProxmoxClient $client, array $nodes, array $online): void
    {
        $due = [];

        foreach ($nodes as $name => $node) {
            if (in_array($name, $online, true) && $this->readStatus($client, $node) && self::isOld($node->system['packages_at'] ?? null)) {
                $due[] = $node;
            }
        }

        usort($due, fn (Node $a, Node $b): int => ($a->system['packages_at'] ?? '') <=> ($b->system['packages_at'] ?? ''));

        foreach (array_slice($due, 0, self::PACKAGE_NODES) as $node) {
            $this->attempt($node, fn (): array => [...$this->packages($client, $node), 'packages_at' => now()->toIso8601String()]);
        }
    }

    private function readStatus(ProxmoxClient $client, Node $node): bool
    {
        return $this->attempt($node, function () use ($client, $node): array {
            $known = $node->system ?? [];
            $system = $client->nodes()->system($node->name);
            $bootedAt = self::bootedAt($system->uptime, $known['booted_at'] ?? null);

            return [
                'manager' => $system->manager,
                'kernel' => $system->kernel,
                'architecture' => $system->architecture,
                'boot_mode' => $system->bootMode,
                'secure_boot' => $system->secureBoot,
                'cpu_model' => $system->cpuModel,
                'sockets' => $system->sockets,
                'cores' => $system->cores,
                'threads' => $system->threads,
                'booted_at' => $bootedAt,
                // Updates usually come with a restart, so the packages are read again after one.
                'packages_at' => $bootedAt === ($known['booted_at'] ?? null) ? ($known['packages_at'] ?? null) : null,
            ];
        });
    }

    /**
     * Add what was read to what is known of the node; a refusal keeps the rest and its reason.
     *
     * @param  Closure(): array<string, mixed>  $read
     */
    private function attempt(Node $node, Closure $read): bool
    {
        try {
            $node->forceFill(['system' => [...($node->system ?? []), ...$read()], 'system_read_at' => now(), 'system_error' => null])->save();

            return true;
        } catch (ProxmoxException $e) {
            $node->forceFill(['system_error' => Str::limit($e->getMessage(), 490)])->save();

            return false;
        }
    }

    /**
     * @return array{kernels: list<string>, debian: string|null}
     */
    private function packages(ProxmoxClient $client, Node $node): array
    {
        $kernels = array_values(array_unique(array_filter(array_map(
            fn (NodePackage $package): ?string => $package->isInstalled ? $package->kernelRelease() : null,
            $client->nodes()->packages($node->name),
        ))));
        usort($kernels, fn (string $a, string $b): int => version_compare($b, $a));

        return ['kernels' => array_slice($kernels, 0, 20), 'debian' => $client->nodes()->debianRelease($node->name)];
    }

    private static function bootedAt(?int $uptime, ?string $known): ?string
    {
        if ($uptime === null) {
            return null;
        }

        $booted = now()->subSeconds($uptime);

        return $known !== null && abs(Carbon::parse($known)->diffInSeconds($booted)) < self::BOOT_TOLERANCE_SECONDS
            ? $known
            : $booted->toIso8601String();
    }

    private static function isOld(?string $readAt): bool
    {
        return $readAt === null || Carbon::parse($readAt)->lte(now()->subMinutes(self::PACKAGE_MINUTES));
    }

    /**
     * What the node page shows.
     *
     * @return array<string, mixed>
     */
    public static function describe(Node $node): array
    {
        $facts = $node->system ?? [];
        $kernels = $facts['kernels'] ?? [];
        $running = $facts['kernel'] ?? null;

        return [
            'manager' => $facts['manager'] ?? null,
            'debian' => $facts['debian'] ?? null,
            'kernel' => $running,
            'kernels' => $kernels,
            // A start uses the newest one unless the node pins another, which the API does not tell.
            'newer_kernel' => $running !== null && isset($kernels[0]) && version_compare($kernels[0], $running, '>') ? $kernels[0] : null,
            'architecture' => $facts['architecture'] ?? null,
            'boot_mode' => $facts['boot_mode'] ?? null,
            'secure_boot' => $facts['secure_boot'] ?? null,
            'cpu_model' => $facts['cpu_model'] ?? null,
            'sockets' => $facts['sockets'] ?? null,
            'cores' => $facts['cores'] ?? null,
            'threads' => $facts['threads'] ?? null,
            'booted_at' => $facts['booted_at'] ?? null,
            'read_at' => $node->system_read_at?->toIso8601String(),
            'error' => $node->system_error,
        ];
    }
}
