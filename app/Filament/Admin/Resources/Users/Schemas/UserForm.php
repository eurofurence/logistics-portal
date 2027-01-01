<?php

namespace App\Filament\Admin\Resources\Users\Schemas;

use App\Models\Department;
use App\Models\Role;
use App\Models\SsoProvider;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        $fields = self::fields();
        $assignments = self::assignments();

        if ($schema->getOperation() !== 'edit') {
            return $schema->components([
                Section::make(array_values($fields)),
                Section::make($assignments),
            ]);
        }

        return $schema->columns(1)->components([
            Tabs::make('user-edit')->persistTabInQueryString()->tabs([
                Tab::make(__('user_admin.overview'))->key('overview')->icon(Heroicon::OutlinedIdentification)
                    ->columns(['default' => 1, 'xl' => 2])->schema([
                        Section::make(__('user_admin.account'))->icon(Heroicon::OutlinedUserCircle)
                            ->columnSpan(1)->columns(['default' => 1, 'sm' => 2])->schema([
                                $fields['name'],
                                $fields['email'],
                            ]),
                        Section::make(__('general.notifications'))->icon(Heroicon::OutlinedEnvelope)
                            ->columnSpan(1)->schema([
                                $fields['notification_email'],
                                $fields['discord_webhook'],
                            ]),
                        Section::make(__('user_admin.record_details'))->icon(Heroicon::OutlinedClock)
                            ->columnSpanFull()->columns(['default' => 1, 'sm' => 2])->schema([
                                $fields['comment']->columnSpanFull(),
                                $fields['created_at'],
                                $fields['updated_at'],
                            ]),
                    ]),
                Tab::make(__('user_admin.permissions'))->key('permissions')->icon(Heroicon::OutlinedShieldCheck)->schema([
                    Section::make(__('user_admin.assignments'))->icon(Heroicon::OutlinedUserGroup)
                        ->columns(['default' => 1, 'md' => 2])->schema($assignments),
                    Section::make(__('user_admin.synchronization'))->icon(Heroicon::OutlinedArrowPath)
                        ->columns(['default' => 1, 'md' => 2])->schema([
                            $fields['separated_rights'],
                            $fields['separated_departments'],
                            $fields['ex_groups']->columnSpanFull(),
                        ]),
                ]),
                Tab::make(__('user_admin.sign_in'))->key('login')->icon(Heroicon::OutlinedKey)->schema([
                    Section::make(__('settings.security'))->icon(Heroicon::OutlinedLockClosed)
                        ->columns(['default' => 1, 'md' => 2])->schema([
                            $fields['password']->columnSpanFull(),
                            $fields['locked'],
                            $fields['two_factor_required'],
                        ]),
                    Section::make(__('user_admin.sign_in_details'))->icon(Heroicon::OutlinedIdentification)
                        ->columns(['default' => 1, 'md' => 2])->schema([
                            $fields['last_login'],
                            $fields['ex_id'],
                            $fields['avatar']->columnSpanFull(),
                        ]),
                ]),
            ]),
        ]);
    }

    /** @return array<string, Component> */
    private static function fields(): array
    {
        return [
            'name' => TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->label(__('general.name')),
            'email' => TextInput::make('email')
                ->email()
                ->required()
                ->maxLength(255)
                ->label(__('general.email')),
            'password' => TextInput::make('password')
                ->password()
                ->maxLength(255)
                ->label(__('general.password')),
            'notification_email' => TextInput::make('notification_email')
                ->maxLength(255)
                ->email()
                ->label(__('general.notification_email')),
            'ex_id' => TextInput::make('ex_id')
                ->readOnly()
                ->dehydrated(false)
                ->label(__('general.external_id')),
            'discord_webhook' => TextInput::make('discord_webhook')
                ->url()
                ->nullable()
                ->rules(['regex:/^https:\/\/discord\.com\/api\/webhooks\/\d+\/[a-zA-Z0-9\-_]+$/'])
                ->label(__('general.discord_webhook')),
            'ex_groups' => TextInput::make('ex_groups')
                ->readOnly()
                ->label(__('general.idp_groups'))
                ->visible(fn (): bool => SsoProvider::query()->where('legacy_key', SsoProvider::IDENTITY)->exists()),
            'avatar' => TextInput::make('avatar')
                ->readOnly()
                ->label(__('general.profile_picture')),
            'last_login' => DateTimePicker::make('last_login')
                ->readOnly()
                ->label(__('general.last_login')),
            'comment' => Textarea::make('comment')
                ->label(__('general.comment')),
            'locked' => Checkbox::make('locked')
                ->label(__('general.locked')),
            'two_factor_required' => Checkbox::make('two_factor_required')
                ->label(__('settings.two_factor_required'))
                ->helperText(__('settings.two_factor_required_help'))
                ->default(false),
            'separated_rights' => Checkbox::make('separated_rights')
                ->label(__('general.separated_rights')),
            'separated_departments' => Checkbox::make('separated_departments')
                ->label(__('general.separated_departments')),
            'created_at' => DateTimePicker::make('created_at')
                ->label(__('general.created_at'))
                ->disabled(),
            'updated_at' => DateTimePicker::make('updated_at')
                ->label(__('general.updated_at'))
                ->disabled(),
        ];
    }

    /** @return list<Select> */
    private static function assignments(): array
    {
        return [
            Select::make('departments')
                ->label(__('general.departments'))
                ->multiple()
                ->searchable()
                ->nullable()
                ->preload(true)
                ->disabled(true)
                ->exists('departments', 'id')
                ->options(Department::query()->pluck('name', 'id'))
                ->relationship(name: 'departments', titleAttribute: 'name')
                ->afterStateHydrated(function (Select $component, ?array $state): void {
                    $component->state(array_values(array_unique($state ?? [])));
                }),
            Select::make('roles')
                ->label(__('general.user_roles'))
                ->multiple()
                ->searchable()
                ->nullable()
                ->exists('roles', 'id')
                ->options(Role::query()->pluck('name', 'id'))
                ->preload(true)
                ->relationship(name: 'roles', titleAttribute: 'name')
                ->disabled(! Gate::check('set-global-Role'))
                ->visible(Gate::check('set-global-Role')),
        ];
    }
}
