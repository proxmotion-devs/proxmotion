<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $storage_id
 * @property string $volume
 * @property string $status
 * @property-read Storage $storage
 */
#[Fillable(['storage_id', 'volume', 'status'])]
class ContainerArchive extends Model
{
    public const AVAILABLE = 'available';

    public const MISSING = 'missing';

    public const UNVERIFIED = 'unverified';

    public $timestamps = false;

    /** @return BelongsTo<Storage, $this> */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /** @return BelongsToMany<ContainerTemplate, $this> */
    public function templates(): BelongsToMany
    {
        return $this->belongsToMany(ContainerTemplate::class);
    }
}
