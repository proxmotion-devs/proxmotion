<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\NodeStatus;
use App\Models\ContainerArchive;
use App\Models\ContainerTemplate;
use App\Models\Node;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class ContainerCatalog
{
    public const UNAVAILABLE = 'The selected LXC template is unavailable on this node.';

    /** @return list<array{value: string, label: string}> */
    public function options(Node $node): array
    {
        return array_values($this->templatesOn($node)->orderBy('name')->orderBy('id')->get()
            ->filter(fn (ContainerTemplate $template) => $template->osVersion->operatingSystem->supportsContainers())
            ->map(fn (ContainerTemplate $template) => ['value' => $template->uuid, 'label' => $template->name])->all());
    }

    public function volume(?Node $node, string $uuid): ?string
    {
        if ($node === null) {
            return null;
        }

        $template = $this->templatesOn($node)->where('uuid', $uuid)->first();

        return $template !== null && $template->osVersion->operatingSystem->supportsContainers()
            ? $template->archives->first()?->volume
            : null;
    }

    /** @return Builder<ContainerTemplate> */
    private function templatesOn(Node $node): Builder
    {
        $templates = ContainerTemplate::query()->where('is_active', true);

        if (! $node->lxc_provisioning_enabled || $node->status !== NodeStatus::Online || $node->is_maintenance
            || ! $node->cluster->is_active || $node->cluster->last_sync_error !== null) {
            return $templates->whereRaw('1 = 0');
        }

        $onNode = fn (Builder|BelongsToMany $archives) => $archives->where('status', ContainerArchive::AVAILABLE)
            ->whereHas('storage', fn (Builder $storage) => $storage->where('node_id', $node->id)->where('is_available', true));

        return $templates->with('osVersion.operatingSystem')->withWhereHas('archives', $onNode);
    }
}
