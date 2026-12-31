<?php

namespace Database\Factories;

use App\Models\ClubMemberAccount;
use App\Models\ClubMemberPasskey;
use Illuminate\Support\Str;
use Spatie\LaravelPasskeys\Database\Factories\PasskeyFactory;

/**
 * @extends PasskeyFactory<ClubMemberPasskey>
 */
class ClubMemberPasskeyFactory extends PasskeyFactory
{
    protected $model = ClubMemberPasskey::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $credential = $this->dummyPublicKeyCredentialSource();
        $credential->publicKeyCredentialId = Str::random(48);

        return [
            'authenticatable_id' => ClubMemberAccount::factory(),
            'name' => fake()->word(),
            'data' => $credential,
        ];
    }
}
