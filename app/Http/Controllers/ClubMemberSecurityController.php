<?php

namespace App\Http\Controllers;

use App\Actions\FindClubMemberPasskey;
use App\Actions\GeneratePasskeyAuthenticationOptions;
use App\Actions\GeneratePasskeyRegistrationOptions;
use App\Models\ClubMemberAccount;
use App\Models\ClubMemberPasskey;
use App\Services\ClubMemberAuthentication;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PragmaRX\Google2FAQRCode\Google2FA;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Serializer;
use Throwable;
use Webauthn\PublicKeyCredentialDescriptor;

class ClubMemberSecurityController extends Controller
{
    public function __construct(private ClubMemberAuthentication $authentication) {}

    public function showChallenge(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has(ClubMemberAuthentication::LOGIN_CHALLENGE)) {
            return to_route('member-portal.login');
        }

        return Inertia::render('ClubMembers/Access', ['mode' => 'challenge']);
    }

    public function challenge(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        return $this->authentication->finish($request, $data['code']);
    }

    public function passkeyLoginOptions(Request $request, GeneratePasskeyAuthenticationOptions $options): JsonResponse
    {
        $optionsJson = $options->execute();
        $request->session()->forget('passkey-authentication-options');
        $request->session()->put(ClubMemberAuthentication::PASSKEY_LOGIN, [
            'options' => $optionsJson,
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);

        return JsonResponse::fromJsonString($optionsJson);
    }

    public function passkeyLogin(Request $request, FindClubMemberPasskey $findPasskey): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'json', 'max:32768']]);
        $pending = $request->session()->pull(ClubMemberAuthentication::PASSKEY_LOGIN);

        if (! isset($pending['options'], $pending['expires_at']) || $pending['expires_at'] <= now()->timestamp) {
            $this->invalidPasskey();
        }

        try {
            $account = DB::transaction(function () use ($findPasskey, $data, $pending): ?ClubMemberAccount {
                $passkey = $findPasskey->execute($data['credential'], $pending['options']);

                return $passkey?->authenticatable;
            });
        } catch (Throwable) {
            $this->invalidPasskey();
        }

        if ($account?->password === null || ! $account->member?->canUsePortal()) {
            $this->invalidPasskey();
        }

        return response()->json(['redirect' => $this->authentication->start($request, $account)->getTargetUrl()]);
    }

    public function passkeyRegistrationOptions(Request $request, GeneratePasskeyRegistrationOptions $options): JsonResponse
    {
        $data = $this->credentials($request);

        $optionsJson = $this->authentication->withCurrentAccount($this->account(), function (ClubMemberAccount $account) use ($request, $options, $data): string {
            $this->authentication->verifyCredentials($account, $data['current_password'], $data['code'] ?? null);
            $creationOptions = $options->execute($account, asJson: false);
            $creationOptions->excludeCredentials = $account->passkeys()->get()->map(
                fn (ClubMemberPasskey $passkey): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    $passkey->data->publicKeyCredentialId,
                ),
            )->all();
            $optionsJson = Serializer::make()->toJson($creationOptions);
            $this->authentication->stage($request, ClubMemberAuthentication::PASSKEY_SETUP, $account, $optionsJson);

            return $optionsJson;
        });

        return JsonResponse::fromJsonString($optionsJson);
    }

    public function storePasskey(Request $request, StorePasskeyAction $storePasskey): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'string', 'json', 'max:32768'],
        ]);
        $account = $this->account();
        $pending = $this->authentication->pending($request, ClubMemberAuthentication::PASSKEY_SETUP, $account);
        $request->session()->forget(ClubMemberAuthentication::PASSKEY_SETUP);

        if ($pending === null) {
            $this->invalidPasskey();
        }

        $passkey = $this->authentication->withCurrentAccount($account, function (ClubMemberAccount $account) use ($request, $storePasskey, $data, $pending): ClubMemberPasskey {
            try {
                return $storePasskey->execute($account, $data['credential'], $pending['payload'], $request->getHost(), ['name' => $data['name']]);
            } catch (Throwable) {
                $this->invalidPasskey();
            }
        });

        return response()->json($passkey->only('id', 'name'), 201);
    }

    public function destroyPasskey(Request $request, int $passkey): JsonResponse
    {
        $data = $this->credentials($request);
        $this->authentication->withCurrentAccount($this->account(), function (ClubMemberAccount $account) use ($passkey, $data): void {
            $key = $account->passkeys()->findOrFail($passkey);
            $this->authentication->verifyCredentials($account, $data['current_password'], $data['code'] ?? null);
            $key->delete();
        });

        return response()->json(['message' => __('member-portal.passkey_removed')]);
    }

    public function startAuthenticator(Request $request): JsonResponse
    {
        $data = $this->credentials($request);
        $account = $this->account();
        $secret = $this->authentication->withCurrentAccount($account, function (ClubMemberAccount $account) use ($request, $data): string {
            abort_if($account->getAppAuthenticationSecret() !== null, 409);
            $this->authentication->verifyCredentials($account, $data['current_password'], null);
            $secret = (new Google2FA)->generateSecretKey(32);
            $this->authentication->stage($request, ClubMemberAuthentication::AUTHENTICATOR_SETUP, $account, $secret);

            return $secret;
        });

        return response()->json([
            'secret' => $secret,
            'qr' => (new Google2FA)->getQRCodeInline(config('app.name'), $account->getAppAuthenticationHolderName(), $secret),
        ]);
    }

    public function enableAuthenticator(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);
        $account = $this->account();
        $pending = $this->authentication->pending($request, ClubMemberAuthentication::AUTHENTICATOR_SETUP, $account);

        if ($pending === null) {
            throw ValidationException::withMessages(['code' => __('member-portal.challenge_expired')]);
        }

        $codes = $this->authentication->withCurrentAccount($account, function (ClubMemberAccount $account) use ($request, $data, $pending): array {
            abort_if($account->getAppAuthenticationSecret() !== null, 409);

            $authenticator = AppAuthentication::make();
            if (! $authenticator->verifyCode($data['code'], $pending['payload'], shouldPreventCodeReuse: true)) {
                throw ValidationException::withMessages(['code' => __('member-portal.invalid_authentication_code')]);
            }

            $codes = $authenticator->generateRecoveryCodes();
            $account->saveAppAuthenticationSecret($pending['payload']);
            $authenticator->saveRecoveryCodes($account, $codes);
            $account->increment('session_version');
            $request->session()->forget(ClubMemberAuthentication::AUTHENTICATOR_SETUP);
            $this->authentication->refreshSession($request, $account);

            return $codes;
        });

        return response()->json(['codes' => $codes]);
    }

    public function disableAuthenticator(Request $request): JsonResponse
    {
        $data = $this->credentials($request);
        $this->authentication->withCurrentAccount($this->account(), function (ClubMemberAccount $account) use ($request, $data): void {
            abort_if($account->getAppAuthenticationSecret() === null, 409);
            $this->authentication->verifyCredentials($account, $data['current_password'], $data['code'] ?? null);
            $account->saveAppAuthenticationSecret(null);
            $account->saveAppAuthenticationRecoveryCodes(null);
            $account->increment('session_version');
            $this->authentication->refreshSession($request, $account);
        });

        return response()->json(['message' => __('member-portal.authenticator_disabled')]);
    }

    /** @return array{current_password: string, code?: ?string} */
    private function credentials(Request $request): array
    {
        return $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);
    }

    private function account(): ClubMemberAccount
    {
        return Auth::guard(ClubMemberAccount::GUARD)->user();
    }

    private function invalidPasskey(): never
    {
        throw ValidationException::withMessages(['credential' => __('member-portal.invalid_passkey')]);
    }
}
