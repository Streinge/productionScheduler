<?php

namespace Database\Factories;

use App\Enums\RoleCode;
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
            'login' => fake()->unique()->userName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Пользователь с ролью; недостающая роль заводится на лету.
     */
    public function role(RoleCode $code): static
    {
        return $this->state(fn () => [
            'role_id' => Role::firstOrCreate(
                ['code' => $code],
                ['name' => $code->label()]
            )->id
        ]);
    }

    public function planner(): static
    {
        return $this->role(RoleCode::HeadOfProduction);
    }

    public function manager(): static
    {
        return $this->role(RoleCode::Manager);
    }

    public function salesHead(): static
    {
        return $this->role(RoleCode::SalesHead);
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
