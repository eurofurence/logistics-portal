<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class SecuritySettings extends Settings
{
    public const int MAX_FAILED_LOGIN_ATTEMPTS = 255;

    public int $failed_login_lockout_threshold = 4;

    public static function group(): string
    {
        return 'security';
    }
}
