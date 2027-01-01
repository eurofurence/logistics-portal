<?php

namespace App\Filament\Admin\Pages;

use App\Settings\FeatureSettings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;

class ManageFeatures extends SettingsPage
{
    public const PERMISSION = 'manage-currency-settings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string $settings = FeatureSettings::class;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $panel = Filament::getCurrentPanel();

        return $user !== null
            && $panel?->getId() === 'admin'
            && $user->canAccessPanel($panel)
            && $user->can(static::PERMISSION);
    }

    public function canEdit(): bool
    {
        return static::canAccess();
    }

    #[Unexposed]
    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        parent::mount();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('general.settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('settings.features');
    }

    public function getTitle(): string
    {
        return __('settings.features');
    }

    public function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->icon('heroicon-o-check');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('feature-settings')->persistTabInQueryString()->tabs([
                Tab::make(__('settings.bill_features'))->key('bills')->icon('heroicon-o-document-text')->schema([
                    Toggle::make('foreign_currency_bills')
                        ->label(__('settings.foreign_currency_bills'))
                        ->helperText(__('settings.foreign_currency_bills_help'))
                        ->rules(['boolean']),
                ]),
            ])->columnSpanFull(),
        ]);
    }
}
