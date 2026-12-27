<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Capacity\SellableCapacity;
use App\Domain\Capacity\SellableTotal;
use App\Models\Location;
use App\Models\Node;
use App\Models\Package;
use App\Models\PlacementGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

/**
 * How many more servers of each package can be sold (docs/adr/0094), per
 * location, and for one package per node, cluster and placement group.
 */
final class SellableReport implements Report
{
    use FiltersByLocation;

    public function rules(): array
    {
        return [...$this->locationRules(), 'package' => ['nullable', 'string', Rule::exists('packages', 'uuid')->where('is_active', true)]];
    }

    public function filters(array $input): array
    {
        return ['location' => $input['location'] ?? null, 'package' => $input['package'] ?? $this->packages()->first()?->uuid];
    }

    public function filterOptions(): array
    {
        return [
            'location' => $this->locationOptions(),
            'package' => [
                'label' => __('Package'),
                'all' => null,
                'options' => array_values($this->packages()->map(fn (Package $package) => ['value' => $package->uuid, 'label' => $package->name])->all()),
            ],
        ];
    }

    public function tables(array $filters): array
    {
        $locationId = $this->locationId($filters['location']);
        $locations = Location::query()->inScope()->when($locationId !== null, fn ($query) => $query->whereKey($locationId))->orderBy('name')->get();
        $packages = $this->packages();
        $chosen = $packages->firstWhere('uuid', $filters['package']);
        $capacity = app(SellableCapacity::class);

        return [
            $this->byPackage($capacity, $packages, $locations),
            ...($chosen === null ? [] : [
                $this->byArea($capacity, $chosen, $locations),
                $this->byNode($capacity, $chosen, $locations),
            ]),
        ];
    }

    /** @return Collection<int, Package> */
    private function packages(): Collection
    {
        return once(fn () => Package::query()->where('is_active', true)
            ->with(['placementGroups.nodes', 'placementGroups.storages', 'osTemplates:id'])
            ->orderBy('sort_order')->orderBy('name')->get());
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @param  Collection<int, Location>  $locations
     */
    private function byPackage(SellableCapacity $capacity, Collection $packages, Collection $locations): ReportTable
    {
        $rows = [];

        foreach ($packages as $package) {
            foreach ($locations as $location) {
                $total = $capacity->together($package, $capacity->nodesFor($package, $location));
                $rows[] = [
                    'package' => $package->name,
                    'location' => $location->name,
                    'sellable' => $total->count,
                    'limit' => __($total->limit->label()),
                    'nodes' => count(array_filter($total->perNode)),
                    'vcpu' => $package->cpu_cores,
                    'memory_mib' => $package->memory_mib,
                    'disk_mib' => $package->disk_mib,
                    'ipv4' => $package->ipv4_count,
                ];
            }
        }

        return new ReportTable(
            'packages',
            __('Sellable per package'),
            __('How many more servers of a package fit now, if only that package is sold: the packages share the same free room, so their numbers cannot be added up. Shared storages and IP pools count once.'),
            [
                new ReportColumn('package', __('Package')),
                new ReportColumn('location', __('Location')),
                new ReportColumn('sellable', __('More servers'), 'number'),
                new ReportColumn('limit', __('Limited by')),
                new ReportColumn('nodes', __('Nodes with room'), 'number'),
                new ReportColumn('vcpu', __('vCPU'), 'number'),
                new ReportColumn('memory_mib', __('Memory'), 'mib'),
                new ReportColumn('disk_mib', __('Disk'), 'mib'),
                new ReportColumn('ipv4', __('IPv4 addresses'), 'number'),
            ],
            $rows,
        );
    }

    /** @param Collection<int, Location> $locations */
    private function byArea(SellableCapacity $capacity, Package $package, Collection $locations): ReportTable
    {
        $rows = [];
        $row = fn (string $kind, string $name, string $location, int $nodes, SellableTotal $total) => [
            'kind' => $kind, 'name' => $name, 'location' => $location, 'nodes' => $nodes, 'sellable' => $total->count, 'limit' => __($total->limit->label()),
        ];
        $groups = PlacementGroup::query()->inScope()->whereIn('location_id', $locations->modelKeys())->with('nodes:id')->orderBy('name')->get();

        foreach ($locations as $location) {
            $nodes = $capacity->nodesFor($package, $location);
            $rows[] = $row(__('Location'), $location->name, $location->name, $nodes->count(), $capacity->together($package, $nodes));

            foreach ($nodes->groupBy('cluster_id') as $members) {
                $rows[] = $row(__('Cluster'), $members->firstOrFail()->cluster->name, $location->name, $members->count(), $capacity->together($package, $members));
            }

            foreach ($groups->where('location_id', $location->id) as $group) {
                // A package that names groups may use no other.
                if ($package->placementGroups->isNotEmpty() && ! $package->placementGroups->contains('id', $group->id)) {
                    continue;
                }

                $members = $nodes->filter(fn (Node $node) => $group->nodes->contains('id', $node->id))->values();
                $rows[] = $row(__('Placement group'), $group->name, $location->name, $members->count(), $capacity->together($package, $members));
            }
        }

        return new ReportTable(
            'areas',
            __('By location, cluster and placement group: :package', ['package' => $package->name]),
            __('Each row is counted on its own. Clusters of one location may share IP pools, so the location can hold fewer than its clusters together.'),
            [
                new ReportColumn('kind', __('Kind')),
                new ReportColumn('name', __('Name')),
                new ReportColumn('location', __('Location')),
                new ReportColumn('nodes', __('Nodes'), 'number'),
                new ReportColumn('sellable', __('More servers'), 'number'),
                new ReportColumn('limit', __('Limited by')),
            ],
            $rows,
        );
    }

    /** @param Collection<int, Location> $locations */
    private function byNode(SellableCapacity $capacity, Package $package, Collection $locations): ReportTable
    {
        $rows = [];

        foreach ($locations as $location) {
            foreach ($capacity->nodesFor($package, $location) as $node) {
                $sellable = $capacity->onNode($package, $node);
                $rows[] = [
                    'location' => $location->name,
                    'cluster' => $node->cluster->name,
                    'node' => $node->name,
                    'sellable' => $sellable->count,
                    'limit' => __($sellable->limit->label()),
                    'fits_cpu' => $sellable->fits['cpu'],
                    'fits_memory' => $sellable->fits['memory'],
                    'fits_disk' => $sellable->fits['disk'],
                    'fits_addresses' => $sellable->fits['addresses'],
                    'fits_slots' => $sellable->fits['slots'],
                ];
            }
        }

        return new ReportTable(
            'nodes',
            __('By node: :package', ['package' => $package->name]),
            __('What each node takes by itself, and how many servers each resource alone would allow. A dash means no limit.'),
            [
                new ReportColumn('location', __('Location')),
                new ReportColumn('cluster', __('Cluster')),
                new ReportColumn('node', __('Node')),
                new ReportColumn('sellable', __('More servers'), 'number'),
                new ReportColumn('limit', __('Limited by')),
                new ReportColumn('fits_cpu', __('By CPU'), 'number'),
                new ReportColumn('fits_memory', __('By memory'), 'number'),
                new ReportColumn('fits_disk', __('By storage'), 'number'),
                new ReportColumn('fits_addresses', __('By IP addresses'), 'number'),
                new ReportColumn('fits_slots', __('By server limit'), 'number'),
            ],
            $rows,
        );
    }
}
