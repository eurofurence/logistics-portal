<?php

namespace App\Filament\App\Resources\Orders\Actions;

use App\Models\Order;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Colors\Color;

class ApproveOrder
{
    public static function make(): Action
    {
        return Action::make('approve')
            ->label(__('general.approve'))
            ->action(function (Order $record): void {
                if ($record->approve()) {
                    Notification::make()
                        ->body(__('general.approved'))
                        ->success()
                        ->icon('heroicon-o-check')
                        ->iconColor('success')
                        ->send();
                }
            })
            ->icon('heroicon-o-check')
            ->requiresConfirmation()
            ->color(Color::Green)
            ->modalHeading(__('general.approve_order'))
            ->modalIcon('heroicon-o-check')
            ->modalDescription(__('general.approve_order_description'))
            ->visible(fn (Order $record): bool => $record->canBeApproved());
    }
}
