<?php

use App\Filament\Admin\Pages\ManageLogin;
use App\Filament\Admin\Pages\ManageSsoProviders;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Models\LoginMethod;
use App\Models\Permission;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Models\Whitelist;
use App\Services\OpenIdConnect;
use App\Services\SsoAccounts;
use App\Services\SsoException;
use App\Settings\LoginSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Firebase\JWT\JWT;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OneLogin\Saml2\Utils;

function ssoQuery(TestResponse $response): array
{
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY) ?? '', $query);

    return $query;
}

function ssoFakeOidc(array $claims): void
{
    test()->mock(OpenIdConnect::class, function ($mock) use ($claims): void {
        $mock->shouldReceive('start')->andReturnUsing(fn (SsoProvider $provider, string $state): array => [
            'url' => 'https://example.test/login?state='.$state,
            'metadata' => ['issuer' => 'https://example.test'],
        ]);
        $mock->shouldReceive('complete')->andReturn($claims);
    });
}

function ssoAdmin(): User
{
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findOrCreate('manage-sso-providers', 'web'));

    return $admin;
}

function ssoIdentityProvider(?string $callback): SsoProvider
{
    $provider = SsoProvider::query()->firstOrNew(['legacy_key' => SsoProvider::IDENTITY]);
    $provider->fill([
        'name' => 'EF Identity',
        'protocol' => SsoProvider::OIDC,
        'enabled' => true,
        'configuration' => [
            'discovery_url' => 'https://8.8.8.8/.well-known/openid-configuration',
            'client_id' => 'portal',
            'client_secret' => 'identity-test-secret',
            'redirect_uri' => $callback,
        ],
    ])->save();

    return $provider;
}

function ssoKeyMaterial(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);
    $csr = openssl_csr_new(['commonName' => 'SSO test'], $key);
    $certificate = openssl_csr_sign($csr, null, $key, 1);
    openssl_x509_export($certificate, $certificatePem);

    return [$privateKey, $certificatePem, openssl_pkey_get_details($key)['rsa']];
}

beforeEach(function (): void {
    LoginSettings::fake(['whitelist_active' => false, 'two_factor_enabled' => false, 'passkeys_enabled' => false]);
});

test('the login panel lists only enabled providers', function (): void {
    $enabled = SsoProvider::factory()->create(['enabled' => true, 'name' => 'Enabled Provider']);
    $enabled->update(['configuration' => [...$enabled->configuration, 'icon' => 'heroicon-o-globe-alt']]);
    $fallback = SsoProvider::factory()->create(['enabled' => true, 'name' => 'Default Icon Provider']);
    SsoProvider::factory()->create(['name' => 'Disabled Provider']);
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->get('/')->assertRedirect('/app/login');

    $providerIconPath = (string) simplexml_load_string(svg('heroicon-o-globe-alt')->toHtml())->path['d'];
    $defaultIconPath = (string) simplexml_load_string(svg('heroicon-o-cursor-arrow-rays')->toHtml())->path['d'];

    Livewire::test(Login::class)->assertSee($enabled->name)->assertSee($providerIconPath)
        ->assertSee($fallback->name)->assertSee($defaultIconPath)->assertDontSee('Disabled Provider');

    $this->actingAs(User::factory()->create());
    Livewire::test(EditProfile::class)->assertSee($enabled->name)->assertSee($providerIconPath)
        ->assertSee($fallback->name)->assertSee($defaultIconPath);
});

