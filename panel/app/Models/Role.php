<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\BuiltInRoles;
use App\Enums\Permission;
use App\Models\Concerns\HasPublicUuid;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A named set of permissions administrators are given (docs/adr/0067 §1.2).
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string|null $description
 * @property list<string> $permissions Permission values; ignored for the Owner role
 * @property bool $is_system
 * @property bool $is_owner
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'description'])]
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory, HasPublicUuid;

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_system' => 'boolean',
            'is_owner' => 'boolean',
        ];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * What the role grants: every permission for Owner.
     *
     * @return list<Permission>
     */
    public function grants(): array
    {
        return $this->is_owner ? Permission::cases() : Permission::fromValues($this->permissions ?? []);
    }

    public static function owner(): self
    {
        return self::query()->where('is_owner', true)->firstOrFail();
    }

    public static function named(string $name): self
    {
        return self::query()->where('name', $name)->firstOrFail();
    }

    /**
     * Creates the built-in roles that are missing (the migration, and tests).
     */
    public static function ensureBuiltIn(): void
    {
        foreach (BuiltInRoles::all() as $name => $role) {
            if (self::query()->where('name', $name)->exists()) {
                continue;
            }
            $model = new self;
            $model->forceFill([
                'name' => $name,
                'description' => $role['description'],
                'permissions' => array_map(fn (Permission $p): string => $p->value, $role['permissions']),
                'is_system' => true,
                'is_owner' => $role['owner'],
            ])->save();
        }
    }
}
