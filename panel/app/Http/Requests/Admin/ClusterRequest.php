<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\PlacementGroup;
use App\Models\ServerMove;
use App\Rules\Host;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ClusterRequest extends FormRequest
{
    /**
     * Proxmox API token IDs look like "user@realm!tokenname".
     */
    private const TOKEN_ID = '/^[^\s@!]+@[^\s@!]+![A-Za-z][A-Za-z0-9._-]*$/';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $creating = ! $this->route('cluster') instanceof Cluster;

        return [
            'location' => ['required', 'string', Rule::exists('locations', 'uuid')],
            'name' => ['required', 'string', 'max:100'],
            'hosts' => ['required', 'array', 'min:1', 'max:8'],
            'hosts.*' => ['required', 'string', 'distinct', new Host],
            'port' => ['required', 'integer', 'between:1,65535'],
            'token_id' => ['required', 'string', 'max:128', 'regex:'.self::TOKEN_ID],
            // Leave empty when editing to keep the stored secret.
            'token_secret' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'verify_tls' => ['required', 'boolean'],
            // Proxmox pool IDs: letters, digits, dashes and underscores.
            'resource_pool' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_-]*$/'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * A cluster's servers keep the location they were created in: its IP pools, its
     * hostname template and the lock their VMIDs and addresses are reserved under. While
     * any server that is not terminated, or a move that is not settled, belongs to the
     * cluster, its location stays; its servers are moved instead (docs/adr/0037).
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $cluster = $this->route('cluster');

            if (! $cluster instanceof Cluster || $validator->errors()->has('location')
                || $cluster->location->uuid === $this->string('location')->toString()) {
                return;
            }

            if (($error = self::locationChangeError($cluster)) !== null) {
                $validator->errors()->add('location', $error);
            }
        }];
    }

    public static function locationChangeError(Cluster $cluster): ?string
    {
        $servers = $cluster->servers()->where('status', '!=', ServerStatus::Terminated)->count();

        if ($servers > 0) {
            return __(':count servers of this cluster are in its location. Move them before you change it.', ['count' => (string) $servers]);
        }

        $moves = ServerMove::query()
            ->where(fn ($query) => $query->where('source_cluster_id', $cluster->id)->orWhere('target_cluster_id', $cluster->id))
            ->where(fn ($query) => $query->whereIn('status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhereNotNull('settling_at')
                ->orWhere(fn ($moved) => $moved->whereNotNull('migrated_at')->whereNull('recorded_at')))
            ->exists();

        if ($moves) {
            return __('A server move from or to this cluster is not finished. Change its location once it is.');
        }

        if (PlacementGroup::query()->whereHas('nodes', fn ($query) => $query->where('cluster_id', $cluster->id))->exists()) {
            return __('Remove the nodes of this cluster from placement groups before changing its location.');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function clusterData(): array
    {
        $data = $this->safe()->except(['location', 'token_secret']);
        $data['location_id'] = Location::query()->inScope()->where('uuid', $this->string('location'))->value('id') ?? abort(404);
        $data['hosts'] = array_values($this->array('hosts'));
        $data['resource_pool'] = $this->filled('resource_pool') ? $this->string('resource_pool')->toString() : null;

        if ($this->filled('token_secret')) {
            $data['token_secret'] = $this->string('token_secret')->toString();
        }

        return $data;
    }
}