test('an administrator can create and edit providers without exposing their saved secret', function (): void {
    $this->actingAs(ssoAdmin());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $page = Livewire::test(ManageSsoProviders::class)
        ->mountTableAction('createProvider')
        ->set('mountedActions.0.data.name', 'Example IDP')
        ->set('mountedActions.0.data.icon', 'heroicon-o-shield-check')
        ->set('mountedActions.0.data.protocol', SsoProvider::OIDC)
        ->set('mountedActions.0.data.discovery_url', 'https://example.test/.well-known/openid-configuration')
        ->set('mountedActions.0.data.client_id', 'portal')
        ->set('mountedActions.0.data.client_secret', 'test-secret')
        ->set('mountedActions.0.data.external_id_attribute', 'employee_id')
        ->set('mountedActions.0.data.email_attribute', 'work_email')
        ->set('mountedActions.0.data.email_verified_attribute', 'work_email_verified')
        ->set('mountedActions.0.data.name_attribute', 'display_name')
        ->set('mountedActions.0.data.avatar_attribute', 'photo_url')
        ->set('mountedActions.0.data.groups_attribute', 'team_ids')
        ->callMountedTableAction()->assertHasNoErrors();

    $provider = SsoProvider::query()->where('name', 'Example IDP')->sole();
    expect($provider->enabled)->toBeFalse()
        ->and($provider->configuration)->toMatchArray([
            'icon' => 'heroicon-o-shield-check',
            'external_id_attribute' => 'employee_id',
            'email_attribute' => 'work_email',
            'email_verified_attribute' => 'work_email_verified',
            'name_attribute' => 'display_name',
            'avatar_attribute' => 'photo_url',
            'groups_attribute' => 'team_ids',
        ])
        ->and($provider->configuration['client_secret'])->toBe('test-secret')
        ->and($provider->getRawOriginal('configuration'))->not->toContain('test-secret');

    $page->mountTableAction('editProvider', $provider)->assertDontSee('test-secret')
        ->assertSet('mountedActions.0.data.icon', 'heroicon-o-shield-check')
        ->set('mountedActions.0.data.icon', 'https://example.test/custom.svg')
        ->callMountedTableAction()->assertHasErrors(['mountedActions.0.data.icon'])
        ->set('mountedActions.0.data.icon', null)
        ->set('mountedActions.0.data.name', 'Renamed Provider')
        ->set('mountedActions.0.data.client_secret', null)
        ->callMountedTableAction()->assertHasNoErrors()
        ->callTableAction('enableProvider', $provider)
        ->callTableAction('disableProvider', $provider);

    expect($provider->refresh()->name)->toBe('Renamed Provider')
        ->and($provider->displayIcon())->toBe(SsoProvider::DEFAULT_ICON)
        ->and($provider->configuration['client_secret'])->toBe('test-secret')
        ->and($provider->enabled)->toBeFalse();
});

test('the login-settings permission alone cannot manage or test providers', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findOrCreate('access-login-settings', 'web'));
    $provider = SsoProvider::factory()->create();
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ManageLogin::class)->assertDontSee($provider->name);
    Livewire::test(ManageSsoProviders::class)->assertForbidden();
    $this->get(URL::temporarySignedRoute('sso.test', now()->addMinute(), $provider))->assertForbidden();
});

test('an administrator can correct or reset the EF Identity callback URL', function (): void {
    config(['app.url' => 'https://portal.example.test']);
    $provider = ssoIdentityProvider('/auth/callback');
    $this->actingAs(ssoAdmin());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $page = Livewire::test(ManageSsoProviders::class)
        ->mountTableAction('editProvider', $provider)
        ->set('mountedActions.0.data.redirect_uri', 'https://portal.example.test/auth/callback#fragment')
        ->callMountedTableAction()->assertHasErrors(['mountedActions.0.data.redirect_uri'])
        ->set('mountedActions.0.data.redirect_uri', 'https://example.test/auth/callback')
        ->callMountedTableAction()->assertHasNoErrors();

    expect($provider->refresh()->callbackUrl())->toBe('https://example.test/auth/callback')
        ->and($provider->configuration['client_secret'])->toBe('identity-test-secret');

    $page->mountTableAction('editProvider', $provider)
        ->set('mountedActions.0.data.redirect_uri', null)
        ->callMountedTableAction()->assertHasNoErrors();

    expect($provider->refresh()->callbackUrl())->toBe('https://portal.example.test/auth/callback');
});

