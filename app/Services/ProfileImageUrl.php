<?php

namespace App\Services;

class ProfileImageUrl
{
    public const MAX_LENGTH = 2048;

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $url = trim($value);
        $parts = strlen($url) <= self::MAX_LENGTH && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;

        return strtolower($parts['scheme'] ?? '') === 'https' && isset($parts['host'])
            && ! array_intersect(['user', 'pass', 'fragment'], array_keys($parts)) ? $url : null;
    }
}
