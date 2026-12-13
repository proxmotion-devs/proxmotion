<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Enums\TaskStatus;
use App\Models\Cluster;
use App\Models\DashboardDismissal;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\Storage;
use App\Models\Task;
use App\Models\UsageViolation;
use App\Models\User;

/**
 * What each item of the dashboard's "Needs attention" counts, as a signature
 * of the things themselves (which tasks, which storages and how healthy…).
 * An administrator may ignore an item; it comes back once its signature
 * changes, so a new problem is never hidden by an older one being ignored.
 */
final class Attention
{
    /** The items, as the dashboard names them. */
    public const array ITEMS = ['failed-tasks', 'servers-error', 'clusters-failing', 'nodes-offline', 'storage', 'drift', 'usage'];

    /**
     * @return array<string, string|null> the signature per item, null when it counts nothing
     */
    public function signatures(): array
    {
        $online = fn ($query) => $query->withoutTrashed()->where('status', NodeStatus::Online);
        $unhealthy = [StorageHealth::Warning->value, StorageHealth::Critical->value];

        return [
            'failed-tasks' => self::sign(Task::query()->where('status', TaskStatus::Failed)
                ->where('finished_at', '>=', now()->subDay())->pluck('id')),
            'servers-error' => self::sign(Server::query()->where('status', ServerStatus::Error)->pluck('id')),
            'clusters-failing' => self::sign(Cluster::query()->whereNotNull('last_sync_error')->pluck('id')),
            'nodes-offline' => self::sign(Node::query()->where('status', '!=', NodeStatus::Online)->pluck('id')),
            'storage' => self::sign(collect([
                ...Storage::query()->whereIn('health', $unhealthy)->whereHas('node', $online)->get(['id', 'health'])
                    ->map(fn (Storage $storage) => "s{$storage->id}:{$storage->health->value}"),
                ...NodeDisk::query()->whereIn('health', $unhealthy)->whereHas('node', $online)->get(['id', 'health'])
                    ->map(fn (NodeDisk $disk) => "d{$disk->id}:{$disk->health->value}"),
            ])),
            'drift' => self::sign(ServerDrift::query()->visible()->pluck('id')),
            'usage' => self::sign(UsageViolation::query()->open()->pluck('id')),
        ];
    }

    /**
     * The items this administrator ignores that still count the same things.
     *
     * @param  array<string, string|null>|null  $signatures
     * @return list<string>
     */
    public function dismissed(User $user, ?array $signatures = null): array
    {
        $signatures ??= $this->signatures();

        return array_values(DashboardDismissal::query()->where('user_id', $user->id)->get()
            ->filter(fn (DashboardDismissal $dismissal) => ($signatures[$dismissal->item] ?? null) === $dismissal->signature)
            ->map(fn (DashboardDismissal $dismissal) => $dismissal->item)
            ->all());
    }

    /**
     * Ignores an item as it is now; returns false when it counts nothing.
     */
    public function dismiss(User $user, string $item): bool
    {
        $signature = $this->signatures()[$item] ?? null;

        if ($signature === null) {
            return false;
        }

        DashboardDismissal::query()->updateOrInsert(
            ['user_id' => $user->id, 'item' => $item],
            ['signature' => $signature, 'created_at' => now(), 'updated_at' => now()],
        );

        return true;
    }

    public function restore(User $user, string $item): void
    {
        DashboardDismissal::query()->where('user_id', $user->id)->where('item', $item)->delete();
    }

    /**
     * @param  iterable<mixed>  $values
     */
    private static function sign(iterable $values): ?string
    {
        $values = collect($values)->map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '');

        if ($values->isEmpty()) {
            return null;
        }

        return hash('sha256', $values->sort()->implode(','));
    }
}
