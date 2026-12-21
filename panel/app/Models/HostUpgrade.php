<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $uuid
 * @property int $user_id
 * @property string $target
 * @property string $plan
 * @property string $channel
 * @property int $confirmed_at
 * @property string $status
 * @property array<string, mixed>|null $observation
 */
class HostUpgrade extends Model
{
    protected function casts(): array
    {
        return ['confirmed_at' => 'integer', 'observation' => 'array'];
    }
}
