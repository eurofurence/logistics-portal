<?php

namespace App\Filament\App\Resources\Orders\Actions;

use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Tables\OrdersTable;
use App\Models\Department;
use App\Models\OrderCalculationEntry;
use App\Models\OrderEvent;
use App\Settings\GeneralSettings;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class OrderCalculationActions
{
    public const EDIT_ACTION = 'edit_calculation_entry';

    public static function create(ListOrders $page): CreateAction
    {
        return CreateAction::make('create_calculation_entry')
            ->model(OrderCalculationEntry::class)
            ->modelLabel(__('order-calculation-entries.entry'))
            ->label(__('order-calculation-entries.add'))
            ->icon('heroicon-o-calculator')
            ->authorize('create')
            ->createAnother(false)
            ->schema([
                self::contextSelect('order_event_id', __('general.order_event'), fn (): array => OrdersTable::applyOrderEventFilter(
                    OrderEvent::query(), $page->getTableFilterState('order_event_id') ?? [], 'id',
                )->orderBy('name')->pluck('name', 'id')->all()),
                self::contextSelect('department_id', __('general.department'), fn (): array => OrdersTable::applyDepartmentFilter(
                    OrderCalculationEntry::writableDepartments(Auth::user()), $page->getTableFilterState('department_id') ?? [], 'id',
                )->orderBy('name')->pluck('name', 'id')->all()),
                ...self::entryFields(),
            ])
            ->using(function (array $data): OrderCalculationEntry {
                $department = Department::query()->findOrFail($data['department_id']);
                Gate::authorize('create', [OrderCalculationEntry::class, $department]);
                OrderEvent::query()->findOrFail($data['order_event_id']);

                return OrderCalculationEntry::query()->create($data);
            })
            ->after(function () use ($page): void {
                $page->resetPage($page->getTablePaginationPageName());
                self::refresh($page);
            });
    }

    public static function edit(): EditAction
    {
        return EditAction::make(self::EDIT_ACTION)
            ->model(OrderCalculationEntry::class)
            ->modelLabel(__('order-calculation-entries.entry'))
            ->authorize(fn (Model $record): bool => $record instanceof OrderCalculationEntry && Gate::allows('update', $record))
            ->schema(self::entryFields())
            ->before(fn (OrderCalculationEntry $record) => Gate::authorize('update', $record))
            ->after(self::refresh(...));
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make('delete_calculation_entry')
            ->model(OrderCalculationEntry::class)
            ->modelLabel(__('order-calculation-entries.entry'))
            ->authorize(fn (Model $record): bool => $record instanceof OrderCalculationEntry && Gate::allows('delete', $record))
            ->before(fn (OrderCalculationEntry $record) => Gate::authorize('delete', $record))
            ->after(self::refresh(...));
    }

    private static function refresh(ListOrders $livewire): void
    {
        $livewire->flushCachedTableRecords();
        $livewire->dispatch('order-calculation-entries-changed');
    }

    private static function contextSelect(string $name, string $label, Closure $options): Select
    {
        return Select::make($name)
            ->label($label)
            ->options($options)
            ->default(function (Select $component): int|string|null {
                $options = $component->getOptions();

                return count($options) === 1 ? array_key_first($options) : null;
            })
            ->searchable()
            ->required();
    }

    /** @return list<TextInput> */
    private static function entryFields(): array
    {
        return [
            TextInput::make('description')
                ->label(__('general.description'))
                ->trim()
                ->required()
                ->maxLength(255),
            TextInput::make('quantity')
                ->label(__('general.quantity'))
                ->numeric()
                ->rules(['integer'])
                ->minValue(1)
                ->maxValue(1000000)
                ->step(1)
                ->default(1)
                ->required(),
            TextInput::make('amount_net')
                ->label(__('order-calculation-entries.amount_net'))
                ->suffix(fn (?OrderCalculationEntry $record): string => $record?->currency ?? app(GeneralSettings::class)->system_currency)
                ->inputMode('decimal')
                ->required()
                ->rules(['numeric', 'decimal:0,2', 'between:-999999.99,999999.99'])
                ->mutateStateForValidationUsing(self::normalizeAmount(...))
                ->mutateDehydratedStateUsing(self::normalizeAmount(...)),
        ];
    }

    private static function normalizeAmount(mixed $state): mixed
    {
        return is_string($state) ? str_replace(',', '.', trim($state)) : $state;
    }
}
