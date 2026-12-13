<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An item of the dashboard's "Needs attention" one administrator ignores,
 * as long as what it counts stays the same (App\Domain\Dashboard\Attention).
 *
 * @property int $id
 * @property int $user_id
 * @property string $item
 * @property string $signature
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DashboardDismissal extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
