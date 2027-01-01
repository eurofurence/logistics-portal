<?php

namespace App\Actions;

use App\Models\ClubMemberPasskey;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Webauthn\PublicKeyCredential;

class FindClubMemberPasskey extends FindPasskeyToAuthenticateAction
{
    protected function findPasskey(PublicKeyCredential $publicKeyCredential): ?ClubMemberPasskey
    {
        return ClubMemberPasskey::query()->where('credential_id', ClubMemberPasskey::encodeCredentialId($publicKeyCredential->rawId))
            ->lockForUpdate()->first();
    }
}