test('EF Identity sends the same absolute callback in authorization and token requests', function (?string $stored, string $expected): void {
    config(['app.url' => 'https://portal.example.test/']);
    ssoIdentityProvider($stored);
    $issuer = 'https://8.8.8.8';
    Http::preventStrayRequests();
    Http::fake([
        $issuer.'/.well-known/openid-configuration' => Http::response([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/authorize',
            'token_endpoint' => $issuer.'/token',
            'jwks_uri' => $issuer.'/jwks',
        ]),
        $issuer.'/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $query = ssoQuery($this->get('/app/oauth/identity')->assertRedirect());
    expect($query['redirect_uri'])->toBe($expected);

    $this->get(route('auth.login.callback', ['state' => $query['state'], 'code' => 'test-code']))->assertRedirect();
    Http::assertSent(fn ($request): bool => $request->url() === $issuer.'/token' && $request['redirect_uri'] === $expected);
})->with([
    'imported relative callback' => ['/auth/callback', 'https://portal.example.test/auth/callback'],
    'explicit absolute callback' => ['https://example.test/auth/callback', 'https://example.test/auth/callback'],
    'default callback' => [null, 'https://portal.example.test/auth/callback'],
]);

test('a real OIDC callback checks the signed token, PKCE and nonce before using mapped profile claims', function (bool $validNonce, bool $matchingProfile, bool $verifiedMappedEmail, bool $userInfoAvailable = true): void {
    [$privateKey, , $rsa] = ssoKeyMaterial();
    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $provider->update(['configuration' => array_replace($provider->configuration, [
        'external_id_attribute' => 'employee_id',
        'email_attribute' => 'work_email',
        'email_verified_attribute' => 'work_email_verified',
        'name_attribute' => 'display_name',
        'avatar_attribute' => 'photo_url',
        ...($userInfoAvailable ? ['groups_attribute' => 'team_ids'] : []),
    ])]);
    $subject = 'stable-id';
    $issuer = 'https://8.8.8.8';
    $authQuery = [];

    Http::preventStrayRequests();
    Http::fake([
        $issuer.'/.well-known/openid-configuration' => Http::response([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/authorize',
            'token_endpoint' => $issuer.'/token',
            'jwks_uri' => $issuer.'/jwks',
            'userinfo_endpoint' => $issuer.'/userinfo',
        ]),
        $issuer.'/token' => function () use (&$authQuery, $privateKey, $issuer, $subject, $validNonce, $userInfoAvailable) {
            return Http::response(['access_token' => 'test-access-token', 'id_token' => JWT::encode([
                'iss' => $issuer,
                'aud' => 'portal',
                'sub' => $subject,
                'exp' => time() + 120,
                'iat' => time(),
                'nonce' => $validNonce ? $authQuery['nonce'] : 'wrong-nonce',
                'email' => 'personal@example.test',
                'email_verified' => true,
                'work_email' => 'oidc@example.test',
                'display_name' => 'Token Display Name',
                'groups' => ['default-team'],
                ...($userInfoAvailable ? [] : ['work_email_verified' => true]),
            ], $privateKey, 'RS256', 'fixture')]);
        },
        $issuer.'/userinfo' => $userInfoAvailable ? Http::response([
            'sub' => $matchingProfile ? $subject : 'unrelated-user',
            'employee_id' => 12345,
            'display_name' => 'Mapped SSO User',
            'photo_url' => 'https://images.example.test/oidc.png',
            'team_ids' => ['warehouse', 'dispatch', 'warehouse', 42, ['unexpected' => 'object']],
            'work_email_verified' => true,
            ...($verifiedMappedEmail ? ['work_email' => 'oidc@example.test'] : []),
        ]) : Http::response(status: 503),
        $issuer.'/jwks' => Http::response(['keys' => [[
            'kty' => 'RSA',
            'kid' => 'fixture',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]]),
    ]);

    $authQuery = ssoQuery($this->get(route('sso.login', [$provider, 'app']))->assertRedirect());
    $callback = route('sso.oidc.callback', [$provider, 'state' => $authQuery['state'], 'code' => 'test-code']);
    $response = $this->get($callback);

    Http::assertSent(fn ($request): bool => $request->url() === $issuer.'/token'
        && $request['code'] === 'test-code'
        && JWT::urlsafeB64Encode(hash('sha256', $request['code_verifier'], true)) === $authQuery['code_challenge']);

    if ($validNonce && $matchingProfile && $verifiedMappedEmail) {
        $response->assertRedirectToRoute('filament.app.pages.dashboard');
        $user = User::query()->where('email', 'oidc@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        expect($user->last_login_method)->toBe(LoginMethod::Sso)
            ->and($user->last_login_sso_provider_id)->toBe($provider->id);
        $this->assertDatabaseHas('sso_identities', ['user_id' => $user->id, 'subject_hash' => hash('sha256', $subject)]);
        $connection = $user->ssoIdentities()->sole();
        expect($user->name)->toBe($userInfoAvailable ? 'Mapped SSO User' : 'Token Display Name')
            ->and($user->getFilamentAvatarUrl())->toBe($userInfoAvailable ? 'https://images.example.test/oidc.png' : null)
            ->and($connection->profile)->toMatchArray([
                'external_id' => $userInfoAvailable ? '12345' : null,
                'email' => 'oidc@example.test',
                'groups' => $userInfoAvailable ? ['warehouse', 'dispatch', '42'] : ['default-team'],
            ])
            ->and($connection->getRawOriginal('profile'))->not->toContain('oidc@example.test');
        $this->post(route('filament.app.auth.logout'))->assertRedirectToRoute('filament.app.auth.login');
    } else {
        $response->assertRedirectToRoute('filament.app.auth.login');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'oidc@example.test']);
    }

    $this->get($callback)->assertStatus(400);
})->with([
    'valid' => [true, true, true],
    'invalid nonce' => [false, true, true],
    'mismatched UserInfo subject' => [true, false, true],
    'verification without an email from the same source' => [true, true, false],
    'optional UserInfo unavailable' => [true, true, true, false],
]);

test('provider state is isolated and a disable takes effect during an authentication round', function (): void {
    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $other = SsoProvider::factory()->create(['enabled' => true]);
    $this->mock(OpenIdConnect::class)->shouldReceive('start')->once()->andReturnUsing(fn (SsoProvider $provider, string $state): array => [
        'url' => 'https://example.test/login?state='.$state,
        'metadata' => ['issuer' => 'https://example.test'],
    ]);
    $query = ssoQuery($this->get(route('sso.login', [$provider, 'app'])));
    $callback = ['state' => $query['state'], 'code' => 'unused'];

    $this->get(route('sso.oidc.callback', [$other] + $callback))->assertStatus(400);
    $provider->update(['enabled' => false]);
    $this->get(route('sso.oidc.callback', [$provider] + $callback))->assertRedirectToRoute('filament.app.auth.login');
    $this->getJson(route('sso.login', [$provider, 'app']))->assertNotFound();
    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['email' => 'oidc@example.test']);
});

test('a disabled provider can be tested without changing the admin session or creating accounts', function (): void {
    $provider = SsoProvider::factory()->create();
    $admin = ssoAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ManageSsoProviders::class)->callTableAction('testProvider', $provider)
        ->assertRedirectContains(route('sso.test', $provider));
    ssoFakeOidc(['sub' => 'subject', 'email' => 'outside@example.test']);

    $start = URL::temporarySignedRoute('sso.test', now()->addMinute(), ['provider' => $provider]);
    $query = ssoQuery($this->get($start)->assertRedirect());
    $this->get(route('sso.oidc.callback', [$provider, 'state' => $query['state'], 'code' => 'test']))
        ->assertRedirect(ManageLogin::getUrl(['tab' => 'sso'], panel: 'admin'));
    $this->assertAuthenticatedAs($admin);
    expect($admin->fresh()->last_login_method)->toBeNull();
    $this->assertDatabaseMissing('users', ['email' => 'outside@example.test']);
    $this->assertDatabaseCount('sso_identities', 0);
});

