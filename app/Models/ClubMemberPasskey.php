<?php

namespace App\Models;

use Database\Factories\ClubMemberPasskeyFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\LaravelPasskeys\Models\Passkey;
use Spatie\LaravelPasskeys\Support\Serializer;
use Webauthn\PublicKeyCredentialSource;

class ClubMemberPasskey extends Passkey
{
    protected $hidden = ['credential_id', 'data'];

    public function authenticatable(): BelongsTo
    {
        return $this->belongsTo(ClubMemberAccount::class);
    }

    public function data(): Attribute
    {
        return new Attribute(
            get: parent::data()->get,
            set: fn (PublicKeyCredentialSource $credential): array => [
                'credential_id' => self::encodeCredentialId($credential->publicKeyCredentialId),
                'data' => Serializer::make()->toJson($credential),
            ],
        );
    }

    public static function encodeCredentialId(string $raw): string
    {
        return hash('sha256', $raw);
    }

    protected static function newFactory(): ClubMemberPasskeyFactory
    {
        return ClubMemberPasskeyFactory::new();
    }
}
