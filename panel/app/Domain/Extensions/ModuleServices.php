<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Extension;
use App\Models\Location;
use App\Models\Node;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The process is untrusted, even when it bypasses Panel and writes to its pipe directly. */
final readonly class ModuleServices implements ModuleBroker
{
    private const array SERVER = ['uuid', 'hostname', 'status', 'vmid', 'cpu_cores', 'memory_mib', 'disk_mib'];

    public function __construct(private User $user, private ModuleManifest $module, private ModuleStore $store, private bool $manage) {}

    /** @param array<mixed> $call */
    public function answer(array $call): mixed
    {
        abort_unless($this->user->hasPermission(Permission::ModulesUse), 403);
        $method = $call['method'] ?? null;
        abort_unless(is_string($method), 403);
        $permission = match ($method) {
            'server', 'servers', 'events' => Permission::ServersView,
            'nodes' => Permission::NodesView,
            'clusters' => Permission::ClustersView,
            'locations' => Permission::LocationsView,
            'feed', 'notice', 'user', 'store.get', 'store.list', 'store.put', 'store.delete', 'store.version', 'store.migrate' => null,
            default => abort(403),
        };
        if ($permission !== null) {
            abort_unless(in_array($permission->value, $this->module->permissions, true) && $this->user->hasPermission($permission), 403);
        }

        return match ($method) {
            'events' => $this->events($call['uuid'] ?? null, $call['page'] ?? 1),
            'notice' => $this->notice($call['code'] ?? null),
            'feed' => $this->feed($call['name'] ?? null),
            'user' => [
                'name' => $this->user->name, 'locale' => app()->getLocale(),
                'permissions' => array_values(array_filter($this->module->permissions, $this->user->hasPermission(...))),
            ],
            'server' => Server::query()->inScope()->whereIn('node_id', $this->nodes()->select('id'))->where('uuid', self::uuid($call['uuid'] ?? null))->toBase()->first(self::SERVER),
            'servers' => $this->servers($call['filters'] ?? [], $call['page'] ?? 1),
            'nodes' => $this->nodes()->orderBy('id')->toBase()->get(['uuid', 'name', 'status', 'memory_bytes']),
            'clusters' => $this->clusters()->orderBy('id')->toBase()->get(['uuid', 'name', 'type']),
            'locations' => Location::query()->inScope()->whereIn('id', $this->clusters()->select('location_id'))->orderBy('id')->toBase()->get(['uuid', 'name', 'country_code']),
            'store.version' => $this->store->version(),
            'store.list' => $this->store->keys(),
            default => $this->stored($method, $call),
        };
    }

    /** @return list<object> */
    private function events(mixed $uuid, mixed $page): array
    {
        abort_unless(in_array('task.finished', $this->module->events, true), 403);
        abort_unless(is_int($page) && $page >= 1 && $page <= 1000, 422);
        $server = Server::query()->inScope()->whereIn('node_id', $this->nodes()->select('id'))->where('uuid', self::uuid($uuid))->first(['id']) ?? abort(404);

        return array_values(Task::query()->inScope()->where('server_id', $server->id)
            ->whereIn('node_id', $this->nodes()->select('id'))
            ->whereIn('status', [TaskStatus::Succeeded->value, TaskStatus::Failed->value])
            ->where('finished_at', '>=', now()->subDays(7))
            ->orderByDesc('finished_at')->orderByDesc('id')->forPage($page, 50)
            ->toBase()->get(['uuid', 'type', 'status', 'finished_at'])->all());
    }

    private function notice(mixed $code): bool
    {
        abort_unless(is_string($code) && in_array($code, $this->module->notices, true) && $this->manage && $this->user->hasPermission(Permission::ModulesAct), 403);

        return DB::transaction(function () use ($code): bool {
            $extension = Extension::query()->installed()->whereNull('disabled_at')->where('current_version_id', $this->store->extension->current_version_id)->lockForUpdate()->find($this->store->extension->id) ?? abort(404);
            abort_unless($extension->admits($this->user), 403);
            if (! Cache::add('module-notice:'.$extension->id.':'.$this->user->id, true, 3600)) {
                return false;
            }
            AuditLog::record('module.notice.'.$code, $this->user, $extension, ['module' => $extension->key]);

            return true;
        });
    }

    private function feed(mixed $name): mixed
    {
        abort_unless(is_string($name) && $this->manage && $this->user->hasPermission(Permission::ModulesAct), 403);
        $extension = $this->store->extension;
        $url = $this->module->feeds[$name] ?? abort(403);
        abort_unless(in_array($url, $extension->module_feeds ?? [], true), 403);

        return ModuleFeed::read($url);
    }

    /** @return Builder<Node> */
    private function nodes(): Builder
    {
        return Node::query()->inScope()->whereIn('id', $this->store->extension->module_nodes ?? []);
    }

    /** @return Builder<Cluster> */
    private function clusters(): Builder
    {
        return Cluster::query()->inScope()->whereIn('id', $this->nodes()->select('cluster_id'));
    }

    private static function uuid(mixed $uuid): string
    {
        abort_unless(is_string($uuid) && Str::isUuid($uuid), 422);

        return $uuid;
    }

    /** @return list<object> */
    private function servers(mixed $filters, mixed $page): array
    {
        abort_unless(is_int($page) && $page >= 1 && $page <= 1000000 && is_array($filters), 422);
        $servers = Server::query()->inScope()->whereIn('node_id', $this->nodes()->select('id'));
        foreach ($filters as $name => $value) {
            abort_unless(is_string($value) && strlen($value) <= 255, 422);
            match ($name) {
                'hostname' => $servers->where('hostname', $value),
                'status' => $servers->where('status', $value),
                'node' => $servers->whereIn('node_id', $this->nodes()->select('id')->where('uuid', self::uuid($value))),
                'cluster' => $servers->whereIn('cluster_id', $this->clusters()->select('id')->where('uuid', self::uuid($value))),
                'location' => $servers->whereIn('location_id', Location::query()->inScope()->whereIn('id', $this->clusters()->select('location_id'))->select('id')->where('uuid', self::uuid($value))),
                default => abort(422),
            };
        }

        return array_values($servers->orderBy('id')->forPage($page, 50)->toBase()->get(self::SERVER)->all());
    }

    /** @param array<mixed> $call */
    private function stored(string $method, array $call): mixed
    {
        if ($method === 'store.migrate') {
            abort_unless($this->manage && $this->user->hasPermission(Permission::ModulesAct), 403);
            abort_unless(is_int($call['from'] ?? null) && is_array($call['defaults'] ?? null), 422);

            return $this->store->migrate($call['from'], $call['defaults']);
        }
        $key = $call['key'] ?? null;
        abort_unless(is_string($key), 422);
        if ($method === 'store.get') {
            return $this->store->get($key);
        }
        abort_unless($this->manage && $this->user->hasPermission(Permission::ModulesAct), 403);
        abort_unless($method === 'store.delete' || array_key_exists('value', $call), 422);
        $this->store->change($key, $call['value'] ?? null, $method === 'store.delete');

        return null;
    }
}
