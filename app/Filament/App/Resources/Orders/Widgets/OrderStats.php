<?php

namespace App\Filament\App\Resources\Orders\Widgets;

use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Tables\OrdersTable;
use App\Settings\GeneralSettings;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class OrderStats extends BaseWidget
{
    use InteractsWithPageTable;

    protected ?string $pollingInterval = null;

    protected $listeners = ['order-calculation-entries-changed' => '$refresh'];

    protected function getTablePage(): string
    {
        return ListOrders::class;
    }

    protected function getStats(): array
    {
        $entries = $this->getPageTableQuery()->get(['price_net', 'amount', 'status', 'delivery_costs', 'returning_deposit', 'discount_net', 'currency']);
        $calculationTotals = OrdersTable::calculationEntriesQuery(Auth::user(), $this->tableFilters ?? [])
            ->selectRaw('currency, SUM(quantity * amount_net) AS total_net')
            ->groupBy('currency')->pluck('total_net', 'currency');
        $totals = [];

        foreach ($calculationTotals as $currency => $net) {
            $totals[$currency] = ['net' => $net, 'shipping' => 0, 'deposit' => 0];
        }

        foreach ($entries as $entry) {
            if ($entry->status === 'rejected') {
                continue;
            }

            $currency = $entry->currency;
            $totals[$currency] ??= ['net' => 0, 'shipping' => 0, 'deposit' => 0];

            if ($entry->price_net) {
                $totals[$currency]['net'] += ($entry->amount * $entry->price_net) - $entry->discount_net;
            }

            $totals[$currency]['shipping'] += $entry->delivery_costs;
            $totals[$currency]['deposit'] += $entry->amount * $entry->returning_deposit;
        }

        if ($totals === []) {
            $totals[app(GeneralSettings::class)->system_currency] = ['net' => 0, 'shipping' => 0, 'deposit' => 0];
        }

        ksort($totals);

        $stats = [
            Stat::make(__('general.orders'), $entries->count())
                ->icon('heroicon-o-shopping-cart'),
            Stat::make(__('general.open_orders'), $this->getPageTableQuery()->whereIn('status', ['open', 'processing'])->count())
                ->icon('heroicon-o-arrow-path'),
        ];

        foreach ($totals as $currency => $amount) {
            $stats[] = Stat::make(__('general.total_amount').' ('.__('general.net').')', self::formatTotal($amount['net'], $currency))
                ->description(__('general.widget_total_amount_decription_orders'));
            $stats[] = Stat::make(__('general.delivery_costs').' '.__('general.and').' '.__('general.returning_deposit'), self::formatTotal($amount['deposit'] + $amount['shipping'], $currency))
                ->description(__('general.delivery_costs').': '.self::formatTotal($amount['shipping'], $currency).', '.__('general.returning_deposit').': '.self::formatTotal($amount['deposit'], $currency).', '.__('general.gross'));
        }

        return $stats;
    }

    private static function formatTotal(float|string $amount, string $currency): string
    {
        return number_format((float) $amount, 2).($currency === 'EUR' ? '€' : ' '.$currency);
    }
}
