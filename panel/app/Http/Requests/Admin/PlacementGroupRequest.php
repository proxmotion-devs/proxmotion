<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Location;
use App\Models\Node;
use App\Models\Storage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A placement group (docs/adr/0020): its nodes must belong to clusters of
 * its location, its storages to its nodes and take VM disks.
 */
class PlacementGroupRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'location' => ['required', 'string', Rule::exists('locations', 'uuid')],
            'node_ids' => ['required', 'array', 'min:1'],
            'node_ids.*' => ['integer', 'distinct'],
            // Empty: each node's storages marked "use for servers".
            'storage_ids' => ['array'],
            'storage_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $location = $this->location();
            $nodeIds = array_values(array_unique($this->nodeIds()));
            // Nodes outside the administrator's scope look like missing ones (docs/adr/0067 §2.5).
            $validNodes = Node::query()->inScope()->whereIn('id', $nodeIds)
                ->whereHas('cluster', fn ($query) => $query->where('location_id', $location->id))
                ->count();

            if ($validNodes !== count($nodeIds)) {
                $validator->errors()->add('node_ids', __('Choose only nodes of clusters in this location.'));
            }

            $storageIds = array_values(array_unique($this->storageIds()));
            $storages = Storage::query()->whereIn('id', $storageIds)->get();

            if ($storages->count() !== count($storageIds)
                || $storages->contains(fn (Storage $storage) => ! in_array($storage->node_id, $nodeIds, true) || ! $storage->supportsVmDisks())) {
                $validator->errors()->add('storage_ids', __('Choose only storages of the chosen nodes that take VM disks.'));
            }
        }];
    }

    public function location(): Location
    {
        return Location::query()->inScope()->where('uuid', $this->string('location'))->firstOrFail();
    }

    /**
     * @return list<int>
     */
    public function nodeIds(): array
    {
        return array_values(array_map('intval', $this->array('node_ids')));
    }

    /**
     * @return list<int>
     */
    public function storageIds(): array
    {
        return array_values(array_map('intval', $this->array('storage_ids')));
    }

    /**
     * @return array<string, mixed>
     */
    public function groupData(): array
    {
        return [
            'name' => $this->string('name')->trim()->toString(),
            'description' => $this->filled('description') ? $this->string('description')->trim()->toString() : null,
            'location_id' => $this->location()->id,
        ];
    }
}
