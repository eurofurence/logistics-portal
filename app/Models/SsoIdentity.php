<?php

namespace App\Models;

use Database\Factories\SsoIdentityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SsoIdentity extends Model
{
    /** @use HasFactory<SsoIdentityFactory> */
    use HasFactory;

    protected $fillable = ['sso_provider_id', 'user_id', 'subject_hash', 'profile'];

    protected $hidden = ['profile'];

    protected function casts(): array
    {
        return ['profile' => 'encrypted:array'];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(SsoProvider::class, 'sso_provider_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
