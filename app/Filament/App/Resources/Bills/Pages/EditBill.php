<?php

namespace App\Filament\App\Resources\Bills\Pages;

use App\Filament\App\Resources\Bills\BillResource;
use App\Models\Bill;
use App\Settings\FeatureSettings;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditBill extends EditRecord
{
    protected static string $resource = BillResource::class;

    /** @param array<string, mixed> $data @return array<string, mixed> */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Bill $bill */
        $bill = $this->getRecord();

        if (! app(FeatureSettings::class)->foreign_currency_bills) {
            if (($data['currency'] ?? $bill->currency) !== $bill->currency) {
                throw ValidationException::withMessages(['data.currency' => __('general.bill_currency_locked')]);
            }

            $data['exchange_rate'] = $bill->exchange_rate;
        } elseif ($data['currency'] === $bill->settlement_currency && $bill->currency !== $data['currency']) {
            $data['exchange_rate'] = '1';
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->icon('heroicon-o-trash')
                ->modalHeading(function ($record): string {
                    return __('general.delete').': '.$record->title;
                }),
            ViewAction::make()
                ->icon('heroicon-o-eye'),
        ];
    }
}
