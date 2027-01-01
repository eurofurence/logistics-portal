<?php

namespace App\Filament\App\Resources\Bills\Pages;

use App\Filament\App\Resources\Bills\BillResource;
use App\Settings\FeatureSettings;
use App\Settings\GeneralSettings;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateBill extends CreateRecord
{
    protected static string $resource = BillResource::class;

    #[Locked]
    public string $settlementCurrency = 'EUR';

    #[Unexposed]
    public function mount(): void
    {
        $this->settlementCurrency = app(GeneralSettings::class)->system_currency;

        parent::mount();
    }

    protected function beforeValidate(): void
    {
        if ($this->settlementCurrency !== app(GeneralSettings::class)->system_currency) {
            throw ValidationException::withMessages(['data.currency' => __('general.bill_system_currency_changed')]);
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! app(FeatureSettings::class)->foreign_currency_bills && $data['currency'] !== $this->settlementCurrency) {
            throw ValidationException::withMessages(['data.currency' => __('general.bill_only_system_currency', ['currency' => $this->settlementCurrency])]);
        }

        $data['settlement_currency'] = $this->settlementCurrency;

        if ($data['currency'] === $this->settlementCurrency) {
            $data['exchange_rate'] = '1';
        }

        return $data;
    }

    public function getTitle(): string|Htmlable
    {
        return __('general.submit');
    }
}
