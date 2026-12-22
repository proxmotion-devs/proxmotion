<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Models\IpAddress;
use App\Models\Server;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;

final class ServerSearch
{
    // EXISTS preserves one result per server even when several addresses match.
    private const MATCH_SQL = "(hostname like ? escape '!' or vm_name like ? escape '!'
        or uuid like ? escape '!' or external_id like ? escape '!' or external_client_id like ? escape '!'
        or exists (select 1 from ip_addresses where ip_addresses.server_id = servers.id and address like ? escape '!')
        or vmid = ?)";

    /** @return Builder<Server> */
    public function matching(string $term): Builder
    {
        $query = Server::query()->inScope();
        if ($term !== '') {
            $query->whereRaw(self::MATCH_SQL, $this->bindings($term, Like::contains($term)));
        }

        return $query;
    }

    /** @return list<array{uuid:string,hostname:string,vmid:int,node:?string,address:?string,status:string}> */
    public function suggestions(string $term): array
    {
        $items = [];
        foreach ($this->ranked($term, 8) as $row) {
            unset($row['rank']);
            $items[] = $row;
        }

        return $items;
    }

    /** @return list<array{uuid:string,hostname:string,vmid:int,node:?string,address:?string,status:string,rank:int}> */
    public function ranked(string $term, int $limit): array
    {
        if (mb_strlen($term) < 2) {
            return [];
        }

        $escaped = Like::escape($term);

        $address = IpAddress::query()->select('address')->whereColumn('server_id', 'servers.id')
            ->orderByRaw("case when address like ? escape '!' then 0 when address like ? escape '!' then 1 when address like ? escape '!' then 2 else 3 end", [$escaped, $escaped.'%', Like::contains($term)])
            ->orderByDesc('is_primary')->orderBy('id')->limit(1);

        $rows = [];
        $servers = $this->matching($term)->occupying()
            ->select(['id', 'uuid', 'hostname', 'vmid', 'node_id', 'status'])
            ->selectSub($address, 'matched_address')
            ->with('node:id,name')
            ->selectRaw('case when '.self::MATCH_SQL.' then 0 when '.self::MATCH_SQL.' then 1 else 2 end as search_rank', [
                ...$this->bindings($term, $escaped),
                ...$this->bindings($term, $escaped.'%'),
            ])
            ->orderBy('search_rank')->orderBy('hostname')->orderBy('id')->limit($limit)->get();

        foreach ($servers as $server) {
            $rows[] = [
                'rank' => (int) $server->getAttribute('search_rank'),
                'uuid' => $server->uuid,
                'hostname' => $server->hostname,
                'vmid' => $server->vmid,
                'node' => $server->node->name,
                'address' => $server->getAttribute('matched_address'),
                'status' => $server->status->value,
            ];
        }

        return $rows;
    }

    /** @return list<string|int|null> */
    private function bindings(string $term, string $pattern): array
    {
        $uuidPattern = strlen($term) >= 8 && preg_match('/^[0-9a-f-]+$/i', $term) === 1
            ? strtolower($pattern)
            : null;

        return [$pattern, $pattern, $uuidPattern, $pattern, $pattern, $pattern, ctype_digit($term) ? (int) $term : null];
    }
}
