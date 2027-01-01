<?php

use App\Filament\Admin\Resources\Users\Pages\ViewUser;
use App\Models\LoginMethod;
use App\Models\Permission;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\SsoAccounts;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

function userAuthenticationAdmin(bool $canUpdate = true): User
{
    $user = User::factory()->create();
    $permissions = ['access-adminpanel', 'access-user-navigation', 'view-any-User', 'view-User'];

    if ($canUpdate) {
        $permissions[] = 'update-User';
    }

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

function disconnectUserProviderAction(ViewUser $page, SsoIdentity $connection): TestAction
{
    $actions = collect($page->getSchema('infolist')->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => $component instanceof Actions && $connection->is($component->getRecord()));

    return TestAction::make('disconnectSso')->schemaComponent(str($actions->getKey())->after('infolist.')->toString(), 'infolist');
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('admins see the last login method and can disconnect an individual SSO provider', function (): void {
    $this->actingAs(userAuthenticationAdmin());
    $provider = SsoProvider::factory()->create(['name' => 'Operations SSO', 'enabled' => true]);
    $alternate = SsoProvider::factory()->create(['name' => 'Backup SSO', 'enabled' => true]);
    $user = User::factory()->create([
        'locked' => true,
        'last_login' => now(),
        'last_login_method' => LoginMethod::Sso,
        'last_login_sso_provider_id' => $provider->id,
    ]);
    $connection = SsoIdentity::factory()->for($user)->for($provider, 'provider')->create(['profile' => [
        'external_id' => 'employee-42',
        'name' => 'SSO Display Name',
        'email' => 'sso-profile@example.test',
        'avatar' => 'https://images.example.test/admin-view.png',
        'groups' => ['Warehouse Leads', 'Dispatch Team'],
    ]]);
    $otherConnection = SsoIdentity::factory()->for($user)->for($alternate, 'provider')->create();

    $page = Livewire::withQueryParams(['tab' => 'login'])->test(ViewUser::class, ['record' => $user->id])
        ->assertSee(__('user_admin.last_login_method'))
        ->assertSee('Operations SSO')
        ->assertSee('Backup SSO')
        ->assertSee('employee-42')
        ->assertSee('SSO Display Name')
        ->assertSee('sso-profile@example.test')
        ->assertSee('https://images.example.test/admin-view.png')
        ->assertSee('Warehouse Leads')
        ->assertSee('Dispatch Team');

    $page->callAction(disconnectUserProviderAction($page->instance(), $connection))->assertHasNoActionErrors();

    $this->assertModelMissing($connection);
    $this->assertModelExists($otherConnection);
    expect($user->refresh()->last_login_sso_provider_id)->toBe($provider->id);
});

test('the last usable SSO connection cannot be removed in the admin panel', function (): void {
    $this->actingAs(userAuthenticationAdmin());
    $user = User::factory()->create(['password' => null]);
    $connection = SsoIdentity::factory()->for($user)->for(SsoProvider::factory()->state(['enabled' => true]), 'provider')->create();
    SsoIdentity::factory()->for($user)->for(SsoProvider::factory()->state(['enabled' => false]), 'provider')->create();

    $page = Livewire::withQueryParams(['tab' => 'login'])->test(ViewUser::class, ['record' => $user->id])
        ->assertSee(__('user_admin.not_recorded'));

    $page->assertActionDisabled(disconnectUserProviderAction($page->instance(), $connection));
    $this->assertModelExists($connection);
});

test('an admin who can only view users cannot disconnect a provider', function (): void {
    $administrator = userAuthenticationAdmin(canUpdate: false);
    $this->actingAs($administrator);
    $user = User::factory()->create();
    $connection = SsoIdentity::factory()->for($user)->create();

    Livewire::withQueryParams(['tab' => 'login'])->test(ViewUser::class, ['record' => $user->id])
        ->assertSee($connection->provider->name)
        ->assertDontSee(__('sso.disconnect'));

    expect(fn () => app(SsoAccounts::class)->unlink($user, $connection->id, $administrator))
        ->toThrow(AuthorizationException::class);

    $this->assertModelExists($connection);
});
