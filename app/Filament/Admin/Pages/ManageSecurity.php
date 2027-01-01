<?php

namespace App\Filament\Admin\Pages;

use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ManageSecurity extends SettingsPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string $settings = SecuritySettings::class;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $panel = Filament::getCurrentPanel();

        return $user !== null
            && $panel?->getId() === 'admin'
            && $user->canAccessPanel($panel)
            && $user->can('access-security-settings');
    }

    public function canEdit(): bool
    {
        return static::canAccess();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('general.settings');
    }

    public function getTitle(): string
    {
        return __('settings.security');
    }

    public static function getNavigationLabel(): string
    {
        return __('settings.security');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make([
                    TextInput::make('failed_login_lockout_threshold')
                        ->label(__('settings.failed_login_lockout_threshold'))
                        ->helperText(__('settings.failed_login_lockout_threshold_help'))
                        ->integer()
                        ->minValue(0)
                        ->maxValue(SecuritySettings::MAX_FAILED_LOGIN_ATTEMPTS)
                        ->required(),
                ]),
            ]);
    }
}
