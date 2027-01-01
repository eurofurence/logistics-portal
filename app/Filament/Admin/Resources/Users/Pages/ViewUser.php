<?php

namespace App\Filament\Admin\Resources\Users\Pages;

use App\Filament\Admin\Resources\Users\UserResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    public function getHeading(): string
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->icon(Heroicon::OutlinedTrash)
                ->modalHeading(function ($record): string {
                    return __('general.delete').': '.$record->name;
                }),
            EditAction::make()->icon(Heroicon::OutlinedPencilSquare),
        ];
    }
}
