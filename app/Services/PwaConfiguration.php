<?php

namespace App\Services;

use App\Settings\GeneralSettings;
use App\Settings\ThemeSettings;
use Throwable;

class PwaConfiguration
{
    public const ICON_SIZES = [192, 512];

    public function name(): string
    {
        try {
            $name = app(GeneralSettings::class)->site_name;

            return filled($name) ? $name : 'Portal';
        } catch (Throwable) {
            return 'Portal';
        }
    }

    public function iconUrl(int $size): string
    {
        $path = $this->configuredIconPath();

        return $path === null
            ? $this->defaultIconUrl($size)
            : route('pwa.icon', ['size' => $size, 'v' => hash('sha256', $path)], absolute: false);
    }

    public function defaultIconUrl(int $size): string
    {
        return "/images/pwa-{$size}.png";
    }

    public function configuredIconPath(): ?string
    {
        try {
            $path = app(ThemeSettings::class)->favicon;
        } catch (Throwable) {
            return null;
        }

        return $path !== null && ! str_contains($path, '\\') && $path === 'site_icon/'.basename($path) ? $path : null;
    }

    /** @return array<string, array<string, string>> */
    public function translations(): array
    {
        $translations = [];

        foreach (array_keys(config('app.available_locales')) as $locale) {
            foreach (['title', 'message', 'retry', 'description'] as $key) {
                $translations[$locale][$key] = trans('pwa.'.$key, [], $locale);
            }
        }

        return $translations;
    }
}
