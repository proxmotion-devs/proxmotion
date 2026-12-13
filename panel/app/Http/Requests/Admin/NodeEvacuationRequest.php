<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Node;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class NodeEvacuationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Node $node */
        $node = $this->route('node');

        return [
            // Another node of the same cluster: moves to other clusters stay one by one.
            'target_node' => ['required', 'uuid', Rule::exists('nodes', 'uuid')->where('cluster_id', $node->cluster_id)->whereNot('id', $node->id)->whereNull('deleted_at')],
            'storage' => ['nullable', 'string', 'max:100'],
            'servers' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'servers.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'routed_confirmed' => ['boolean'],
            'maintenance' => ['boolean'],
        ];
    }

    /**
     * @return list<string>
     */
    public function serverUuids(): array
    {
        /** @var list<string> $uuids */
        $uuids = $this->validated('servers');

        return array_map(strtolower(...), $uuids);
    }
}
