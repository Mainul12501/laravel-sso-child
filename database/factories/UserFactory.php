<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_user_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'sso_access_token' => encrypt(Str::random(80)),
            'token_expires_at' => now()->addDays(30),
            'global_roles' => [],
            'subscription_tier' => null,
            'last_synced_at' => now(),
        ];
    }
}
