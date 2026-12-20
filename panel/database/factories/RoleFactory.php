<?php

namespace Database\Factories;

use App\Enums\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->jobTitle(),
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
