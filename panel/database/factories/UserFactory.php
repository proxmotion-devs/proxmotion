<?php

namespace Database\Factories;

use App\Enums\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            // An Owner, as every administrator was before roles (docs/adr/0067).
            // Tests of limited access use withoutRole() or withPermissions().
            'role_id' => static fn (): int => self::ownerRoleId(),
            'scope_all' => true,
        ];
    }

    /**
     * A user without a role: what Administrators → New creates.
     */
    public function withoutRole(): static
    {
        return $this->state(fn (): array => ['role_id' => null, 'scope_all' => false]);
    }

    /**
     * A user whose role holds exactly these permissions, with an unrestricted scope.
     *
     * @param  list<Permission|string>  $permissions
     */
    public function withPermissions(array $permissions): static
    {
        return $this->state(fn (): array => [
            'role_id' => Role::factory()->with($permissions)->create()->id,
            'scope_all' => true,
        ]);
    }

    private static function ownerRoleId(): int
    {
        Role::ensureBuiltIn();

        return Role::owner()->id;
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
