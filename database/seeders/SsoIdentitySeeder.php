<?php

namespace Database\Seeders;

use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use Illuminate\Database\Seeder;

class SsoIdentitySeeder extends Seeder
{
    public function run(): void
    {
        $provider = SsoProvider::query()->where('legacy_key', SsoProvider::IDENTITY)->first();

        if ($provider) {
            $this->importIdentityAccounts($provider);
        }
    }

    public function importIdentityAccounts(SsoProvider $provider): void
    {
        User::withTrashed()->whereNotNull('ex_id')->select(['id', 'ex_id'])->chunkById(500, function ($users) use ($provider): void {
            $identities = $users->map(fn (User $user): array => [
                'sso_provider_id' => $provider->id,
                'user_id' => $user->id,
                'subject_hash' => hash('sha256', $user->ex_id),
                'created_at' => now(),
                'updated_at' => now(),
            ])->all();

            SsoIdentity::query()->insertOrIgnore($identities);
        });
    }
}
