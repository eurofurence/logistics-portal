<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class FeatureSettings extends Settings
{
    public bool $foreign_currency_bills = true;

    public static function group(): string
    {
        return 'features';
    }

    public static function repository(): ?string
    {
        return 'features';
    }
}
