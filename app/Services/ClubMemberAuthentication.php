<?php

namespace App\Services;

use App\Models\ClubMember;
use App\Models\ClubMemberAccount;
use Closure;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class ClubMemberAuthentication
{
    public const LOGIN_CHALLENGE = 'club_member_login_challenge';

    public const AUTHENTICATOR_SETUP = 'club_member_authenticator_setup';

    public const PASSKEY_SETUP = 'club_member_passkey_setup';

    public const PASSKEY_LOGIN = 'club_member_passkey_login';

    public function start(Request $request, ClubMemberAccount $account, bool $alreadyAuthenticated = false): RedirectResponse
    {
        $request->session()->forget([self::LOGIN_CHALLENGE, self::AUTHENTICATOR_SETUP, self::PASSKEY_SETUP, self::PASSKEY_LOGIN]);

        if ($account->getAppAuthenticationSecret() !== null) {
            Auth::guard(ClubMemberAccount::GUARD)->logoutCurrentDevice();
            $request->session()->forget(ClubMemberAccount::SESSION_VERSION);
            $request->session()->regenerate(true);
            $this->stage($request, self::LOGIN_CHALLENGE, $account);

            return to_route('member-portal.challenge');
        }

        if (! $alreadyAuthenticated) {
            Auth::guard(ClubMemberAccount::GUARD)->login($account);
        }
        $this->refreshSession($request, $account);

        return to_route('member-portal.profile');
    }

    public function finish(Request $request, #[SensitiveParameter] string $code): RedirectResponse
    {
        $pending = $request->session()->get(self::LOGIN_CHALLENGE);
        $account = isset($pending['account_id']) ? ClubMemberAccount::find($pending['account_id']) : null;

        if ($account === null || $this->pending($request, self::LOGIN_CHALLENGE, $account) === null) {
            $request->session()->forget(self::LOGIN_CHALLENGE);

            return to_route('member-portal.login')->with('member_portal_status', __('member-portal.challenge_expired'));
        }

        $account = $this->withCurrentAccount($account, function (ClubMemberAccount $account) use ($code): ClubMemberAccount {
            abort_if($account->getAppAuthenticationSecret() === null, 403);
            $this->verifySecondFactor($account, $code);

            return $account;
        });

        $request->session()->forget(self::LOGIN_CHALLENGE);
        Auth::guard(ClubMemberAccount::GUARD)->login($account);
        $this->refreshSession($request, $account);

        return to_route('member-portal.profile');
    }

    public function refreshSession(Request $request, ClubMemberAccount $account): void
    {
        $request->session()->put(ClubMemberAccount::SESSION_VERSION, $account->session_version);
        $request->session()->regenerate(true);
    }

    public function stage(Request $request, string $key, ClubMemberAccount $account, ?string $payload = null): void
    {
        $request->session()->put($key, [
            'account_id' => $account->id,
            'version' => $account->session_version,
            'expires_at' => now()->addMinutes(5)->timestamp,
            'payload' => $payload,
        ]);
    }

    /** @return array{account_id: int, version: int, expires_at: int, payload: ?string}|null */
    public function pending(Request $request, string $key, ClubMemberAccount $account): ?array
    {
        $pending = $request->session()->get($key);

        return isset($pending['account_id'], $pending['version'], $pending['expires_at'])
            && $pending['account_id'] === $account->id && $pending['version'] === $account->session_version
            && $pending['expires_at'] > now()->timestamp ? $pending : null;
    }

    public function withCurrentAccount(ClubMemberAccount $account, Closure $operation): mixed
    {
        return DB::transaction(function () use ($account, $operation): mixed {
            $member = ClubMember::query()->lockForUpdate()->find($account->club_member_id);
            $currentAccount = ClubMemberAccount::query()->lockForUpdate()->find($account->id);

            abort_unless($member?->canUsePortal() && $currentAccount?->password !== null
                && $currentAccount->session_version === $account->session_version, 403);

            return $operation($currentAccount);
        });
    }

    public function verifyCredentials(ClubMemberAccount $account, #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $code): void
    {
        if (strlen($password) > ClubMemberAccount::PASSWORD_MAX_BYTES || str_contains($password, "\0")
            || ! Hash::check($password, $account->password)) {
            throw ValidationException::withMessages(['current_password' => __('member-portal.invalid_current_password')]);
        }

        if ($account->getAppAuthenticationSecret() !== null) {
            $this->verifySecondFactor($account, $code ?? '');
        }
    }

    private function verifySecondFactor(ClubMemberAccount $account, #[SensitiveParameter] string $code): void
    {
        $authentication = AppAuthentication::make();
        $valid = match (true) {
            preg_match('/\A[0-9]{6}\z/', $code) === 1 => $authentication->verifyCode($code, $account->getAppAuthenticationSecret(), shouldPreventCodeReuse: true),
            preg_match('/\A[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\z/', $code) === 1 => $authentication->verifyRecoveryCode($code, $account),
            default => false,
        };

        if (! $valid) {
            throw ValidationException::withMessages(['code' => __('member-portal.invalid_authentication_code')]);
        }
    }
}
