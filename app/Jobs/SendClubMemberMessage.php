<?php

namespace App\Jobs;

use App\Mail\ClubMemberMessage;
use App\Models\ClubMember;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class SendClubMemberMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $memberId,
        public int $staffId,
        public string $recipient,
        public string $subject,
        public string $body,
        public string $replyTo,
    ) {}

    public function handle(): void
    {
        $member = ClubMember::find($this->memberId);
        $staff = User::find($this->staffId);

        if ($member === null || $staff === null || $staff->locked || Gate::forUser($staff)->denies('bulkSendEmail', $member)) {
            return;
        }

        $currentEmail = trim($member->email ?? '');
        if (Str::lower($currentEmail) !== Str::lower($this->recipient)) {
            return;
        }

        Mail::to($currentEmail)->send(new ClubMemberMessage($this->subject, $this->body, collect(), $this->replyTo));
    }
}
