<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClubMemberChange extends Model
{
    public const string MEMBER_CREATED = 'member_created';

    public const string PORTAL_REGISTERED = 'portal_registered';

    public const string PORTAL_ACCOUNT_CREATED = 'portal_account_created';

    public const string PORTAL_ACTIVATION_SENT = 'portal_activation_sent';

    public const string PORTAL_ACCESS_SENT = 'portal_access_sent';

    public const string PORTAL_ACCESS_RESET = 'portal_access_reset';

    public const string PORTAL_ACTIVATED = 'portal_activated';

    protected $fillable = ['field', 'previous_value', 'new_value', 'staff_id', 'changed_by_member'];

    protected $hidden = ['previous_value', 'new_value'];

    public static function recordEvent(ClubMember $member, string $event, ?User $staff = null): void
    {
        $member->changes()->create([
            'field' => $event,
            'staff_id' => $staff?->id,
            'changed_by_member' => $staff === null,
        ]);
    }

    protected function casts(): array
    {
        return [
            'previous_value' => 'encrypted',
            'new_value' => 'encrypted',
            'changed_by_member' => 'boolean',
        ];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
