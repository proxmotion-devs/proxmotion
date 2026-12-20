<?php

namespace Database\Factories;

use App\Enums\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    public function definition(): array
    {
        return [
            // Job titles run out across many roles in one test; a suffix keeps names unique.
            'name' => fake()->jobTitle().' '.Str::lower(Str::random(8)),
            'description' => null,
            'permissions' => [],
            'is_system' => false,
            'is_owner' => false,
        ];
    }

    /**
     * @param  list<Permission|string>  $permissions
     */
    public function with(array $permissions): static
    {
        return $this->state(fn (): array => [
            'permissions' => array_map(fn (Permission|string $p): string => $p instanceof Permission ? $p->value : $p, $permissions),
        ]);
    }
}
