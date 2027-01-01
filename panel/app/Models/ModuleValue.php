<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $extension_id
 * @property string $key
 * @property string $key_hash
 * @property string $value
 * @property int $bytes
 */
class ModuleValue extends Model
{
    public $timestamps = false;

    protected $hidden = ['value'];
}
