<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class GeneralSettings extends Settings
{
    public const CURRENCIES = [
        'EUR' => 'Euro', 'USD' => 'US Dollar', 'GBP' => 'British Pound', 'JPY' => 'Japanese Yen',
        'CHF' => 'Swiss Franc', 'CAD' => 'Canadian Dollar', 'AUD' => 'Australian Dollar', 'NZD' => 'New Zealand Dollar',
        'CNY' => 'Chinese Yuan', 'INR' => 'Indian Rupee', 'BRL' => 'Brazilian Real', 'ZAR' => 'South African Rand',
        'KRW' => 'South Korean Won', 'MXN' => 'Mexican Peso', 'SEK' => 'Swedish Krona', 'NOK' => 'Norwegian Krone',
        'DKK' => 'Danish Krone', 'PLN' => 'Polish Zloty', 'TRY' => 'Turkish Lira', 'SGD' => 'Singapore Dollar',
        'HKD' => 'Hong Kong Dollar', 'THB' => 'Thai Baht', 'IDR' => 'Indonesian Rupiah', 'MYR' => 'Malaysian Ringgit',
    ];

    public string $system_currency = 'EUR';

    public string $timezone = 'Europe/Berlin';

    public string $default_locale = 'en';

    public string $dashboard_url = 'https://identity.eurofurence.org';

    public ?string $site_name = null;

    public ?string $site_description = null;

    public ?string $seo_keywords = null;

    public bool $search_engine_indexing = false;

    public bool $homepage_overview_enabled = true;

    public bool $homepage_guide_enabled = true;

    public bool $homepage_overview_orders = true;

    public bool $homepage_overview_bills = true;

    public bool $homepage_overview_wishlists = true;

    public bool $homepage_overview_inventory = true;

    public bool $homepage_guide_orders = true;

    public bool $homepage_guide_bills = true;

    public bool $homepage_guide_wishlists = true;

    public bool $homepage_guide_inventory = true;

    public ?string $homepage_title = null;

    public ?string $homepage_intro = null;

    public ?string $homepage_orders_description = null;

    public ?string $homepage_bills_description = null;

    public ?string $homepage_wishlists_description = null;

    public ?string $homepage_inventory_description = null;

    public function displayName(): string
    {
        return filled($this->site_name) ? $this->site_name : config('app.name');
    }

    /** @return array<string, string> */
    public static function currencyOptions(): array
    {
        $options = [];

        foreach (self::CURRENCIES as $code => $name) {
            $options[$code] = $code.' – '.$name;
        }

        return $options;
    }

    public static function group(): string
    {
        return 'general';
    }
}
