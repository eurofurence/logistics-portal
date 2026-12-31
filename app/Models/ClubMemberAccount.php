<?php

namespace App\Models;

use Database\Factories\ClubMemberAccountFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;

class ClubMemberAccount extends Authenticatable implements HasAppAuthentication, HasAppAuthenticationRecovery, HasPasskeys
{
    /** @use HasFactory<ClubMemberAccountFactory> */
    use HasFactory;

    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;

    public const GUARD = 'club_member';

    public const SESSION_VERSION = 'club_member_session_version';

    public const PASSWORD_MIN_LENGTH = 12;

    public const PASSWORD_MAX_BYTES = 72;

    protected $fillable = ['login_id', 'password'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'session_version' => 'integer'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(ClubMember::class, 'club_member_id');
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(ClubMemberToken::class);
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(ClubMemberPasskey::class, 'authenticatable_id');
    }

    public function getPassKeyId(): string
    {
        return $this->login_id;
    }

    public function getPassKeyName(): string
    {
        return $this->member->sona_name;
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->member->sona_name;
    }

    public function getPassKeyDisplayName(): string
    {
        return $this->getPassKeyName();
    }
}
