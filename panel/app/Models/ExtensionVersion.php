<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Extensions\ExtensionManifest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One installed version of an extension with its signed package.
 *
 * @property int $id
 * @property int $extension_id
 * @property string $version
 * @property string $digest
 * @property string $manifest
 * @property list<string> $languages
 * @property int $size
 * @property string $package base64; leave it out of lists
 * @property int|null $installed_by
 * @property Carbon|null $created_at
 * @property-read Extension $extension
 * @property-read User|null $installer
 */
class ExtensionVersion extends Model
{
    /** Every column but the package, which can be several megabytes. */
    public const array LISTED = ['id', 'extension_id', 'version', 'digest', 'manifest', 'languages', 'size', 'installed_by', 'created_at'];

    protected $hidden = ['package'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['languages' => 'array', 'size' => 'integer'];
    }

    /** @return BelongsTo<Extension, $this> */
    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }

    /** @return BelongsTo<User, $this> */
    public function installer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'installed_by');
    }

    public function parsedManifest(): ExtensionManifest
    {
        return ExtensionManifest::parse($this->manifest);
    }
}
