<?php

namespace App\Filament\Admin\Pages;

use App\Models\User;
use App\Settings\LoginSettings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class ManageLogin extends SettingsPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    protected static string $settings = LoginSettings::class;

    public static function canAccess(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && (static::canManageLogin(auth()->user()) || static::canManageSso(auth()->user()));
    }

    public static function canManageSso(?User $user): bool
    {
        return $user !== null && $user->canAccessPanel(Filament::getPanel('admin')) && $user->can('manage-sso-providers');
    }

    private static function canManageLogin(?User $user): bool
    {
        return $user !== null && $user->canAccessPanel(Filament::getPanel('admin')) && $user->can('access-login-settings');
    }

    public function canEdit(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin' && static::canManageLogin(auth()->user());
    }

    public static function getNavigationGroup(): ?string
    {
        return __('general.settings');
    }

    public function getTitle(): string
    {
        return __('settings.login');
    }

    public static function getNavigationLabel(): string
    {
        return __('settings.login');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('login-settings')->persistTabInQueryString()->tabs([
                Tab::make(__('sso.general'))->key('general')->icon('heroicon-o-cog-6-tooth')
                    ->visible(fn (): bool => $this->canEdit())->schema([$this->getFormContentComponent()]),
                Tab::make(__('sso.providers'))->key('sso')->icon('heroicon-o-identification')
                    ->visible(fn (): bool => static::canManageSso(auth()->user()))->schema([EmbeddedTable::make(ManageSsoProviders::class)]),
            ]),
        ]);
    }

    public function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->icon('heroicon-o-check');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make([
                Toggle::make('whitelist_active')->label(__('settings.activate_whitelist')),
                Toggle::make('two_factor_enabled')->label(__('settings.two_factor_enabled'))
                    ->helperText(__('settings.two_factor_help')),
                Toggle::make('passkeys_enabled')->label(__('settings.passkeys_enabled'))
                    ->helperText(__('settings.passkeys_help')),
                Toggle::make('member_portal_login_hint')->label(__('settings.member_portal_login_hint'))
                    ->helperText(__('settings.member_portal_login_hint_help')),
            ]),
        ]);
    }
}
