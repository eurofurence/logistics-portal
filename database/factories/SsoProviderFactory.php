<?php

namespace Database\Factories;

use App\Models\SsoProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SsoProvider>
 */
class SsoProviderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'protocol' => SsoProvider::OIDC,
            'configuration' => [
                'discovery_url' => 'https://8.8.8.8/.well-known/openid-configuration',
                'client_id' => 'portal',
                'client_secret' => fake()->sha256(),
            ],
        ];
    }
}
