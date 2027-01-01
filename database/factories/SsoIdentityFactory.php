<?php

namespace Database\Factories;

use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SsoIdentity>
 */
class SsoIdentityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sso_provider_id' => SsoProvider::factory(),
            'user_id' => User::factory(),
            'subject_hash' => fake()->sha256(),
        ];
    }
}
