<?php

namespace Database\Seeders;

use App\Models\SsoProvider;
use App\Models\User;
use Illuminate\Database\Seeder;

class SsoProviderSeeder extends Seeder
{
    public function run(): void
    {
        $configuration = config('services.identity');
        $complete = filled($configuration['openid_configuration'] ?? null)
            && filled($configuration['client_id'] ?? null)
            && filled($configuration['client_secret'] ?? null);

        if (! $complete && ! User::withTrashed()->whereNotNull('ex_id')->exists()) {
            return;
        }

        $provider = SsoProvider::query()->firstOrCreate(['legacy_key' => SsoProvider::IDENTITY], [
            'name' => 'EF Identity',
            'protocol' => SsoProvider::OIDC,
            'enabled' => $complete && config('app.identity_mode'),
            'configuration' => array_filter([
                'discovery_url' => $configuration['openid_configuration'] ?? null,
                'client_id' => $configuration['client_id'] ?? null,
                'client_secret' => $configuration['client_secret'] ?? null,
                'redirect_uri' => $configuration['redirect'] ?? null,
            ]),
        ]);

        (new SsoIdentitySeeder)->importIdentityAccounts($provider);
    }
}
