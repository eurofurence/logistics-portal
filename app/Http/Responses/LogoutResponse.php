<?php

namespace App\Http\Responses;

use App\Models\SsoProvider;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;

class LogoutResponse implements \Filament\Auth\Http\Responses\Contracts\LogoutResponse
{
    public function toResponse($request): RedirectResponse
    {
        if ($request->attributes->get('sso.logout_provider') === SsoProvider::IDENTITY) {
            return redirect()->away('https://identity.eurofurence.org');
        }

        return redirect()->to(Filament::getLoginUrl());
    }
}
