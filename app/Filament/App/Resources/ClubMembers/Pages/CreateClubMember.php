<?php

namespace App\Filament\App\Resources\ClubMembers\Pages;

use App\Filament\App\Resources\ClubMembers\ClubMemberResource;
use App\Models\ClubMemberChange;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateClubMember extends CreateRecord
{
    protected static string $resource = ClubMemberResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function afterCreate(): void
    {
        ClubMemberChange::recordEvent($this->getRecord(), ClubMemberChange::MEMBER_CREATED, auth()->user());
    }

    protected function getRedirectUrl(): string
    {
        return ClubMemberResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->icon('heroicon-o-user-plus');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->icon('heroicon-o-plus-circle');
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->icon('heroicon-o-x-mark');
    }
}
