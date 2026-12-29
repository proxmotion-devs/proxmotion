<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Infrastructure\Distributions;
use App\Enums\KernelFamily;
use App\Enums\OsPlatform;
use App\Models\Concerns\HasOsIcon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An operating system administrators offer OS templates of ("Ubuntu"), with
 * the versions they add (docs/adr/0026). The kernel family determines the
 * guest script defaults and LXC eligibility. The platform serves existing VM integrations.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property OsPlatform $platform
 * @property KernelFamily $kernel_family
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, OperatingSystemVersion> $versions
 */
#[Fillable(['name', 'kernel_family', 'sort_order', 'icon_source', 'icon_value'])]
class OperatingSystem extends Model
{
    use HasOsIcon;

    protected static function booted(): void
    {
        static::creating(function (OperatingSystem $system) {
            $system->slug ??= self::freeSlug($system->name);
        });
        static::saving(function (OperatingSystem $system) {
            $system->platform = $system->kernel_family->vmPlatform();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => OsPlatform::class,
            'kernel_family' => KernelFamily::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<OperatingSystemVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(OperatingSystemVersion::class);
    }

    public function supportsContainers(): bool
    {
        return $this->kernel_family === KernelFamily::Linux;
    }

    /**
     * "Ubuntu" → ubuntu; a well-known distribution gets its os-release ID
     * ("Rocky Linux" → rocky), so templates copy the family it has, other names
     * a slug ("My OS" → my-os). A number is added when it is taken.
     */
    public static function freeSlug(string $name): string
    {
        $base = Distributions::idForName($name) ?? (Str::limit(Str::slug($name), 28, '') ?: 'os');
        $slug = $base;

        for ($n = 2; self::query()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