test('the signed test login accepts HTTPS forwarding only from a trusted proxy', function (): void {
    $provider = SsoProvider::factory()->create();
    $this->actingAs(ssoAdmin());
    ssoFakeOidc(['sub' => 'subject', 'email' => 'outside@example.test']);

    URL::useOrigin('https://portal.example.test');
    URL::forceScheme('https');
    $publicUrl = URL::temporarySignedRoute('sso.test', now()->addMinute(), ['provider' => $provider]);
    $internalUrl = str_replace('https://', 'http://', $publicUrl);
    $proxyAddress = '192.0.2.10';

    config(['trustedproxy.proxies' => []]);
    $this->withServerVariables(['REMOTE_ADDR' => $proxyAddress])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443']);

    $this->get($internalUrl)->assertForbidden();

    config(['trustedproxy.proxies' => [$proxyAddress]]);

    $this->get($internalUrl.'&modified=1')->assertForbidden();
    $this->get($internalUrl)->assertRedirectContains('https://example.test/login?state=');
});

test('an existing account must connect through its authenticated profile', function (): void {
    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $user = User::factory()->create();
    $claims = ['sub' => 'subject', 'email' => $user->email];
    ssoFakeOidc($claims);

    $query = ssoQuery($this->get(route('sso.login', [$provider, 'app'])));
    $this->get(route('sso.oidc.callback', [$provider, 'state' => $query['state'], 'code' => 'test']))
        ->assertRedirectToRoute('filament.app.auth.login');

    $this->assertGuest();
    $this->assertDatabaseCount('sso_identities', 0);
    $this->actingAs($user);

    $url = URL::temporarySignedRoute('sso.link', now()->addMinute(), ['provider' => $provider, 'panel' => 'app']);
    $query = ssoQuery($this->get($url)->assertRedirect());
    $this->get(route('sso.oidc.callback', [$provider, 'state' => $query['state'], 'code' => 'test']))
        ->assertRedirect(Filament::getPanel('app')->getProfileUrl().'?tab=sso');
    $this->assertDatabaseHas('sso_identities', ['user_id' => $user->id, 'sso_provider_id' => $provider->id]);
    $this->assertAuthenticatedAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Livewire::test(EditProfile::class)->assertSee($provider->name)->assertSee(__('sso.connected'));
});

