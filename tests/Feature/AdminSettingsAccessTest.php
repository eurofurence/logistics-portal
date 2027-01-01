<?php

use App\Filament\Admin\Pages\ManageGeneral;
use App\Filament\Admin\Pages\ManageLogin;
use App\Filament\Admin\Pages\ManageSecurity;
use App\Filament\Admin\Pages\ManageTheme;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Whitelist;
use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use Livewire\Livewire;

dataset('admin settings pages', [
    'general' => [ManageGeneral::class, 'access-general-settings'],
    'theme' => [ManageTheme::class, 'access-theme-settings'],
    'login' => [ManageLogin::class, 'access-login-settings'],
    'security' => [ManageSecurity::class, 'access-security-settings'],
]);

test('allows settings access only with both panel and page permissions', function (string $page, string $permission, string $panel, bool $adminAccess, bool $settingsAccess, bool $allowed) {
    $user = User::factory()->create();
    if ($adminAccess) {
        $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'));
    }
    if ($settingsAccess) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel($panel));

    expect($page::canAccess())->toBe($allowed);
    expect((new $page)->canEdit())->toBe($allowed);
})->with('admin settings pages')->with([
    'authorized' => ['admin', true, true, true],
    'missing settings permission' => ['admin', true, false, false],
    'missing admin permission' => ['admin', false, true, false],
    'wrong panel' => ['app', true, true, false],
]);

test('denies direct Livewire access without the settings permission', function (string $page, string $permission) {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'));
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test($page)->assertForbidden();
})->with('admin settings pages');

test('denies access to security settings with only the login settings permission', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findByName('access-login-settings', 'web'));
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ManageLogin::class)->assertOk();
    Livewire::test(ManageSecurity::class)->assertForbidden();
});

test('saves the automatic lockout threshold from the admin security page', function (int $threshold) {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findByName('access-security-settings', 'web'));
    Whitelist::create(['email' => $user->email]);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get(ManageSecurity::getUrl(panel: 'admin'))->assertOk();
    Livewire::test(ManageSecurity::class)
        ->fillForm(['failed_login_lockout_threshold' => $threshold])
        ->call('save')->assertHasNoFormErrors();

    expect(app(SecuritySettings::class)->refresh()->failed_login_lockout_threshold)->toBe($threshold);
})->with([0, 7]);

test('rejects lockout thresholds outside the supported integer range', function (int|float $threshold, string $rule) {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findByName('access-security-settings', 'web'));
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ManageSecurity::class)
        ->fillForm(['failed_login_lockout_threshold' => $threshold])
        ->call('save')->assertHasFormErrors(['failed_login_lockout_threshold' => $rule]);

    expect(app(SecuritySettings::class)->refresh()->failed_login_lockout_threshold)->toBe(4);
})->with([
    'negative' => [-1, 'min'],
    'above maximum' => [256, 'max'],
    'fractional' => [2.5, 'integer'],
]);

test('rechecks settings permissions before saving an already opened page', function (string $page, string $permission) {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('access-adminpanel', 'web'), Permission::findOrCreate($permission, 'web'));
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $component = Livewire::test($page);
    $settings = app($page::getSettings());
    $original = $settings->toArray();
    $user->revokePermissionTo($permission);

    $component->call('save')->assertForbidden();

    expect($settings->refresh()->toArray())->toBe($original);
})->with('admin settings pages');

test('retains settings access for the Master role', function (string $page, string $permission) {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Master', 'web'));
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test($page)->assertOk();
})->with('admin settings pages');
