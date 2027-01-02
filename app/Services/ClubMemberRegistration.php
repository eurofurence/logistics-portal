<?php

namespace App\Services;

use App\Mail\ClubMemberPortalLink;
use App\Models\ClubMember;
use App\Models\ClubMemberChange;
use App\Models\User;
use App\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

class ClubMemberRegistration
{
    private const int INVITATION_LIFETIME_HOURS = 48;

    /** @return list<array{email: string, sent_at: CarbonImmutable, version: string}> */
    public function pendingInvitations(User $actor): array
    {
        Gate::forUser($actor)->authorize('inviteNewMember', ClubMember::class);

        return $this->activeInvitations()
            ->orderByDesc('expires_at')
            ->orderBy('email_digest')
            ->get(['email', 'expires_at'])
            ->map(fn (\stdClass $invitation): array => [
                'email' => Crypt::decryptString($invitation->email),
                'sent_at' => CarbonImmutable::parse($invitation->expires_at)->subHours(self::INVITATION_LIFETIME_HOURS),
                'version' => hash('sha256', $invitation->email),
            ])
            ->all();
    }

    public function invite(string $email, User $actor): void
    {
        Gate::forUser($actor)->authorize('inviteNewMember', ClubMember::class);

        $emailDigest = $this->emailDigest($email);
        $secret = Str::random(64);

        DB::transaction(function () use ($email, $emailDigest, $secret): void {
            DB::table('club_member_invitations')->upsert([[
                'email_digest' => $emailDigest,
                'email' => Crypt::encryptString($email),
                'digest' => hash('sha256', $secret),
                'expires_at' => now()->addHours(self::INVITATION_LIFETIME_HOURS),
            ]], ['email_digest'], ['email', 'digest', 'expires_at']);

            if (! $this->send($email, new ClubMemberPortalLink('registration', route('member-portal.registration').'#token='.$secret, null))) {
                throw ValidationException::withMessages(['email' => __('members.mail_failed')]);
            }
        });
    }

    public function revokeInvitation(string $email, string $version, User $actor): bool
    {
        Gate::forUser($actor)->authorize('inviteNewMember', ClubMember::class);

        return DB::transaction(function () use ($email, $version): bool {
            $query = $this->activeInvitations()->where('email_digest', $this->emailDigest($email));
            $invitation = (clone $query)->lockForUpdate()->first(['email']);

            if ($invitation === null || hash('sha256', $invitation->email) !== $version) {
                return false;
            }

            return $query->delete() === 1;
        });
    }

    private function emailDigest(string $email): string
    {
        return hash_hmac('sha256', Str::lower($email), config('app.key'));
    }

    public function checkInvitation(#[SensitiveParameter] string $secret): void
    {
        $this->invitationEmailDigest(hash('sha256', $secret));
    }

    public function hasDeletedMemberWithEmail(string $email): bool
    {
        $normalizedEmail = Str::lower(trim($email));

        return ClubMember::onlyTrashed()->select(['id', 'email'])->lazyById()
            ->contains(fn (ClubMember $member): bool => Str::lower(trim($member->email ?? '')) === $normalizedEmail);
    }

    /** @param array<string, string|null> $profile */
    public function register(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $password, array $profile): ClubMember
    {
        $digest = hash('sha256', $secret);
        $emailDigest = $this->invitationEmailDigest($digest);

        $name = Str::lower(trim($profile['sona_name']));
        $lockKey = 'club-member-registration:'.hash_hmac('sha256', $name, config('app.key'));

        try {
            return Cache::lock($lockKey, 30)->block(5, function () use ($emailDigest, $digest, $password, $profile, $name): ClubMember {
                return DB::transaction(function () use ($emailDigest, $digest, $password, $profile, $name): ClubMember {
                    $invitations = DB::table('club_member_invitations')->where('email_digest', $emailDigest);
                    $invitation = $this->activeInvitations()->where('email_digest', $emailDigest)->lockForUpdate()->first();

                    if ($invitation === null || ! hash_equals($invitation->digest, $digest)) {
                        throw ValidationException::withMessages(['token' => __('member-portal.invalid_token')]);
                    }

                    $nameTaken = ClubMember::query()->lazyById()
                        ->contains(fn (ClubMember $member): bool => Str::lower(trim($member->sona_name)) === $name);

                    if ($nameTaken) {
                        throw ValidationException::withMessages(['sona_name' => __('member-portal.registration_name_taken')]);
                    }

                    $member = ClubMember::query()->create([
                        ...$profile,
                        'email' => Crypt::decryptString($invitation->email),
                        'joined_at' => ApplicationTime::now()->toDateString(),
                    ]);
                    $member->portalAccount()->create(['login_id' => (string) Str::uuid(), 'password' => Hash::make($password)]);
                    ClubMemberChange::recordEvent($member, ClubMemberChange::PORTAL_REGISTERED);
                    $invitations->delete();

                    return $member;
                }, 3);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['sona_name' => __('member-portal.registration_busy')]);
        }
    }

    private function invitationEmailDigest(string $digest): string
    {
        $emailDigest = $this->activeInvitations()->where('digest', $digest)->value('email_digest');

        if ($emailDigest === null) {
            throw ValidationException::withMessages(['token' => __('member-portal.invalid_token')]);
        }

        return $emailDigest;
    }

    private function activeInvitations(): Builder
    {
        return DB::table('club_member_invitations')->where('expires_at', '>', now());
    }

    public function sendConfirmation(ClubMember $member): bool
    {
        return $this->send($member->email, new ClubMemberPortalLink(
            'registration-confirmed',
            route('member-portal.login'),
            null,
        ), app()->getLocale());
    }

    private function send(string $email, ClubMemberPortalLink $mail, ?string $locale = null): bool
    {
        try {
            Mail::to($email)->locale($locale ?? app(GeneralSettings::class)->default_locale)->send($mail);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Club member registration email delivery failed', [
                'purpose' => $mail->purpose,
                'exception' => $exception::class,
                'smtp_code' => $exception instanceof UnexpectedResponseException ? $exception->getCode() : null,
            ]);

            return false;
        }
    }
}
