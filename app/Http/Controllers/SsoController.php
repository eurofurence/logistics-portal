<?php

namespace App\Http\Controllers;

use App\Filament\Admin\Pages\ManageLogin;
use App\Models\LoginMethod;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\OpenIdConnect;
use App\Services\SamlAuthentication;
use App\Services\SsoAccounts;
use App\Services\SsoException;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class SsoController extends Controller
{
    public function __construct(
        private readonly OpenIdConnect $oidc,
        private readonly SamlAuthentication $saml,
        private readonly SsoAccounts $accounts,
    ) {}

    public function login(Request $request, SsoProvider $provider, string $panel): RedirectResponse
    {
        abort_unless(in_array($panel, ['app', 'admin'], true), 404);

        return $this->start($request, $provider, 'login', $panel);
    }

    public function legacyLogin(Request $request): RedirectResponse
    {
        return $this->login($request, $this->legacyProvider(), 'app');
    }

    public function link(Request $request, SsoProvider $provider, string $panel): RedirectResponse
    {
        abort_unless(in_array($panel, ['app', 'admin'], true), 404);

        return $this->start($request, $provider, 'link', $panel);
    }

    public function test(Request $request, SsoProvider $provider): RedirectResponse
    {
        return $this->start($request, $provider, 'test', 'admin');
    }

    public function legacyCallback(Request $request): RedirectResponse
    {
        return $this->oidcCallback($request, $this->legacyProvider());
    }

    public function oidcCallback(Request $request, SsoProvider $provider): RedirectResponse
    {
        abort_unless($provider->protocol === SsoProvider::OIDC, 404);
        $state = $request->query('state');
        $flow = $this->consumeFlow($request, $provider, $state);

        try {
            $this->authorizeFlow($request, $provider, $flow);

            if ($request->query('error') !== null) {
                throw new SsoException('denied');
            }

            $code = $request->query('code');
            $issuer = $request->query('iss');

            if (! is_string($code) || $code === '' || strlen($code) > 4096
                || ($issuer !== null && $issuer !== $flow['metadata']['issuer'])) {
                throw new SsoException('token');
            }

            return $this->finish($request, $provider, $flow, $this->oidc->complete($provider, $flow, $code));
        } catch (SsoException $exception) {
            return $this->failure($exception, $flow);
        }
    }

    public function samlPost(Request $request, SsoProvider $provider): RedirectResponse
    {
        abort_unless($provider->protocol === SsoProvider::SAML, 404);
        $state = $request->input('RelayState');
        $assertion = $request->input('SAMLResponse');
        abort_unless($this->validState($state) && is_string($assertion) && strlen($assertion) <= 262144, 400, __('sso.errors.assertion'));

        $receipt = Str::random(48);
        Cache::put($this->receiptKey($provider, $receipt), Crypt::encryptString(json_encode([
            'state' => $state,
            'assertion' => $assertion,
        ], JSON_THROW_ON_ERROR)), now()->addMinute());

        // The cross-site POST stays sessionless so the browser brings its original session to the GET.
        return redirect()->route('sso.saml.complete', ['provider' => $provider, 'receipt' => $receipt], 303)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function samlCallback(Request $request, SsoProvider $provider): RedirectResponse
    {
        abort_unless($provider->protocol === SsoProvider::SAML, 404);
        $receipt = $request->query('receipt');
        abort_unless($this->validState($receipt), 400, __('sso.errors.expired'));
        $key = $this->receiptKey($provider, $receipt);
        $encrypted = Cache::get($key);
        abort_unless(is_string($encrypted), 400, __('sso.errors.expired'));
        $payload = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        $flow = $this->consumeFlow($request, $provider, $payload['state']);
        Cache::forget($key);

        try {
            $this->authorizeFlow($request, $provider, $flow);

            return $this->finish($request, $provider, $flow, $this->saml->complete($provider, $flow['request_id'], $payload['assertion']));
        } catch (SsoException $exception) {
            return $this->failure($exception, $flow);
        }
    }

    public function metadata(SsoProvider $provider): Response
    {
        abort_unless($provider->protocol === SsoProvider::SAML, 404);

        return response($this->saml->metadata($provider), 200, ['Content-Type' => 'application/samlmetadata+xml']);
    }

    private function start(Request $request, SsoProvider $provider, string $purpose, string $panel): RedirectResponse
    {
        $flow = [
            'provider' => $provider->id,
            'revision' => $provider->revision,
            'purpose' => $purpose,
            'panel' => $panel,
            'user' => $request->user()?->id,
            'expires_at' => now()->addMinutes(5)->timestamp,
        ];

        try {
            $this->authorizeFlow($request, $provider, $flow);
            $state = Str::random(48);
            $protocol = $provider->protocol === SsoProvider::SAML ? $this->saml : $this->oidc;
            $result = $protocol->start($provider, $state, $purpose !== 'login');

            $pending = $request->session()->get('sso.flows', []);
            $pending = array_slice(array_filter($pending, fn (array $item): bool => $item['expires_at'] >= now()->timestamp), -7, preserve_keys: true);
            $pending[$state] = $flow + array_diff_key($result, ['url' => true]);
            $request->session()->put('sso.flows', $pending);

            return redirect()->away($result['url'])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (SsoException $exception) {
            return $this->failure($exception, $flow);
        }
    }

    private function consumeFlow(Request $request, SsoProvider $provider, mixed $state): array
    {
        abort_unless($this->validState($state), 400, __('sso.errors.expired'));
        $flow = $request->session()->get('sso.flows.'.$state);
        abort_unless(is_array($flow) && $flow['provider'] === $provider->id, 400, __('sso.errors.expired'));
        $request->session()->forget('sso.flows.'.$state);

        return $flow;
    }

    private function authorizeFlow(Request $request, SsoProvider $provider, array $flow): void
    {
        $user = $request->user();
        $panel = Filament::getPanel($flow['panel']);

        abort_unless($flow['user'] === $user?->id, 403);

        if ($flow['purpose'] === 'test') {
            abort_unless(ManageLogin::canManageSso($user), 403);
        } elseif ($flow['purpose'] === 'link') {
            abort_unless($user instanceof User && $user->canAccessPanel($panel), 403);
        } else {
            abort_unless($user === null, 403);
        }

        if ($flow['expires_at'] < now()->timestamp || $provider->revision !== $flow['revision']) {
            throw new SsoException('expired');
        }

        if (! $provider->enabled && $flow['purpose'] !== 'test') {
            throw new SsoException('disabled', 404);
        }
    }

    private function finish(Request $request, SsoProvider $provider, array $flow, array $claims): RedirectResponse
    {
        $this->authorizeFlow($request, $provider->fresh(), $flow);
        $email = $claims['email'] ?? null;

        if (! is_string($email) || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new SsoException('email');
        }

        if ($flow['purpose'] === 'test') {
            Notification::make()->success()->title(__('sso.test_success'))->body($email)->send();

            return $this->settingsRedirect();
        }

        $panel = Filament::getPanel($flow['panel']);
        $user = $this->accounts->resolve($provider, $claims, $flow['purpose'] === 'link' ? $request->user() : null, $panel);

        if ($flow['purpose'] === 'link') {
            Notification::make()->success()->title(__('sso.linked'))->send();

            return $this->profileRedirect($flow['panel']);
        }

        Filament::setCurrentPanel($panel);

        if (MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            $request->session()->forget('passkeys.pending');
            $request->session()->put('sso.pending', [
                'user_id' => $user->id,
                'provider' => $provider->id,
                'revision' => $provider->revision,
                'panel' => $panel->getId(),
                'expires_at' => now()->addMinutes(5)->timestamp,
            ]);

            return redirect()->to($panel->getLoginUrl());
        }

        $request->session()->forget(['sso.pending', 'passkeys.pending', 'sso.flows']);
        $request->session()->put('sso.session_provider', $provider->legacy_key);
        LoginMethod::Sso->forCurrentRequest($provider->id);
        Filament::auth()->login($user);
        $request->session()->regenerate();

        return $panel->getId() === 'app'
            ? to_route('filament.app.pages.dashboard')
            : redirect()->to($panel->getUrl());
    }

    private function failure(SsoException $exception, array $flow): RedirectResponse
    {
        $message = __('sso.errors.'.$exception->reason);

        if ($flow['purpose'] === 'test' || $flow['purpose'] === 'link') {
            Notification::make()->danger()->title(__('sso.failed'))->body($message)->send();

            return $flow['purpose'] === 'test' ? $this->settingsRedirect() : $this->profileRedirect($flow['panel']);
        }

        if ($exception->status >= 403) {
            abort($exception->status, $message);
        }

        Notification::make()->danger()->title(__('sso.failed'))->body($message)->send();

        return redirect()->to(Filament::getPanel($flow['panel'])->getLoginUrl());
    }

    private function settingsRedirect(): RedirectResponse
    {
        return redirect()->to(ManageLogin::getUrl(['tab' => 'sso'], panel: 'admin'));
    }

    private function profileRedirect(string $panel): RedirectResponse
    {
        return redirect()->to(Filament::getPanel($panel)->getProfileUrl().'?tab=sso');
    }

    private function receiptKey(SsoProvider $provider, string $receipt): string
    {
        return 'sso:saml:'.$provider->id.':'.$receipt;
    }

    private function validState(mixed $state): bool
    {
        return is_string($state) && preg_match('/\A[a-zA-Z0-9]{48}\z/', $state) === 1;
    }

    private function legacyProvider(): SsoProvider
    {
        return SsoProvider::query()->where('legacy_key', SsoProvider::IDENTITY)->firstOrFail();
    }
}
