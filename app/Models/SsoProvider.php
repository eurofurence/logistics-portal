<?php

namespace App\Models;

use Database\Factories\SsoProviderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SsoProvider extends Model
{
    /** @use HasFactory<SsoProviderFactory> */
    use HasFactory;

    public const IDENTITY = 'identity';

    public const OIDC = 'oidc';

    public const SAML = 'saml';

    public const DEFAULT_ICON = 'heroicon-o-cursor-arrow-rays';

    public const ICONS = [
        'heroicon-o-key' => 'key',
        'heroicon-o-shield-check' => 'shield',
        'heroicon-o-identification' => 'identification',
        'heroicon-o-building-office' => 'building',
        'heroicon-o-globe-alt' => 'globe',
        'heroicon-o-user-circle' => 'user',
        'heroicon-o-finger-print' => 'fingerprint',
        'heroicon-o-link' => 'link',
    ];

    protected $attributes = ['enabled' => false];

    protected $fillable = ['name', 'protocol', 'enabled', 'configuration', 'legacy_key'];

    protected $hidden = ['configuration'];

    protected static function booted(): void
    {
        static::saving(function (self $provider): void {
            if (! $provider->exists || $provider->isDirty(['enabled', 'protocol', 'configuration'])) {
                $provider->revision = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'configuration' => 'encrypted:array'];
    }

    public function identities(): HasMany
    {
        return $this->hasMany(SsoIdentity::class);
    }

    public function isIdentity(): bool
    {
        return $this->legacy_key === self::IDENTITY;
    }

    public static function iconFor(mixed $icon): string
    {
        return is_string($icon) && isset(self::ICONS[$icon]) ? $icon : self::DEFAULT_ICON;
    }

    public function displayIcon(): string
    {
        return self::iconFor($this->configuration['icon'] ?? null);
    }

    /** @return array{external_id: string, email: string, email_verified: ?string, name: string, avatar: string, groups: string} */
    public function oidcProfileClaims(): array
    {
        $configuration = $this->configuration;
        $email = $configuration['email_attribute'] ?? 'email';

        return [
            'external_id' => $configuration['external_id_attribute'] ?? 'sub',
            'email' => $email,
            'email_verified' => $configuration['email_verified_attribute'] ?? ($email === 'email' ? 'email_verified' : null),
            'name' => $configuration['name_attribute'] ?? 'name',
            'avatar' => $configuration['avatar_attribute'] ?? ($this->isIdentity() ? 'avatar' : 'picture'),
            'groups' => $configuration['groups_attribute'] ?? 'groups',
        ];
    }

    public function callbackUrl(): string
    {
        if ($this->isIdentity()) {
            $callback = $this->configuration['redirect_uri'] ?? null;

            if (blank($callback)) {
                return $this->portalUrl('auth.login.callback');
            }

            return str_starts_with($callback, '/')
                ? rtrim(config('app.url'), '/').'/'.ltrim($callback, '/')
                : $callback;
        }

        return $this->portalUrl($this->protocol === self::SAML ? 'sso.saml.acs' : 'sso.oidc.callback');
    }

    public function entityId(): string
    {
        return $this->portalUrl('sso.saml.metadata');
    }

    private function portalUrl(string $route): string
    {
        $parameters = $route === 'auth.login.callback' ? [] : ['provider' => $this];

        return rtrim(config('app.url'), '/').route($route, $parameters, absolute: false);
    }
}
