<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Filament\App\Resources\Orders\Actions\OrderCalculationActions;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Orders\Tables\OrdersTable;
use App\Filament\App\Resources\Orders\Widgets\OrderStats;
use App\Models\OrderCalculationEntry;
use Filament\Actions\CreateAction;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

class ListOrders extends ListRecords
{
    use ExposesTableToWidgets;

    private const CALCULATION_ENTRY_KEY_PREFIX = 'calculation-';

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->icon('heroicon-o-plus-circle'),
            OrderCalculationActions::create($this),
        ];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make()
                ->icon('heroicon-o-queue-list')
                ->label(__('general.all')),
            'open' => Tab::make()
                ->icon('heroicon-o-arrow-path')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['open', 'processing']))
                ->label(__('general.open')),
            'ordered' => Tab::make()
                ->icon('heroicon-o-shopping-cart')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'ordered'))
                ->label(__('general.ordered')),
            'partially_delivered' => Tab::make()
                ->icon('heroicon-o-truck')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'partially_delivered'))
                ->label(__('general.partially_delivered')),
            'delivered' => Tab::make()
                ->icon('heroicon-o-truck')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'delivered'))
                ->label(__('general.delivered')),
            'received' => Tab::make()
                ->icon('heroicon-o-check')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['received', 'partially_received']))
                ->label(__('general.received')),
            'rejected' => Tab::make()
                ->icon('heroicon-o-x-circle')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'rejected'))
                ->label(__('general.rejected')),
            'other' => Tab::make()
                ->icon('heroicon-o-ellipsis-horizontal')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['on_hold', 'checking', 'awaiting_approval', 'refunded', 'locked']))
                ->label(__('general.other')),
        ];
    }

    public function getHeaderWidgets(): array
    {
        return [
            OrderStats::class,
        ];
    }

    #[Unexposed]
    public function getTableRecordKey(Model|array $record): string
    {
        return $record instanceof OrderCalculationEntry
            ? self::CALCULATION_ENTRY_KEY_PREFIX.$record->getKey()
            : parent::getTableRecordKey($record);
    }

    protected function resolveTableRecord(?string $key): Model|array|null
    {
        if ($key !== null && str_starts_with($key, self::CALCULATION_ENTRY_KEY_PREFIX)) {
            $id = substr($key, strlen(self::CALCULATION_ENTRY_KEY_PREFIX));

            return ctype_digit($id) ? $this->calculationEntriesQuery()->find($id) : null;
        }

        return parent::resolveTableRecord($key);
    }

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        $entries = $this->calculationEntriesQuery();
        $entryCount = $entries->count();

        if ($entryCount === 0) {
            return parent::paginateTableQuery($query);
        }

        $total = $entryCount + $query->toBase()->getCountForPagination();
        $pageName = $this->getTablePaginationPageName();
        $page = max(1, (int) $this->getTablePage());
        $perPage = $this->getTableRecordsPerPage();
        $perPage = $perPage === 'all' ? $total : (int) $perPage;
        $offset = ($page - 1) * $perPage;
        $records = collect();

        // Calculation entries come first. The remaining slots retain the order query's filters and sorting.
        if ($offset < $entryCount) {
            $records = $entries->with(['event:id,name', 'department:id,name'])
                ->latest('id')->offset($offset)->limit($perPage)->get()->toBase();
        }

        if ($records->count() < $perPage) {
            $records = $records->concat($query->offset(max(0, $offset - $entryCount))
                ->limit($perPage - $records->count())->get());
        }

        return (new LengthAwarePaginator($records, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]))->onEachSide(0);
    }

    private function calculationEntriesQuery(): Builder
    {
        return OrdersTable::calculationEntriesQuery(Auth::user(), $this->tableFilters ?? []);
    }
}
