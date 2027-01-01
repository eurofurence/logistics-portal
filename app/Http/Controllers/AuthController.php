<?php

namespace App\Http\Controllers;

use App\Models\SsoProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function logout(Request $request): RedirectResponse
    {
        $identitySession = $request->session()->get('sso.session_provider') === SsoProvider::IDENTITY;
        $this->endSession($request);

        return $identitySession
            ? redirect()->away('https://identity.eurofurence.org/oauth2/sessions/logout')
            : to_route('filament.app.auth.login');
    }

    public function logoutCallback(Request $request): RedirectResponse
    {
        if ($request->session()->get('sso.session_provider') === SsoProvider::IDENTITY) {
            $this->endSession($request);
        }

        return to_route('filament.app.auth.login');
    }

    private function endSession(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