test('SSO enforces the whitelist and enrolled users still complete local MFA', function (): void {
    LoginSettings::fake(['whitelist_active' => true, 'two_factor_enabled' => true, 'passkeys_enabled' => false]);
    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $user = User::factory()->create();
    $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('sso-recovery-test')]);
    SsoIdentity::factory()->for($provider, 'provider')->for($user)->create(['subject_hash' => hash('sha256', 'subject')]);
    ssoFakeOidc(['sub' => 'subject', 'email' => $user->email]);

    $attempt = function () use ($provider): TestResponse {
        $query = ssoQuery($this->get(route('sso.login', [$provider, 'app'])));

        return $this->get(route('sso.oidc.callback', [$provider, 'state' => $query['state'], 'code' => 'test']));
    };
    $attempt()->assertForbidden();
    $this->assertGuest();
    Whitelist::create(['email' => $user->email]);
    $attempt()->assertRedirectToRoute('filament.app.auth.login')->assertSessionHas('sso.pending.user_id', $user->id);
    $this->assertGuest();

    Filament::setCurrentPanel(Filament::getPanel('app'));
    Livewire::test(Login::class)->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', 'sso-recovery-test')
        ->call('authenticate')->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->last_login_method)->toBe(LoginMethod::Sso)
        ->and($user->fresh()->last_login_sso_provider_id)->toBe($provider->id);
});

