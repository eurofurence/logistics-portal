<?php

namespace App\Filament\Pages\Auth;

use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\ProfileImageUrl;
use App\Services\SsoAccounts;
use App\Services\SsoException;
use App\Settings\LoginSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

class EditProfile extends \Filament\Auth\Pages\EditProfile
{
    public ?string $newToken = null;

    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        if (! app(LoginSettings::class)->two_factor_enabled) {
            return null;
        }

        $section = parent::getMultiFactorAuthenticationContentComponent();

        if ($section instanceof Section) {
            $section->heading(__('settings.two_factor_title'))
                ->label(null)
                ->description(__('settings.two_factor_description'))
                ->icon('heroicon-o-shield-check')
                ->compact(false)
                ->secondary(false);
        }

        return $section;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('profile-tabs')->persistTabInQueryString()
                ->tabs([
                    Tab::make('notifications')
                        ->label(__('general.notifications'))
                        ->icon('heroicon-o-bell')
                        ->schema([$this->getFormContentComponent()]),
                    Tab::make('security')
                        ->label('Security')
                        ->icon('heroicon-o-shield-check')
                        ->schema(fn (): array => array_filter([
                            $this->getMultiFactorAuthenticationContentComponent(),
                            $this->getPasskeyContentComponent(),
                        ]))
                        ->visible(fn (): bool => app(LoginSettings::class)->two_factor_enabled || app(LoginSettings::class)->passkeys_enabled),
                    Tab::make(__('sso.profile'))->key('sso')->icon('heroicon-o-link')
                        ->schema(fn (): array => $this->ssoConnections()),
                    Tab::make(__('general.profile_picture'))->key('profile-picture', isInheritable: false)->icon('heroicon-o-photo')
                        ->schema([$this->profilePicture()]),
                ]),
        ]);
    }

    private function profilePicture(): Section
    {
        return Section::make(__('general.profile_picture'))->icon('heroicon-o-photo')
            ->description(__('sso.profile_image_help'))
            ->schema([
                ImageEntry::make('current_profile_image')->hiddenLabel()->circular()->imageSize(64)
                    ->state(fn (): ?string => $this->getUser()->getFilamentAvatarUrl())
                    ->visible(fn (): bool => filled($this->getUser()->getFilamentAvatarUrl()))
                    ->extraImgAttributes(['referrerpolicy' => 'no-referrer']),
                Actions::make([
                    Action::make('editProfilePicture')->label(__('sso.edit_profile_image'))->icon('heroicon-o-pencil-square')
                        ->fillForm(fn (): array => [
                            'profile_image_path' => $this->getUser()->profile_image_path,
                            'profile_image_url' => $this->getUser()->profile_image_url,
                        ])
                        ->schema([
                            FileUpload::make('profile_image_path')->label(__('sso.profile_image_file'))
                                ->helperText(__('sso.profile_image_file_help'))
                                ->disk(fn (): string => config('filesystems.default'))->storeFiles(false)
                                ->image()->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->maxSize(2048)->maxFiles(1)
                                ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $file === $this->getUser()->profile_image_path)
                                ->getUploadedFileUsing(function (FileUpload $component, string $file): ?array {
                                    $user = $this->getUser();
                                    if ($file !== $user->profile_image_path) {
                                        return null;
                                    }

                                    $uploadedFile = $component->getUploadedFile($file, null);
                                    if ($uploadedFile !== null) {
                                        $uploadedFile['url'] = $user->getUploadedProfileImageUrl();
                                    }

                                    return $uploadedFile;
                                }),
                            TextInput::make('profile_image_url')->label(__('sso.profile_image_url'))->url()->nullable()
                                ->maxLength(ProfileImageUrl::MAX_LENGTH)->helperText(__('sso.profile_image_clear'))
                                ->rules([fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                    if (ProfileImageUrl::normalize($value) === null) {
                                        $fail(__('sso.errors.https'));
                                    }
                                }]),
                        ])
                        ->action(function (Action $action, array $data): void {
                            $this->saveProfilePicture($action, $data);
                        }),
                ])->key('picture-actions'),
            ]);
    }

    /** @param array{profile_image_path?: TemporaryUploadedFile|string|null, profile_image_url?: string|null} $data */
    private function saveProfilePicture(Action $action, array $data): void
    {
        $user = $this->getUser();
        $image = $data['profile_image_path'] ?? null;
        $disk = Storage::disk();
        $newPath = null;

        try {
            if ($image instanceof TemporaryUploadedFile) {
                $newPath = 'profile-images/'.$user->getKey().'/'.$image->hashName();
                if (! $disk->put($newPath, $image->readStream(), 'private')) {
                    throw new RuntimeException('Unable to store the profile image.');
                }
            }

            $replacedPath = DB::transaction(function () use ($user, $image, $newPath, $data): ?string {
                $record = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $previousPath = $record->profile_image_path;
                $path = is_string($image) ? $previousPath : $newPath;
                $record->forceFill([
                    'profile_image_path' => $path,
                    'profile_image_url' => ProfileImageUrl::normalize($data['profile_image_url'] ?? null),
                ])->saveOrFail();

                return $previousPath !== $path ? $previousPath : null;
            });
        } catch (Throwable $exception) {
            if ($newPath !== null) {
                $disk->delete($newPath);
            }

            report($exception);
            Notification::make()->danger()->title(__('sso.profile_image_save_failed'))->send();
            $action->halt();
        }

        if ($replacedPath !== null) {
            $disk->delete($replacedPath);
        }

        $user->refresh();
        Notification::make()->success()->title(__('sso.profile_image_saved'))->send();
    }

    private function ssoConnections(): array
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $connections = SsoIdentity::query()->where('user_id', $user->id)->get()->keyBy('sso_provider_id');
        $providers = SsoProvider::query()
            ->where(fn ($query) => $query->where('enabled', true)->orWhereIn('id', $connections->keys()->all()))
            ->orderBy('name')->get();

        if ($providers->isEmpty()) {
            return [TextEntry::make('noSsoProviders')->hiddenLabel()->state(__('sso.none_available'))];
        }

        return $providers->map(function (SsoProvider $provider) use ($connections, $user): Section {
            $connection = $connections->get($provider->id);
            $status = $connection ? ($provider->enabled ? 'connected' : 'connected_disabled') : 'not_connected';

            return Section::make($provider->name)->icon($provider->displayIcon())->key('sso-provider-'.$provider->id)->compact()->schema([
                TextEntry::make('status-'.$provider->id)->label(__('sso.status'))->state(__('sso.'.$status)),
                $connection ? $this->disconnectSsoAction($user, $connection) : $this->connectSsoAction($provider),
            ]);
        })->all();
    }

    private function connectSsoAction(SsoProvider $provider): Action
    {
        return Action::make('connectSso'.$provider->id)->label(__('sso.connect'))->icon('heroicon-o-link')
            ->action(function () use ($provider): void {
                $panel = Filament::getCurrentOrDefaultPanel();
                $user = Filament::auth()->user();
                abort_unless($user instanceof User && $user->canAccessPanel($panel), 403);

                $this->redirect(URL::temporarySignedRoute('sso.link', now()->addMinute(), [
                    'provider' => $provider,
                    'panel' => $panel->getId(),
                ]));
            });
    }

    private function disconnectSsoAction(User $user, SsoIdentity $connection): Action
    {
        return Action::make('disconnectSso'.$connection->id)->label(__('sso.disconnect'))->icon('heroicon-o-link-slash')
            ->color('danger')->requiresConfirmation()
            ->disabled(fn (): bool => ! app(SsoAccounts::class)->canUnlink($user, $connection))
            ->tooltip(fn (): ?string => app(SsoAccounts::class)->canUnlink($user, $connection) ? null : __('sso.errors.last_method'))
            ->action(function () use ($connection): void {
                $user = Filament::auth()->user();
                abort_unless($user instanceof User && $user->canAccessPanel(Filament::getCurrentOrDefaultPanel()), 403);

                try {
                    app(SsoAccounts::class)->unlink($user, $connection->id);
                    $user->refresh();
                    Notification::make()->success()->title(__('sso.disconnected'))->send();
                } catch (SsoException $exception) {
                    Notification::make()->danger()->title(__('sso.errors.'.$exception->reason))->send();
                }
            });
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('pwa.push_title'))
                    ->description(__('pwa.push_manage_description'))
                    ->schema([
                        Action::make('pushSettings')
                            ->label(__('pwa.push_manage'))
                            ->icon('heroicon-o-bell-alert')
                            ->alpineClickHandler("\$dispatch('open-push-settings')")
                            ->extraAttributes([
                                'x-bind:disabled' => "!window.isSecureContext || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)",
                            ]),
                    ])
                    ->visible(fn (): bool => filament()->getId() === 'app'
                        && filled(config('webpush.vapid.public_key')) && filled(config('webpush.vapid.private_key'))),
                Section::make(__('general.notification_email'))
                    ->schema([
                        TextInput::make('notification_email')
                            ->label(__('general.email'))
                            ->nullable()
                            ->maxLength(255)
                            ->email(),
                    ])
                    ->description(__('general.notification_email_description')),
                Section::make(__('general.discord_webhook'))
                    ->schema([
                        TextInput::make('discord_webhook')
                            ->label(__('general.webhook'))
                            ->url()
                            ->nullable()
                            ->rules([
                                'regex:/^https:\/\/discord\.com\/api\/webhooks\/\d+\/[a-zA-Z0-9\-_]+$/',
                            ]),
                    ])
                    ->description(__('general.discord_webhook_description')),
                Section::make(__('general.api'))
                    ->schema([
                        Action::make('createToken')
                            ->label(__('general.create_token'))
                            ->icon('heroicon-o-plus')
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('general.token_name'))
                                    ->required(),
                                CheckboxList::make('abilities')
                                    ->label(__('general.token_abilities'))
                                    ->options([
                                        // Test Values
                                        'create' => 'Erstellen',
                                        'read' => 'Lesen',
                                        'update' => 'Aktualisieren',
                                        'delete' => 'Löschen',
                                    ]),
                            ])
                            ->action(function (array $data, $livewire) {
                                $token = $livewire->getUser()->createToken($data['name'], $data['abilities']);
                                Notification::make()
                                    ->title(__('general.token_created'))
                                    ->body(__('general.your_new_token').': '.$token->plainTextToken)
                                    ->persistent()
                                    ->success()
                                    ->send();
                            }),
                    ])
                    ->icon('heroicon-o-key')
                    ->visible(false),
            ]);
    }

    public function getPasskeyContentComponent(): ?Component
    {
        if (! app(LoginSettings::class)->passkeys_enabled) {
            return null;
        }

        return Section::make(__('filament-passkeys::passkeys.passkeys'))
            ->description(__('filament-passkeys::passkeys.description'))
            ->icon('heroicon-o-key')
            ->schema([Livewire::make(ManagePasskeys::class)->key('profile-passkeys')]);
    }
}
