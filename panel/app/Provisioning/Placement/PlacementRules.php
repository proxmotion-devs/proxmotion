<?php

declare(strict_types=1);

namespace App\Provisioning\Placement;

use App\Models\Node;
use App\Models\PlacementGroup;
use Illuminate\Support\Collection;

/**
 * Limits on where a new server may go, on top of the location.
 */
final readonly class PlacementRules
{
    /**
     * @param  Collection<int, PlacementGroup>|null  $groups  placement groups (nodes and storages loaded) to stay in; null for none (docs/adr/0020)
     * @param  Node|null  $node  a node chosen by an administrator; null to pick one
     * @param  string|null  $storage  the name of a storage of the chosen node; null to pick one
     * @param  list<string>  $bridges  every additional bridge the guest needs
     * @param  list<int>  $busyClusters  clusters temporarily at their bulk installation limit
     */
    public function __construct(
        public ?Collection $groups = null,
        public ?Node $node = null,
        public ?string $storage = null,
        public array $busyClusters = [],
        public array $bridges = [],
    ) {}
}