test('subjects are scoped to their provider and an identity cannot be connected to another account', function (): void {
    $firstProvider = SsoProvider::factory()->create(['enabled' => true]);
    $secondProvider = SsoProvider::factory()->create(['enabled' => true]);
    $first = User::factory()->create();
    $second = User::factory()->create();
    $claims = ['sub' => 'same-id', 'email' => $first->email];
    $accounts = app(SsoAccounts::class);
    $accounts->resolve($firstProvider, $claims, $first);
    $accounts->resolve($secondProvider, $claims, $second);

    expect($accounts->resolve($firstProvider, $claims)->id)->toBe($first->id)
        ->and($accounts->resolve($secondProvider, $claims)->id)->toBe($second->id);

    expect(fn () => $accounts->resolve($firstProvider, $claims, $second))->toThrow(SsoException::class, 'linked');
});

test('a connection can be removed only when another login method is usable', function (): void {
    $user = User::factory()->create(['password' => null]);
    $connection = SsoIdentity::factory()->for($user)->for(SsoProvider::factory()->state(['enabled' => true]), 'provider')->create();
    $alternate = SsoIdentity::factory()->for($user)->for(SsoProvider::factory(), 'provider')->create();
    $accounts = app(SsoAccounts::class);

    expect(fn () => $accounts->unlink($user, $connection->id))->toThrow(SsoException::class, 'last_method');
    $alternate->provider->update(['enabled' => true]);
    $accounts->unlink($user, $connection->id);
    $this->assertModelMissing($connection);
    $this->assertModelExists($alternate);
});

test('a user can save and clear an HTTPS profile image that falls back when SSO has no image', function (): void {
    $user = User::factory()->create();
    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $connection = SsoIdentity::factory()->for($user)->for($provider, 'provider')->create();
    $fallback = 'https://images.example.test/local.png';
    $providerImage = 'https://images.example.test/provider.png';
    $this->actingAs($user);

    $page = Livewire::test(EditProfile::class)->assertSee(__('sso.edit_profile_image'));
    $actions = collect($page->instance()->getSchema('content')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Actions && str_ends_with($component->getKey() ?? '', 'picture-actions'));
    $action = TestAction::make('editProfilePicture')->schemaComponent(str($actions->getKey())->after('content.')->toString(), 'content');

    $page->mountAction($action)->fillForm(['profile_image_url' => 'http://images.example.test/local.png'])
        ->callMountedAction()->assertHasActionErrors(['profile_image_url']);
    expect($user->fresh()->profile_image_url)->toBeNull();

    $page->setActionData(['profile_image_url' => $fallback])->callMountedAction()->assertHasNoActionErrors();
    expect($user->fresh()->getFilamentAvatarUrl())->toBe($fallback);

    $connection->update(['profile' => ['avatar' => $providerImage]]);
    expect($user->fresh()->getFilamentAvatarUrl())->toBe($providerImage);

    app(SsoAccounts::class)->unlink($user, $connection->id);
    expect($user->fresh()->getFilamentAvatarUrl())->toBe($fallback);

    $page->mountAction($action)->fillForm(['profile_image_url' => ''])
        ->callMountedAction()->assertHasNoActionErrors();
    expect($user->fresh()->getFilamentAvatarUrl())->toBeNull();
});

