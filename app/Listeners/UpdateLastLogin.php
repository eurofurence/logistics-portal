<?php

namespace App\Listeners;

use App\Models\LoginMethod;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

class UpdateLastLogin
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User || Auth::guard($event->guard)->viaRemember()) {
            return;
        }

        $attributes = request()->attributes;
        $login = $attributes->get(LoginMethod::REQUEST_ATTRIBUTE);
        $attributes->remove(LoginMethod::REQUEST_ATTRIBUTE);

        $event->user->forceFill([
            'last_login' => now(),
            'last_login_method' => $login['method'] ?? null,
            'last_login_sso_provider_id' => $login['provider_id'] ?? null,
        ])->save();
    }
}
