<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A key extensions are signed with, and whether an Owner trusts it
 * (docs/adr/0109 §10). Only Domain/Extensions/Publishers writes it.
 *
 * @property int $id
 * @property string $name
 * @property string $public_key
 * @property Carbon|null $trusted_at
 * @property int|null $trusted_by
 * @property Carbon|null $withdrawn_at
 * @property-read User|null $truster
 */
class ExtensionPublisher extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['trusted_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function truster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trusted_by');
    }
}
