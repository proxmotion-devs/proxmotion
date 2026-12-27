<?php

declare(strict_types=1);

namespace App\Provisioning\Bulk;

use App\Enums\BulkOperationKind;
use App\Enums\Permission;
use App\Enums\PowerAction;
use App\Models\BulkOperation;
use App\Models\Node;

/** What an administrator asked a bulk operation to do (docs/adr/0093). */
final readonly class BulkSpec
{
    /**
     * @param  Node|null  $target  null lets the plan pick a node for each server
     * @param  string|null  $storage  null lets the plan pick a storage for each server
     * @param  Node|null  $sourceNode  the node being emptied, or whose storage is
     */
    public function __construct(
        public BulkOperationKind $kind,
        public ?PowerAction $action = null,
        public ?Node $target = null,
        public ?string $storage = null,
        public bool $routedConfirmed = false,
        public ?Node $sourceNode = null,
        public ?string $sourceStorage = null,
    ) {}

    public function permission(): Permission
    {
        return BulkOperation::permissionFor($this->kind, $this->action, $this->sourceNode !== null);
    }
}
