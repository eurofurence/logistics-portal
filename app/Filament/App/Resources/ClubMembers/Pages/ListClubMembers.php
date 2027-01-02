<?php

namespace App\Filament\App\Resources\ClubMembers\Pages;

use App\Filament\App\Resources\ClubMembers\ClubMemberResource;
use App\Models\ClubMember;
use App\Services\ClubMemberRegistration;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

class ListClubMembers extends ListRecords
{
    protected static string $resource = ClubMemberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pendingInvitations')
                ->label(__('members.pending_invitations'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->authorize('inviteNewMember', ClubMember::class)
                ->modal()
                ->modalSubmitAction(false)
                ->modalCancelAction(fn (Action $action): Action => $action
                    ->label(__('general.close'))
                    ->icon('heroicon-o-x-mark'))
                ->registerModalActions([$this->revokeInvitationAction()])
                ->modalContent(fn (Action $action, ClubMemberRegistration $registration): View => view('filament.app.club-members.pending-invitations', [
                    'action' => $action,
                    'invitations' => $registration->pendingInvitations(auth()->user()),
                ])),
            Action::make('inviteNewMember')
                ->label(__('member-portal.invite_new_member'))
                ->icon('heroicon-o-envelope')
                ->authorize('inviteNewMember', ClubMember::class)
                ->modalDescription(__('member-portal.invite_new_member_description'))
                ->modalSubmitActionLabel(__('member-portal.send_registration_invitation'))
                ->schema([
                    TextInput::make('email')->label(__('members.email'))->email()->required()->maxLength(255),
                ])
                ->action(function (array $data, Action $action, ClubMemberRegistration $registration): void {
                    try {
                        $registration->invite($data['email'], auth()->user());
                    } catch (ValidationException $exception) {
                        $notification = Notification::make()->title($exception->getMessage())->danger();

                        if ($registration->hasDeletedMemberWithEmail($data['email'])) {
                            $notification->body(__('member-portal.invitation_deleted_member_hint'));
                        }

                        $notification->send();
                        $action->halt();
                    }

                    Notification::make()->title(__('members.mail_sent'))->success()->send();
                }),
            CreateAction::make()->icon('heroicon-o-user-plus'),
        ];
    }

    protected function revokeInvitationAction(): Action
    {
        return Action::make('revokeInvitation')
            ->label(__('members.revoke_invitation'))
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->link()
            ->authorize('inviteNewMember', ClubMember::class)
            ->requiresConfirmation()
            ->modalDescription(fn (array $arguments): string => __('members.revoke_invitation_description', [
                'email' => is_string($arguments['email'] ?? null) ? $arguments['email'] : '',
            ]))
            ->modalSubmitActionLabel(__('members.revoke_invitation'))
            ->modalSubmitAction(fn (Action $action): Action => $action->icon('heroicon-o-no-symbol'))
            ->modalCancelAction(fn (Action $action): Action => $action->icon('heroicon-o-x-mark'))
            ->successNotificationTitle(__('members.invitation_revoked'))
            ->action(function (array $arguments, ClubMemberRegistration $registration, Action $action): void {
                $email = $arguments['email'] ?? null;
                $version = $arguments['version'] ?? null;

                if (is_string($email) && is_string($version) && $registration->revokeInvitation($email, $version, auth()->user())) {
                    $action->success();

                    return;
                }

                Notification::make()->title(__('members.invitation_no_longer_current'))->warning()->send();
            });
    }
}
