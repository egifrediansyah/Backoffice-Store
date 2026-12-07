<?php

namespace Database\Factories;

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
            'role' => User::ROLE_OWNER,
            'permissions' => array_keys(User::AVAILABLE_PERMISSIONS),
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Create a non-owner user with a specific role and permission list.
     *
     * @param  array<int, string>|null  $permissions
     */
    public function withRole(string $role, ?array $permissions = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => $role,
            'permissions' => $permissions ?? (User::ROLE_PRESETS[$role] ?? []),
            'is_active' => true,
        ]);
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
}
