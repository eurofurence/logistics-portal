<?php

namespace App\Models;

enum LoginMethod: string
{
    public const REQUEST_ATTRIBUTE = 'portal.login_method';

    case Password = 'password';

    case Passkey = 'passkey';

    case Sso = 'sso';

    public function forCurrentRequest(?int $providerId = null): void
    {
        request()->attributes->set(self::REQUEST_ATTRIBUTE, [
            'method' => $this,
            'provider_id' => $providerId,
        ]);
    }
}
