<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ClubMemberPortal;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBulkClubMemberPortalAccess implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $memberId,
        public int $staffId,
        public string $recipient,
        public ?int $resetSessionVersion,
    ) {}

    public function handle(ClubMemberPortal $portal): void
    {
        $staff = User::find($this->staffId);
        if ($staff === null || $staff->locked) {
            return;
        }

        $portal->sendBulkAccess($this->memberId, $staff, $this->recipient, $this->resetSessionVersion);
    }
}
