<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property int $operating_system_version_id
 * @property bool $is_active
 * @property-read OperatingSystemVersion $osVersion
 */
#[Fillable(['name', 'operating_system_version_id', 'is_active'])]
class ContainerTemplate extends Model
{
    use HasPublicUuid;

    /** @return BelongsToMany<ContainerArchive, $this> */
    public function archives(): BelongsToMany
    {
        return $this->belongsToMany(ContainerArchive::class);
    }

    /** @return BelongsTo<OperatingSystemVersion, $this> */
    public function osVersion(): BelongsTo
    {
        return $this->belongsTo(OperatingSystemVersion::class, 'operating_system_version_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
