<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What Proxmox lists of a node's packages, written by the cluster sync
 * (docs/adr/0099). Read through nodes in the administrator's scope only.
 *
 * @phpstan-type Update array{name: string, title: string|null, from: string|null, to: string|null, origin: string|null}
 * @phpstan-type Repository array{name: string, origin: string|null, uris: list<string>, suites: list<string>, components: list<string>, is_enabled: bool}
 *
 * @property int $id
 * @property int $node_id
 * @property int $updates_count
 * @property array<string, string> $installed versions of the Proxmox packages by name, without the kernels of a release
 * @property list<Update> $updates
 * @property list<Repository> $repositories
 * @property list<string> $problems what Proxmox says is wrong with the repositories, in its words
 * @property Carbon|null $refreshed_at when the node last fetched the package lists of its repositories
 * @property bool $refresh_failed whether its latest try to fetch them failed
 * @property Carbon $read_at
 * @property-read Node $node
 */
class NodePackageReport extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'updates_count' => 'integer',
            'installed' => 'array',
            'updates' => 'array',
            'repositories' => 'array',
            'problems' => 'array',
            'refreshed_at' => 'datetime',
            'refresh_failed' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }
}
