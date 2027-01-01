<?php

namespace App\Filament\Admin\Pages;

use App\Models\SsoProvider;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Livewire\Component;

class ManageSsoProviders extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function render(): View
    {
        abort_unless($this->authorized(), 403);

        return view('components.sso-provider-manager');
    }

    private function authorized(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin' && ManageLogin::canManageSso(auth()->user());
    }

    public function table(Table $table): Table
    {
        $authorized = $this->authorized(...);

        return $table
            ->query(SsoProvider::query()->when(! $authorized(), fn ($query) => $query->whereRaw('1 = 0')))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('general.name'))->icon(fn (SsoProvider $record): string => $record->displayIcon()),
                TextColumn::make('protocol')->label(__('sso.protocol'))->formatStateUsing(fn (string $state): string => $state === SsoProvider::OIDC ? 'OpenID Connect' : 'SAML 2.0'),
                IconColumn::make('enabled')->label(__('sso.enabled'))->boolean(),
                TextColumn::make('callback')->label(__('sso.callback'))->state(fn (SsoProvider $record): string => $record->callbackUrl())->copyable()->wrap(),
                TextColumn::make('sp_metadata')->label(__('sso.sp_metadata'))
                    ->state(fn (SsoProvider $record): ?string => $record->protocol === SsoProvider::SAML ? $record->entityId() : null)
                    ->url(fn (SsoProvider $record): ?string => $record->protocol === SsoProvider::SAML ? $record->entityId() : null, shouldOpenInNewTab: true)
                    ->copyable()->wrap(),
            ])
            ->headerActions([
                Action::make('createProvider')->label(__('sso.create'))->icon('heroicon-o-plus')
                    ->authorize($authorized)->schema($this->providerForm())
                    ->action(function (array $data) use ($authorized): void {
                        abort_unless($authorized(), 403);
                        $this->saveProvider(new SsoProvider, $data);
                    }),
            ])
            ->recordActions([
                Action::make('editProvider')->label(__('sso.edit'))->icon('heroicon-o-pencil-square')
                    ->authorize($authorized)->schema($this->providerForm())
                    ->fillForm(fn (SsoProvider $record): array => ['name' => $record->name, 'protocol' => $record->protocol]
                        + Arr::except($record->configuration, ['client_secret']))
                    ->action(function (SsoProvider $record, array $data) use ($authorized): void {
                        abort_unless($authorized(), 403);
                        $this->saveProvider($record, $data);
                    }),
                Action::make('enableProvider')->label(__('sso.enable'))->icon('heroicon-o-play')
                    ->authorize($authorized)->visible(fn (SsoProvider $record): bool => ! $record->enabled)
                    ->action(function (SsoProvider $record) use ($authorized): void {
                        abort_unless($authorized(), 403);
                        $this->toggleProvider($record, true);
                    }),
                Action::make('disableProvider')->label(__('sso.disable'))->icon('heroicon-o-pause')
                    ->authorize($authorized)->visible(fn (SsoProvider $record): bool => $record->enabled)
                    ->requiresConfirmation()->modalDescription(__('sso.disable_confirm'))
                    ->action(function (SsoProvider $record) use ($authorized): void {
                        abort_unless($authorized(), 403);
                        $this->toggleProvider($record, false);
                    }),
                Action::make('testProvider')->label(__('sso.test'))->icon('heroicon-o-beaker')->authorize($authorized)
                    ->action(function (SsoProvider $record) use ($authorized): void {
                        abort_unless($authorized(), 403);

                        $this->redirect(URL::temporarySignedRoute('sso.test', now()->addMinute(), ['provider' => $record]));
                    }),
            ]);
    }

    private function providerForm(): array
    {
        $oidc = fn (Get $get): bool => $get('protocol') === SsoProvider::OIDC;
        $saml = fn (Get $get): bool => $get('protocol') === SsoProvider::SAML;
        $locked = fn (string $attribute): Closure => fn (?SsoProvider $record): bool => $record !== null
            && filled($record->configuration[$attribute] ?? null) && $record->identities()->exists();
        $https = ['url:https', fn (): Closure => $this->httpsUrl(...)];

        return [
            TextInput::make('name')->label(__('general.name'))->required()->maxLength(100),
            Select::make('icon')->label(__('sso.provider_icon'))->placeholder(__('sso.default_icon'))
                ->options(fn (): array => array_map(fn (string $name): string => __('sso.provider_icons.'.$name), SsoProvider::ICONS))
                ->live()->suffixIcon(fn (mixed $state): string => SsoProvider::iconFor($state)),
            Select::make('protocol')->label(__('sso.protocol'))
                ->options([SsoProvider::OIDC => 'OpenID Connect', SsoProvider::SAML => 'SAML 2.0'])
                ->required()->default(SsoProvider::OIDC)->live()->disabled(fn (?SsoProvider $record): bool => $record !== null),
            TextInput::make('discovery_url')->label(__('sso.discovery_url'))->visible($oidc)->required()->rules($https)->maxLength(2048)->disabled($locked('discovery_url')),
            TextInput::make('client_id')->label(__('sso.client_id'))->visible($oidc)->required()->maxLength(255)->disabled($locked('client_id')),
            TextInput::make('client_secret')->label(__('sso.client_secret'))->password()->visible($oidc)->maxLength(2048)
                ->required(fn (?SsoProvider $record): bool => blank($record?->configuration['client_secret'] ?? null))
                ->helperText(__('sso.secret_help')),
            TextInput::make('redirect_uri')->label(__('sso.callback'))->maxLength(2048)->nullable()
                ->visible(fn (?SsoProvider $record): bool => $record?->isIdentity() ?? false)
                ->helperText(__('sso.callback_help'))->rules([fn (): Closure => $this->validateCallbackUrl(...)]),
            TextInput::make('entity_id')->label(__('sso.entity_id'))->visible($saml)->required()->maxLength(2048)->disabled($locked('entity_id')),
            TextInput::make('login_url')->label(__('sso.login_url'))->visible($saml)->required()->rules($https)->maxLength(2048),
            Textarea::make('certificate')->label(__('sso.certificate'))->visible($saml)->required()->maxLength(8192)->rules([fn (): Closure => $this->certificate(...)]),
            TextInput::make('subject_attribute')->label(__('sso.subject_attribute'))->visible($saml)->maxLength(255)
                ->helperText(__('sso.subject_help'))->disabled(fn (?SsoProvider $record): bool => $record !== null && $record->identities()->exists()),
            Section::make(__('sso.field_mapping'))->icon('heroicon-o-arrows-right-left')->columnSpanFull()->columns(2)
                ->description(fn (Get $get): string => __($oidc($get) ? 'sso.oidc_mapping_help' : 'sso.saml_mapping_help'))
                ->schema([
                    TextInput::make('external_id_attribute')->label(__('general.external_id'))->maxLength(255)
                        ->placeholder(fn (Get $get): ?string => $oidc($get) ? 'sub' : null)
                        ->helperText(__('sso.external_id_help')),
                    TextInput::make('name_attribute')->label(__('general.name'))->maxLength(255)
                        ->placeholder(fn (Get $get): ?string => $oidc($get) ? 'name' : null),
                    TextInput::make('email_attribute')->label(__('general.email'))->required($saml)->maxLength(255)
                        ->placeholder(fn (Get $get): ?string => $oidc($get) ? 'email' : null)->live(onBlur: true),
                    TextInput::make('email_verified_attribute')->label(__('sso.email_verified_attribute'))->visible($oidc)->maxLength(255)
                        ->required(fn (Get $get): bool => filled($get('email_attribute')) && $get('email_attribute') !== 'email')
                        ->placeholder(fn (Get $get): ?string => blank($get('email_attribute')) || $get('email_attribute') === 'email' ? 'email_verified' : null)
                        ->helperText(__('sso.email_verified_help')),
                    TextInput::make('avatar_attribute')->label(__('general.profile_picture'))->maxLength(255)
                        ->placeholder(fn (Get $get, ?SsoProvider $record): ?string => $oidc($get) ? ($record?->isIdentity() ? 'avatar' : 'picture') : null),
                    TextInput::make('groups_attribute')->label(__('sso.groups_attribute'))->maxLength(255)
                        ->placeholder(fn (Get $get): ?string => $oidc($get) ? 'groups' : null)
                        ->helperText(__('sso.groups_attribute_help')),
                ]),
        ];
    }

    private function saveProvider(SsoProvider $record, array $data): void
    {
        DB::transaction(function () use ($record, $data): void {
            $record = $record->exists ? SsoProvider::query()->lockForUpdate()->findOrFail($record->id) : $record;
            $protocol = $record->protocol ?? $data['protocol'];
            $fields = $protocol === SsoProvider::OIDC
                ? ['discovery_url', 'client_id', 'client_secret', 'email_verified_attribute']
                : ['entity_id', 'login_url', 'certificate', 'subject_attribute'];
            array_push($fields, 'icon', 'external_id_attribute', 'email_attribute', 'name_attribute', 'avatar_attribute', 'groups_attribute');

            if ($record->isIdentity()) {
                $fields[] = 'redirect_uri';
            }

            $configuration = $record->configuration ?? [];
            $updates = Arr::only($data, $fields);

            if (blank($updates['client_secret'] ?? null)) {
                unset($updates['client_secret']);
            }

            if ($record->exists && $record->identities()->exists()) {
                foreach (['discovery_url', 'client_id', 'entity_id', 'subject_attribute'] as $field) {
                    if (filled($configuration[$field] ?? null) || $field === 'subject_attribute') {
                        unset($updates[$field]);
                    }
                }
            }

            $record->fill(['name' => $data['name'], 'protocol' => $protocol, 'configuration' => array_replace($configuration, $updates)])->save();
        }, 3);

        Notification::make()->success()->title(__('sso.saved'))->send();
    }

    private function toggleProvider(SsoProvider $record, bool $enabled): void
    {
        DB::transaction(function () use ($record, $enabled): void {
            $record = SsoProvider::query()->lockForUpdate()->findOrFail($record->id);
            $required = $record->protocol === SsoProvider::OIDC
                ? ['discovery_url', 'client_id', 'client_secret']
                : ['entity_id', 'login_url', 'certificate', 'email_attribute'];

            if ($enabled && collect($required)->contains(fn (string $key): bool => blank($record->configuration[$key] ?? null))) {
                Notification::make()->danger()->title(__('sso.errors.configuration'))->send();

                return;
            }

            $record->update(['enabled' => $enabled]);
        }, 3);
    }

    private function httpsUrl(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || array_intersect(['user', 'pass', 'fragment'], array_keys($parts))) {
            $fail(__('sso.errors.https'));
        }
    }

    private function validateCallbackUrl(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(__('sso.errors.callback_url'));

            return;
        }

        $url = str_starts_with($value, '/') && ! str_starts_with($value, '//') ? 'https://portal.invalid'.$value : $value;
        $parts = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;

        if (! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'fragment'], array_keys($parts))) {
            $fail(__('sso.errors.callback_url'));
        }
    }

    private function certificate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/\A-----BEGIN CERTIFICATE-----\s+[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----\z/', trim($value)) !== 1
            || openssl_x509_read(trim($value)) === false) {
            $fail(__('sso.errors.certificate'));
        }
    }
}