test('a user can upload, replace and remove a profile image', function (): void {
    config(['filesystems.default' => 'local']);
    $disk = Storage::fake('local');
    $user = User::factory()->create();
    $fallback = 'https://images.example.test/local.png';
    $user->forceFill(['profile_image_url' => $fallback])->save();
    $this->actingAs($user);

    $page = Livewire::test(EditProfile::class);
    $actions = collect($page->instance()->getSchema('content')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Actions && str_ends_with($component->getKey() ?? '', 'picture-actions'));
    $action = TestAction::make('editProfilePicture')->schemaComponent(str($actions->getKey())->after('content.')->toString(), 'content');

    $page->mountAction($action)->fillForm(['profile_image_path' => UploadedFile::fake()->image('avatar.png')])
        ->callMountedAction()->assertHasNoActionErrors();

    $user->refresh();
    $firstPath = $user->profile_image_path;
    $url = $user->getFilamentAvatarUrl();
    $disk->assertExists($firstPath);
    expect($url)->toStartWith(route('users.profile-image', $user));
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

    $provider = SsoProvider::factory()->create(['enabled' => true]);
    $providerImage = 'https://images.example.test/provider.png';
    $connection = SsoIdentity::factory()->for($user)->for($provider, 'provider')
        ->create(['profile' => ['avatar' => $providerImage]]);
    expect($user->fresh()->getFilamentAvatarUrl())->toBe($providerImage);
    $connection->delete();

    $page->mountAction($action)->set('mountedActions.0.data.profile_image_path', [])
        ->set('mountedActions.0.data.profile_image_path.replacement', UploadedFile::fake()->image('new.jpg'))
        ->callMountedAction()->assertHasNoActionErrors();
    $user->refresh();
    $secondPath = $user->profile_image_path;
    $disk->assertMissing($firstPath)->assertExists($secondPath);
    $replacementUrl = $user->getFilamentAvatarUrl();
    expect($replacementUrl)->not->toBe($url);
    $this->get($replacementUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    $page->mountAction($action)->fillForm(['profile_image_path' => []])
        ->callMountedAction()->assertHasNoActionErrors();
    $disk->assertMissing($secondPath);
    expect($user->fresh()->getFilamentAvatarUrl())->toBe($fallback);
    $this->getJson($url)->assertNotFound();
});

test('profile images reject invalid uploads and access by other users without permission', function (): void {
    config(['filesystems.default' => 'local']);
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $path = 'profile-images/'.$owner->id.'/avatar.png';
    $disk->put($path, UploadedFile::fake()->image('avatar.png')->get());
    $owner->forceFill(['profile_image_path' => $path])->save();
    $url = route('users.profile-image', $owner);
    $this->get($url)->assertRedirect();

    $user = User::factory()->create();
    $this->actingAs($user)->get($url)->assertForbidden();

    $page = Livewire::test(EditProfile::class);
    $actions = collect($page->instance()->getSchema('content')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Actions && str_ends_with($component->getKey() ?? '', 'picture-actions'));
    $action = TestAction::make('editProfilePicture')->schemaComponent(str($actions->getKey())->after('content.')->toString(), 'content');

    $page->mountAction($action)->fillForm(['profile_image_path' => UploadedFile::fake()->create('avatar.pdf', 10, 'application/pdf')])
        ->callMountedAction()->assertHasActionErrors(['profile_image_path']);
    $page->set('mountedActions.0.data.profile_image_path', [])
        ->set('mountedActions.0.data.profile_image_path.oversized', UploadedFile::fake()->image('oversized.png')->size(2049))
        ->callMountedAction()->assertHasActionErrors(['profile_image_path']);
    $page->set('mountedActions.0.data.profile_image_path', ['existing' => $path])
        ->callMountedAction()->assertHasActionErrors(['profile_image_path']);
    expect($user->fresh()->profile_image_path)->toBeNull();
    $disk->assertExists($path);
});

test('SAML accepts a signed assertion bound to the browser and its request', function (bool $matchRequest): void {
    [$privateKey, $certificate] = ssoKeyMaterial();
    $provider = SsoProvider::factory()->create(['enabled' => true, 'protocol' => SsoProvider::SAML, 'configuration' => [
        'entity_id' => 'https://example.test/entity',
        'login_url' => 'https://example.test/saml',
        'certificate' => $certificate,
        'email_attribute' => 'email',
        'name_attribute' => 'displayName',
        'external_id_attribute' => 'employeeId',
        'avatar_attribute' => 'photoUrl',
        'groups_attribute' => 'memberOf',
    ]]);

    $this->get($provider->entityId())->assertOk()->assertSee('WantAssertionsSigned="true"', escape: false);
    $query = ssoQuery($this->get(route('sso.login', [$provider, 'app']))->assertRedirect());
    $requestXml = simplexml_load_string(gzinflate(base64_decode($query['SAMLRequest'])));
    $requestId = (string) $requestXml['ID'];
    $confirmationId = $matchRequest ? $requestId : '_unrelated';
    $issued = gmdate('Y-m-d\TH:i:s\Z');
    $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 120);
    $acs = $provider->callbackUrl();
    $entityId = $provider->entityId();
    $assertion = <<<XML
        <saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_assertion" Version="2.0" IssueInstant="$issued">
          <saml:Issuer>https://example.test/entity</saml:Issuer>
          <saml:Subject>
            <saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">stable-saml-user</saml:NameID>
            <saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">
              <saml:SubjectConfirmationData InResponseTo="$confirmationId" Recipient="$acs" NotOnOrAfter="$expires"/>
            </saml:SubjectConfirmation>
          </saml:Subject>
          <saml:Conditions NotOnOrAfter="$expires"><saml:AudienceRestriction><saml:Audience>$entityId</saml:Audience></saml:AudienceRestriction></saml:Conditions>
          <saml:AuthnStatement AuthnInstant="$issued"><saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef></saml:AuthnContext></saml:AuthnStatement>
          <saml:AttributeStatement>
            <saml:Attribute Name="email"><saml:AttributeValue>saml@example.test</saml:AttributeValue></saml:Attribute>
            <saml:Attribute Name="displayName"><saml:AttributeValue>SAML User</saml:AttributeValue></saml:Attribute>
            <saml:Attribute Name="employeeId"><saml:AttributeValue>employee-42</saml:AttributeValue></saml:Attribute>
            <saml:Attribute Name="photoUrl"><saml:AttributeValue>https://images.example.test/saml.png</saml:AttributeValue></saml:Attribute>
            <saml:Attribute Name="memberOf">
              <saml:AttributeValue>Warehouse</saml:AttributeValue>
              <saml:AttributeValue>Dispatch</saml:AttributeValue>
            </saml:Attribute>
          </saml:AttributeStatement>
        </saml:Assertion>
        XML;
    $signedDocument = new DOMDocument;
    $signedDocument->loadXML(Utils::addSign($assertion, $privateKey, $certificate));
    $signedAssertion = $signedDocument->documentElement;
    $issuer = $signedAssertion->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:assertion', 'Issuer')->item(0);
    $signature = $signedAssertion->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'Signature')->item(0);
    $signedAssertion->insertBefore($signature, $issuer->nextSibling);
    $signed = $signedDocument->saveXML($signedAssertion);
    $response = <<<XML
        <samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" ID="_response" Version="2.0" IssueInstant="$issued" Destination="$acs" InResponseTo="$requestId">
          <samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>
          $signed
        </samlp:Response>
        XML;

    $post = $this->post($acs, ['RelayState' => $query['RelayState'], 'SAMLResponse' => base64_encode($response)])
        ->assertStatus(303)->assertCookieMissing(config('session.cookie'));
    $this->assertGuest();
    $callback = $post->headers->get('Location');
    $result = $this->get($callback);

    if ($matchRequest) {
        $result->assertRedirectToRoute('filament.app.pages.dashboard');
        $user = User::query()->where('email', 'saml@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $connection = $user->ssoIdentities()->sole();
        expect($connection->profile)->toMatchArray([
            'external_id' => 'employee-42',
            'name' => 'SAML User',
            'groups' => ['Warehouse', 'Dispatch'],
        ])
            ->and($connection->subject_hash)->toBe(hash('sha256', 'stable-saml-user'))
            ->and($user->getFilamentAvatarUrl())->toBe('https://images.example.test/saml.png');
    } else {
        $result->assertRedirectToRoute('filament.app.auth.login');
        $this->assertGuest();
    }

    $this->get($callback)->assertStatus(400);
})->with([true, false]);
