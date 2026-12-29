<?php

declare(strict_types=1);

namespace App\Domain\Energy;

use App\Models\AuditLog;
use App\Models\EnergyTariff;
use App\Models\Location;
use App\Models\Node;
use App\Models\User;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Tariffs
{
    /** @var array<int, list<EnergyTariff>> */
    private array $nodes = [];

    /** @var array<int, list<EnergyTariff>> */
    private array $locations = [];

    /** Load once for the entire inventory, newest first. */
    public function __construct()
    {
        foreach (EnergyTariff::query()->inScope()->orderByDesc('starts_at')->get() as $rate) {
            if ($rate->node_id !== null) {
                $this->nodes[$rate->node_id][] = $rate;
            } elseif ($rate->location_id !== null) {
                $this->locations[$rate->location_id][] = $rate;
            }
        }
    }

    public function at(?int $node, ?int $location, int $time): ?EnergyTariff
    {
        foreach ([$this->nodes[$node ?? 0] ?? [], $this->locations[$location ?? 0] ?? []] as $history) {
            foreach ($history as $rate) {
                if ($rate->starts_at->getTimestamp() <= $time) {
                    return $rate;
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function editor(): array
    {
        $targets = [];
        foreach (Location::query()->inScope()->orderBy('name')->get(['id', 'name', 'uuid']) as $location) {
            $targets['l'.$location->id] = ['value' => 'location:'.$location->uuid, 'label' => __('Location').' · '.$location->name];
        }
        foreach (Node::query()->inScope()->with('cluster:id,name')->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id']) as $node) {
            $targets['n'.$node->id] = ['value' => 'node:'.$node->uuid, 'label' => __('Node')." · {$node->name} ({$node->cluster->name})"];
        }

        return [
            'targets' => array_values($targets),
            'tariffs' => EnergyTariff::query()->inScope()->orderByDesc('starts_at')->orderByDesc('id')
                ->paginate(25, ['*'], 'rates')->withQueryString()->through(function (EnergyTariff $rate) use ($targets): array {
                    $target = $targets[$rate->node_id === null ? 'l'.$rate->location_id : 'n'.$rate->node_id] ?? null;

                    return self::fields($rate) + [
                        'target' => $target['value'] ?? '', 'name' => $target['label'] ?? __('Removed node'),
                        'applied' => $rate->starts_at->lte(now()),
                    ];
                }),
        ];
    }

    /**
     * A rate belongs to the same target throughout its life. Lock the target
     * before checking a date so concurrent saves cannot both claim it.
     *
     * @param  array<string, mixed>|null  $data  null deletes the rate
     */
    public static function change(User $user, ?EnergyTariff $rate, ?array $data, bool $confirmed, ?string $ip): void
    {
        abort_if($rate === null && $data === null, 404);
        DB::transaction(function () use ($user, $rate, $data, $confirmed, $ip): void {
            if ($rate !== null) {
                $rate = EnergyTariff::query()->inScope()->lockForUpdate()->findOrFail($rate->id);
                $target = $rate->node_id === null
                    ? Location::query()->inScope()->lockForUpdate()->findOrFail($rate->location_id)
                    : Node::withTrashed()->inScope()->lockForUpdate()->findOrFail($rate->node_id);
            } else {
                [$type, $uuid] = explode(':', (string) ($data['target'] ?? ''), 2);
                $target = $type === 'node'
                    ? Node::query()->inScope()->where('uuid', $uuid)->lockForUpdate()->firstOrFail()
                    : Location::query()->inScope()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            }
            $before = $rate === null ? null : self::fields($rate);
            $column = $target instanceof Node ? 'node_id' : 'location_id';
            $starts = $rate?->starts_at;
            $zone = $rate?->timezone;
            if ($data !== null && $data['valid_from'] !== $rate?->valid_from) {
                $zone = PanelTime::zone();
                $starts = CarbonImmutable::parse($data['valid_from'], $zone)->startOfDay()->utc();
            }
            if ($rate !== null && ! $confirmed && ($rate->starts_at->lte(now()) || $starts?->lte(now()))) {
                throw ValidationException::withMessages(['confirm' => __('Confirm the change to past costs.')]);
            }
            if ($data === null) {
                $rate->delete();
                $action = 'energy.tariff_deleted';
            } else {
                if (EnergyTariff::query()->inScope()->where($column, $target->id)->where('valid_from', $data['valid_from'])
                    ->when($rate !== null, fn ($q) => $q->whereKeyNot($rate?->id))->exists()) {
                    throw ValidationException::withMessages(['valid_from' => __('A tariff already starts on that date.')]);
                }
                $action = $rate === null ? 'energy.tariff_added' : 'energy.tariff_updated';
                $rate ??= new EnergyTariff;
                $rate->forceFill([
                    $column => $target->id, 'starts_at' => $starts, 'timezone' => $zone, 'valid_from' => $data['valid_from'],
                    'currency' => $data['currency'], 'price' => (string) $data['price'], 'vat' => (string) $data['vat'],
                    'inclusive' => $data['inclusive'], 'billing_day' => $data['billing_day'],
                ])->save();
            }
            AuditLog::record($action, $user, $target, ['before' => $before, 'after' => $data === null ? null : self::fields($rate)], $ip);
        }, 3);
    }

    /** @return array<string, mixed> */
    private static function fields(EnergyTariff $rate): array
    {
        return $rate->only(['uuid', 'valid_from', 'timezone', 'currency', 'price', 'vat', 'inclusive', 'billing_day']);
    }
}
