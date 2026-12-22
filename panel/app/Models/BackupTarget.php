<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BackupTargetType;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property bool $customers
 * @property bool $is_active
 * @property BackupTargetType $type
 * @property array<string,mixed> $config
 * @property int|null $retention_days
 */
class BackupTarget extends Model
{
    use HasPublicUuid;

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return ['type' => BackupTargetType::class, 'config' => 'encrypted:array', 'customers' => 'boolean', 'is_active' => 'boolean', 'retention_days' => 'integer'];
    }

    /** @return Builder<self> */
    public static function available(?Server $customer = null): Builder
    {
        $query = self::query()->where('is_active', true);
        if ($customer !== null) {
            $query->where('customers', true)->whereIn('uuid', $customer->package->backup_targets ?? []);
        }

        return $query;
    }

    /** @return array{id:string,name:string} */
    public function label(): array
    {
        return ['id' => $this->uuid, 'name' => $this->name];
    }
}
