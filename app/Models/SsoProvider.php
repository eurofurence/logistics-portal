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
