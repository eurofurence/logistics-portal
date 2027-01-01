<?php

namespace App\Filament\Admin\Resources\Users\Schemas;

use App\Filament\Admin\Resources\Users\Pages\ViewUser;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Models\LoginMethod;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\SsoAccounts;
use App\Services\SsoException;
use App\Settings\LoginSettings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Tabs::make('user-details')->persistTabInQueryString()->tabs([
                Tab::make(__('user_admin.overview'))->key('overview')->icon(Heroicon::OutlinedIdentification)
                    ->columns(['default' => 1, 'xl' => 2])->schema([
                        Section::make(__('user_admin.account'))->icon(Heroicon::OutlinedUserCircle)
                            ->columnSpan(1)->columns(['default' => 1, 'sm' => 2])->schema([
                                ImageEntry::make('profile_image')->label(__('general.profile_picture'))->circular()->imageSize(64)
                                    ->state(fn (User $record): ?string => $record->getFilamentAvatarUrl())
                                    ->visible(fn (User $record): bool => filled($record->getFilamentAvatarUrl()))
                                    ->extraImgAttributes(['referrerpolicy' => 'no-referrer']),
                                TextEntry::make('email')->label(__('general.email'))->icon(Heroicon::OutlinedEnvelope)->copyable(),
                                TextEntry::make('account_status')->label(__('user_admin.status'))->badge()
                                    ->state(fn (User $record): string => $record->locked ? __('general.locked') : __('user_admin.active'))
                                    ->color(fn (User $record): string => $record->locked ? 'danger' : 'success'),
                                TextEntry::make('notification_email')->label(__('general.notification_email'))
                                    ->copyable()->placeholder(__('user_admin.not_set')),
                                IconEntry::make('discord_webhook_configured')->label(__('general.discord_webhook'))->boolean()
                                    ->state(fn (User $record): bool => filled($record->discord_webhook)),
                            ]),
                        Section::make(__('user_admin.record_details'))->icon(Heroicon::OutlinedClock)
                            ->columnSpan(1)->columns(['default' => 1, 'sm' => 2])->schema([
                                TextEntry::make('created_at')->label(__('general.created_at'))->dateTime(),
                                TextEntry::make('updated_at')->label(__('general.updated_at'))->dateTime(),
                                TextEntry::make('comment')->label(__('general.comment'))->prose()->placeholder(__('user_admin.not_set'))->columnSpanFull(),
                            ]),
                    ]),
                Tab::make(__('user_admin.permissions'))->key('permissions')->icon(Heroicon::OutlinedShieldCheck)->schema([
                    Section::make(__('user_admin.assignments'))->icon(Heroicon::OutlinedUserGroup)
                        ->columns(['default' => 1, 'md' => 2])->schema([
                            TextEntry::make('roles.name')->label(__('general.user_roles'))->badge()
                                ->placeholder(__('user_admin.not_set'))->visible(fn (): bool => Gate::allows('set-global-Role')),
                            TextEntry::make('departments.name')->label(__('general.departments'))->badge()->distinctList()
                                ->placeholder(__('user_admin.not_set')),
                            IconEntry::make('separated_rights')->label(__('general.separated_rights'))->boolean(),
                            IconEntry::make('separated_departments')->label(__('general.separated_departments'))->boolean(),
                            TextEntry::make('ex_groups')->label(__('general.idp_groups'))->badge()->columnSpanFull()
                                ->visible(fn (User $record): bool => filled($record->ex_groups)),
                        ]),
                ]),
                Tab::make(__('user_admin.sign_in'))->key('login')->icon(Heroicon::OutlinedKey)->schema([
                    Section::make(__('user_admin.sign_in_methods'))->icon(Heroicon::OutlinedKey)
                        ->columns(['default' => 1, 'md' => 2])->schema([
                            TextEntry::make('last_login')->label(__('general.last_login'))->dateTime()
                                ->placeholder(__('user_admin.not_recorded')),
                            TextEntry::make('last_login_method')->label(__('user_admin.last_login_method'))->badge()
                                ->state(fn (User $record): ?string => match ($record->last_login_method) {
                                    LoginMethod::Password => __('general.password'),
                                    LoginMethod::Passkey => __('user_admin.passkey'),
                                    LoginMethod::Sso => $record->lastLoginSsoProvider?->name ?? __('user_admin.sso'),
                                    null => null,
                                })->placeholder(__('user_admin.not_recorded')),
                            IconEntry::make('password_configured')->label(__('user_admin.password_configured'))->boolean()
                                ->state(fn (User $record): bool => filled($record->password)),
                            TextEntry::make('passkey_count')->label(__('user_admin.passkeys'))->badge()
                                ->state(fn (User $record): string => app(LoginSettings::class)->passkeys_enabled
                                    ? (string) $record->passkeys()->count()
                                    : __('user_admin.disabled')),
                            IconEntry::make('two_factor_required')->label(__('settings.two_factor_required'))->boolean()
                                ->state(fn (User $record): bool => $record->requiresTwoFactorAuthentication()),
                        ]),
                    Section::make(__('sso.providers'))->icon(Heroicon::OutlinedLink)->schema([
                        TextEntry::make('ex_id')->label(__('general.external_id'))->copyable()
                            ->visible(fn (User $record): bool => filled($record->ex_id)),
                        static::ssoConnections(),
                    ]),
                ]),
            ]),
        ]);
    }

    private static function ssoConnections(): RepeatableEntry
    {
        return RepeatableEntry::make('ssoIdentities')->hiddenLabel()
            ->state(fn (User $record) => $record->loadMissing('ssoIdentities.provider')->ssoIdentities->keyBy('id'))
            ->placeholder(__('user_admin.no_connections'))
            ->columns(['default' => 1, 'md' => 4])
            ->schema([
                TextEntry::make('provider.name')->label(__('user_admin.provider'))
                    ->icon(fn (SsoIdentity $record): string => $record->provider->displayIcon()),
                TextEntry::make('provider.protocol')->label(__('sso.protocol'))
                    ->formatStateUsing(fn (string $state): string => $state === SsoProvider::OIDC ? 'OpenID Connect' : 'SAML 2.0'),
                TextEntry::make('provider_status')->label(__('sso.status'))->badge()
                    ->state(fn (SsoIdentity $record): string => __($record->provider->enabled ? 'sso.connected' : 'sso.connected_disabled'))
                    ->color(fn (SsoIdentity $record): string => $record->provider->enabled ? 'success' : 'gray'),
                Actions::make([static::disconnectAction()])->key('connection-actions')
                    ->alignment(Alignment::End)->verticallyAlignEnd(),
                TextEntry::make('profile.external_id')->label(__('general.external_id'))->placeholder('—')->copyable()->wrap(),
                TextEntry::make('profile.name')->label(__('general.name'))->placeholder('—')->wrap(),
                TextEntry::make('profile.email')->label(__('general.email'))->placeholder('—')->copyable()->wrap(),
                ImageEntry::make('profile.avatar')->label(__('general.profile_picture'))->placeholder('—')->circular()->imageSize(40)
                    ->extraImgAttributes(['referrerpolicy' => 'no-referrer']),
                TextEntry::make('profile.groups')->label(__('general.idp_groups'))->badge()->columnSpanFull()->placeholder('—'),
            ]);
    }

    private static function disconnectAction(): Action
    {
        return Action::make('disconnectSso')->label(__('sso.disconnect'))->icon(Heroicon::OutlinedLinkSlash)
            ->color('danger')->requiresConfirmation()
            ->modalHeading(fn (SsoIdentity $record): string => __('user_admin.disconnect_provider', ['provider' => $record->provider->name]))
            ->authorize(fn (SsoIdentity $record, ViewUser $livewire): bool => static::canDisconnect($livewire->getRecord(), $record))
            ->disabled(fn (SsoIdentity $record, ViewUser $livewire): bool => ! app(SsoAccounts::class)->canUnlink($livewire->getRecord(), $record))
            ->tooltip(fn (Action $action): ?string => $action->isDisabled() ? __('sso.errors.last_method') : null)
            ->action(function (SsoIdentity $record, ViewUser $livewire): void {
                $owner = $livewire->getRecord();
                $administrator = Filament::auth()->user();
                abort_unless($administrator instanceof User && static::canDisconnect($owner, $record), 403);

                try {
                    app(SsoAccounts::class)->unlink($owner, $record->id, $administrator);
                    $owner->refresh();
                    Notification::make()->success()->title(__('sso.disconnected'))->send();
                } catch (SsoException $exception) {
                    Notification::make()->danger()->title(__('sso.errors.'.$exception->reason))->send();
                }
            });
    }

    private static function canDisconnect(User $owner, SsoIdentity $connection): bool
    {
        return $connection->user_id === $owner->id
            && Filament::getCurrentPanel()?->getId() === 'admin'
            && UserResource::canAccess()
            && UserResource::canEdit($owner);
    }
}
