<?php

declare(strict_types=1);

namespace App\Provisioning\Bulk;

use App\Models\Node;
use App\Models\Server;

/** What a bulk operation would do with one server, or why it cannot (docs/adr/0093 §2). */
final readonly class PlannedItem
{
    /**
     * @param  string|null  $refusal  an English key
     * @param  array<string, string>  $parameters
     * @param  bool  $copiesDisk  false when the disk stays on shared storage
     */
    public function __construct(
        public Server $server,
        public ?string $power = null,
        public ?string $refusal = null,
        public array $parameters = [],
        public ?Node $node = null,
        public ?string $storage = null,
        public bool $copiesDisk = false,
        public bool $keepsVmid = true,
    ) {}
}
