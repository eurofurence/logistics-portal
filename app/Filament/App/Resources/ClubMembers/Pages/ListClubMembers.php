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
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

class ListClubMembers extends ListRecords
{
    protected static string $resource = ClubMemberResource::class;

    #[Unexposed]
    public function table(Table $table): Table
    {
        return $table->header(fn (): ?View => once(function (): ?View {
            $count = app(ClubMemberRegistration::class)->pendingInvitationCount(auth()->user());

            return $count === 0 ? null : view('filament.app.club-members.pending-invitations', [
                'count' => $count,
            ]);
        }));
    }

    protected function getHeaderActions(): array
    {
        return [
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
}
