<?php

namespace App\Filament\Pages\Auth;

use App\Models\LoginMethod;
use App\Models\SsoProvider;
use App\Models\User;
use App\Models\Whitelist;
use App\Services\SsoAccounts;
use App\Services\SsoException;
use App\Settings\LoginSettings;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Exceptions\NoDefaultPanelSetException;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelPasskeys\Events\PasskeyUsedToAuthenticateEvent;
use Spatie\LaravelPasskeys\Http\Requests\AuthenticateUsingPasskeysRequest;
use Spatie\LaravelPasskeys\Models\Passkey;

class Login extends \Filament\Auth\Pages\Login
{
    public function mount(): void
    {
        parent::mount();

        $user = match (true) {
            session()->has('sso.pending') => $this->getPendingSsoUser(),
            session()->has('passkeys.pending') => $this->getPendingPasskey()->authenticatable,
            default => null,
        };

        if ($user) {
            $this->userUndertakingMultiFactorAuthentication = encrypt([
                'identifier' => $user->getAuthIdentifier(),
                'userKey' => Filament::getUserScopedAuthIdentifier($user),
                'passwordKey' => $this->getUserUndertakingMultiFactorAuthenticationPasswordKey($user),
            ]);
            $this->getMultiFactorChallenge()->beforeChallenge($user);
            $this->multiFactorChallengeForm->fill();
        }
    }

    public function authenticate(): ?LoginResponse
    {
        if (session()->has('sso.pending')) {
            return $this->authenticateWithSso();
        }

        if (! session()->has('passkeys.pending')) {
            return $this->authenticateWithPassword();
        }

        $passkey = $this->getPendingPasskey();
        $user = $passkey->authenticatable;

        if (! $this->validateExternalSecondFactor($user)) {
            return null;
        }

        $passkey = $this->getPendingPasskey();
        $pending = session()->pull('passkeys.pending');
        LoginMethod::Passkey->forCurrentRequest();
        Filament::auth()->login($passkey->authenticatable, $pending['remember']);
        session()->regenerate();
        event(new PasskeyUsedToAuthenticateEvent($passkey, AuthenticateUsingPasskeysRequest::createFrom(request())));

        return app(LoginResponse::class);
    }

    private function authenticateWithSso(): ?LoginResponse
    {
        $user = $this->getPendingSsoUser();

        if ($this->getUserUndertakingMultiFactorAuthentication()?->getAuthIdentifier() !== $user->getAuthIdentifier()) {
            session()->forget('sso.pending');
            $this->throwFailureValidationException();
        }

        if (! $this->validateExternalSecondFactor($user)) {
            return null;
        }

        $user = $this->getPendingSsoUser();
        $provider = SsoProvider::query()->findOrFail(session()->pull('sso.pending')['provider']);
        session()->forget('sso.flows');
        session()->put('sso.session_provider', $provider->legacy_key);
        LoginMethod::Sso->forCurrentRequest($provider->id);
        Filament::auth()->login($user);
        session()->regenerate();

        return app(LoginResponse::class);
    }

    private function validateExternalSecondFactor(User $user): bool
    {
        if (! $this->getMultiFactorChallenge()->hasEnabledProviders($user)) {
            return true;
        }

        if ($this->isMultiFactorChallengeRateLimited($user)) {
            return false;
        }

        try {
            $this->multiFactorChallengeForm->validate();
        } catch (ValidationException $exception) {
            $this->fireFailedEvent(Filament::auth(), $user, []);

            throw $exception;
        }

        return true;
    }

    private function getPendingSsoUser(): User
    {
        $pending = session('sso.pending');
        $panel = Filament::getCurrentOrDefaultPanel();
        $user = User::query()->find($pending['user_id'] ?? null);
        $provider = SsoProvider::query()->find($pending['provider'] ?? null);

        try {
            if (! $user || ! $provider?->enabled || ($pending['revision'] ?? null) !== $provider->revision
                || ($pending['panel'] ?? null) !== $panel->getId() || ($pending['expires_at'] ?? 0) < now()->timestamp
                || ! $user->canAccessPanel($panel) || ! $provider->identities()->where('user_id', $user->id)->exists()
                || ! $this->getMultiFactorChallenge()->hasEnabledProviders($user)) {
                throw new SsoException('expired');
            }

            app(SsoAccounts::class)->ensureAllowed($user);

            return $user;
        } catch (SsoException) {
            session()->forget('sso.pending');
            $this->throwFailureValidationException();
        }
    }

    private function authenticateWithPassword(): ?LoginResponse
    {
        LoginMethod::Password->forCurrentRequest();

        try {
            return parent::authenticate();
        } catch (ValidationException $exception) {
            foreach (array_keys($exception->errors()) as $field) {
                if (str_starts_with($field, 'data.multiFactor.')) {
                    $this->fireFailedEvent(Filament::auth(), $this->getUserUndertakingMultiFactorAuthentication(), []);
                    break;
                }
            }

            throw $exception;
        } finally {
            request()->attributes->remove(LoginMethod::REQUEST_ATTRIBUTE);
        }
    }

    /**
     * @throws NoDefaultPanelSetException
     */
    protected function getPendingPasskey(): Passkey
    {
        $pending = session('passkeys.pending');
        $settings = app(LoginSettings::class);
        $panel = Filament::getCurrentOrDefaultPanel();
        $passkey = is_array($pending) ? Passkey::find($pending['passkey_id']) : null;
        $user = $passkey?->authenticatable;

        if (! $settings->passkeys_enabled || ! ($user instanceof User)
            || $user->id !== ($pending['user_id'] ?? null)
            || ($pending['panel'] ?? null) !== $panel->getId()
            || ($pending['expires_at'] ?? 0) < now()->timestamp
            || $user->locked || ! $user->canAccessPanel($panel)
            || ($settings->whitelist_active && ! Whitelist::where('email', $user->email)->exists())) {
            session()->forget('passkeys.pending');
            $this->throwFailureValidationException();
        }

        return $passkey;
    }

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        return $schema->components([
            ...$schema->getComponents(),
            Callout::make(__('member-portal.staff_login_hint'))
                ->visible(fn (): bool => app(LoginSettings::class)->member_portal_login_hint)
                ->info()
                ->color(null)
                ->iconSize(IconSize::Small)
                ->actions([
                    Action::make('memberPortalLogin')
                        ->label(__('member-portal.staff_login_link'))
                        ->icon(Heroicon::OutlinedArrowRightOnRectangle)
                        ->url(route('member-portal.login'))
                        ->link(),
                ]),
        ]);
    }

    protected function getFormActions(): array
    {
        $actions = parent::getFormActions();

        $panel = Filament::getCurrentOrDefaultPanel();

        foreach (SsoProvider::query()->where('enabled', true)->orderBy('name')->get() as $provider) {
            $actions[] = Action::make('sso_login_'.$provider->id)
                ->url(route('sso.login', ['provider' => $provider, 'panel' => $panel->getId()]))
                ->label(__('sso.login_with', ['provider' => $provider->name]))
                ->icon($provider->displayIcon())
                ->color('gray');
        }

        return $actions;
    }

    protected function getMultiFactorChallengeFormActions(): array
    {
        $actions = parent::getMultiFactorChallengeFormActions();

        if (session()->has('sso.pending')) {
            $actions[] = Action::make('cancelSso')->label(__('sso.cancel'))->icon('heroicon-o-x-mark')
                ->color('gray')->action(function (): void {
                    session()->forget('sso.pending');
                    $this->redirect(Filament::getLoginUrl());
                });
        }

        return $actions;
    }
}
