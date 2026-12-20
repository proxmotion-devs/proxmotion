<?php

declare(strict_types=1);

namespace App\Domain\Search;

use App\Domain\Servers\ServerSearch;
use App\Enums\Permission as P;
use App\Models\User;
use Illuminate\Database\QueryException;

final class GlobalSearch
{
    private const TYPES = ['server', 'cluster', 'node', 'location', 'pool', 'package', 'template', 'app', 'user', 'page'];

    public function __construct(private ServerSearch $servers, private ResourceSearch $resources, private PageSearch $pages) {}

    /** @return array{groups:list<array{type:string,items:list<array<string,mixed>>,has_more:bool}>,incomplete:bool} */
    public function find(User $admin, string $term): array
    {
        $groups = [];
        $incomplete = false;
        if (mb_strlen($term) < 2) {
            return ['groups' => [], 'incomplete' => false];
        }

        foreach (self::TYPES as $type) {
            // Only what the administrator may view (docs/adr/0067); pages filter themselves.
            $permission = match ($type) {
                'server' => P::ServersView, 'cluster' => P::ClustersView, 'node' => P::NodesView,
                'location' => P::LocationsView, 'pool' => P::IpPoolsView, 'package' => P::PackagesView,
                'template' => P::OsTemplatesView, 'app' => P::AppsView, 'user' => P::UsersView,
                default => null,
            };
            if ($permission !== null && ! $admin->hasPermission($permission)) {
                continue;
            }
            try {
                $items = match ($type) {
                    'server' => $this->servers->ranked($term, 9),
                    'page' => $this->pages->find($admin, $term),
                    default => $this->resources->find($type, $term),
                };
            } catch (QueryException $error) {
                // Never include query bindings (a ticket may contain a customer ID).
                logger()->warning('Search provider failed', ['provider' => $type, 'code' => $error->getCode()]);
                $incomplete = true;

                continue;
            }
            if ($items !== []) {
                $groups[$type] = $items;
            }
        }
        // Stable sort preserves TYPES order for equally relevant groups.
        uasort($groups, static fn ($a, $b) => $a[0]['rank'] <=> $b[0]['rank']);
        $extra = 12 - count($groups);
        $result = [];
        foreach ($groups as $type => $items) {
            $take = min(count($items), $type === 'server' ? 8 : 3, 1 + $extra);
            $extra -= $take - 1;
            $visible = [];
            foreach (array_slice($items, 0, $take) as $item) {
                unset($item['rank']);
                if (isset($item['uuid'])) {
                    $item['key'] = $item['uuid'];
                    $item['label'] = $item['hostname'];
                    unset($item['uuid'],$item['hostname']);
                }
                $visible[] = $item;
            }
            $result[] = ['type' => $type, 'items' => $visible, 'has_more' => count($items) > $take];
        }

        return ['groups' => $result, 'incomplete' => $incomplete];
    }
}
