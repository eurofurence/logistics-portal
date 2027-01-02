<?php

namespace App\Filament\App\Resources\ClubMembers\Actions;

use App\Jobs\SendBulkClubMemberPortalAccess;
use App\Models\ClubMember;
use App\Services\ClubMemberPortal;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendClubMemberInvitation
{
    public static function makeBulk(): BulkAction
    {
        return self::bulkAction(reset: false);
    }

    public static function makeBulkReset(): BulkAction
    {
        return self::bulkAction(reset: true);
    }

    private static function bulkAction(bool $reset): BulkAction
    {
        $ability = $reset ? 'bulkResetPortalAccess' : 'bulkSendPortalInvitation';

        return BulkAction::make($ability)
            ->label(__($reset ? 'member-portal.bulk_reset_access' : 'member-portal.bulk_send_access'))
            ->icon($reset ? 'heroicon-o-key' : 'heroicon-o-envelope')
            ->color($reset ? 'danger' : 'primary')
            ->authorize(fn (): bool => Gate::allows($ability, ClubMember::class))
            ->databaseTransaction(false)
            ->chunkSelectedRecords()
            ->deselectRecordsAfterCompletion()
            ->requiresConfirmation()
            ->modalDescription(__($reset ? 'member-portal.bulk_reset_access_description' : 'member-portal.bulk_send_access_description'))
            ->modalSubmitAction(fn (Action $action): Action => $action->icon($reset ? 'heroicon-o-key' : 'heroicon-o-paper-airplane'))
            ->modalCancelAction(fn (Action $action): Action => $action->icon('heroicon-o-x-mark'))
            ->action(function (iterable $records) use ($ability, $reset): void {
                $staff = auth()->user();
                $queued = 0;
                $skipped = 0;
                $failed = 0;

                foreach ($records as $member) {
                    if (Gate::forUser($staff)->denies($ability, $member)
                        || Validator::make(['email' => $member->email], ['email' => ['required', 'email', 'max:255']])->fails()) {
                        $skipped++;

                        continue;
                    }

                    $resetSessionVersion = null;
                    if ($reset) {
                        $account = $member->portalAccount;
                        if ($account?->password === null) {
                            $skipped++;

                            continue;
                        }
                        $resetSessionVersion = $account->session_version;
                    }

                    try {
                        Bus::dispatch(new SendBulkClubMemberPortalAccess($member->id, $staff->id, $member->email, $resetSessionVersion));
                        $queued++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }

                $notification = Notification::make()->title($queued > 0
                    ? trans_choice('member-portal.bulk_access_queued', $queued)
                    : __('member-portal.bulk_access_none_queued'));

                if ($skipped > 0 || $failed > 0 || $queued === 0) {
                    $notification->warning()->body(__('member-portal.bulk_access_incomplete', ['skipped' => $skipped, 'failed' => $failed]))->send();

                    return;
                }

                $notification->success()->send();
            });
    }

    public static function make(): Action
    {
        return Action::make('sendPortalInvitation')
            ->label(fn (ClubMember $record): string => __($record->portalAccount?->password === null
                ? 'member-portal.send_invitation' : 'member-portal.resend_access'))
            ->icon('heroicon-o-envelope')
            ->authorize('sendPortalInvitation')
            ->visible(fn (ClubMember $record): bool => $record->canUsePortal())
            ->action(function (ClubMember $record, ClubMemberPortal $portal): void {
                try {
                    $sent = $portal->invite($record, auth()->user());
                    $record->unsetRelation('portalAccount');
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                if ($sent) {
                    Notification::make()->title(__('members.mail_sent'))->success()->send();

                    return;
                }

                Notification::make()->title(__('members.mail_failed'))->danger()->send();
            });
    }

    public static function makeReset(): Action
    {
        return Action::make('resetPortalAccess')
            ->label(__('member-portal.reset_access'))
            ->icon('heroicon-o-key')
            ->color('danger')
            ->authorize('sendPortalInvitation')
            ->visible(fn (ClubMember $record): bool => $record->canUsePortal() && $record->portalAccount?->password !== null)
            ->requiresConfirmation()
            ->modalDescription(__('member-portal.reset_access_description'))
            ->action(function (ClubMember $record, ClubMemberPortal $portal): void {
                try {
                    $portal->resetAccess($record, auth()->user());
                    $record->unsetRelation('portalAccount');
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('member-portal.access_reset'))->success()->send();
            });
    }
}
