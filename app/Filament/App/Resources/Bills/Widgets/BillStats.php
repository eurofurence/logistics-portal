<?php

namespace App\Filament\App\Resources\Bills\Widgets;

use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Settings\GeneralSettings;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class BillStats extends BaseWidget
{
    use InteractsWithPageTable;

    protected ?string $pollingInterval = null;

    protected function getTablePage(): string
    {
        return ListBills::class;
    }

    protected function getStats(): array
    {
        $entries = $this->getPageTableQuery()->get(['value', 'status', 'exchange_rate', 'settlement_currency']);
        $totals = [];

        foreach ($entries as $entry) {
            if ($entry->status === 'rejected') {
                continue;
            }

            $currency = $entry->settlement_currency;
            $totals[$currency] ??= ['all' => '0.00', 'open' => '0.00'];
            $amount = bcround(bcmul((string) $entry->value, $entry->exchange_rate, 7), 2);
            $totals[$currency]['all'] = bcadd($totals[$currency]['all'], $amount, 2);

            if ($entry->status !== 'done') {
                $totals[$currency]['open'] = bcadd($totals[$currency]['open'], $amount, 2);
            }
        }

        if ($totals === []) {
            $totals[app(GeneralSettings::class)->system_currency] = ['all' => '0.00', 'open' => '0.00'];
        }

        ksort($totals);

        $stats = [
            Stat::make(__('general.billing_plural'), $entries->count())
                ->icon('heroicon-o-document-text'),
            Stat::make(__('general.open_invoices'), $this->getPageTableQuery()->whereIn('status', ['open', 'processing', 'on_hold', 'checking'])->count())
                ->icon('heroicon-o-arrow-path'),
        ];

        foreach ($totals as $currency => $amount) {
            $stats[] = Stat::make(__('general.total_amount'), number_format((float) $amount['all'], 2).' '.$currency)
                ->description(__('general.thereof').' '.number_format((float) $amount['open'], 2).' '.$currency.' '.lcfirst(__('general.open')).'. '.__('general.widget_total_amount_decription_bills').'.');
        }

        return $stats;
    }
}
