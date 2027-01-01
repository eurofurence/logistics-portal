<?php

namespace App\Http\Middleware;

use App\Models\ClubMemberAccount;
use App\Services\ClubMemberAuthentication;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureClubMemberAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = Auth::guard(ClubMemberAccount::GUARD)->user();

        if (! $account instanceof ClubMemberAccount) {
            return $this->unauthenticated($request);
        }

        if (! $account->member?->canUsePortal()
            || $account->password === null
            || $request->session()->get(ClubMemberAccount::SESSION_VERSION) !== $account->session_version) {
            self::forget($request);

            return $this->unauthenticated($request);
        }

        return $next($request);
    }

    private function unauthenticated(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => __('member-portal.challenge_expired')], 401);
        }

        return to_route('member-portal.login');
    }

    public static function forget(Request $request): void
    {
        Auth::guard(ClubMemberAccount::GUARD)->logoutCurrentDevice();
        $request->session()->forget([
            ClubMemberAccount::SESSION_VERSION,
            ClubMemberAuthentication::LOGIN_CHALLENGE,
            ClubMemberAuthentication::AUTHENTICATOR_SETUP,
            ClubMemberAuthentication::PASSKEY_SETUP,
            ClubMemberAuthentication::PASSKEY_LOGIN,
        ]);
        $request->session()->regenerate(true);
    }
}
