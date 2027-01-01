<?php

namespace App\Filament\App\Resources\Bills\Schemas;

use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Forms\Components\Timeline;
use App\Models\Bill;
use App\Models\Department;
use App\Models\OrderEvent;
use App\Models\User;
use App\Services\ApplicationTime;
use App\Services\BillExchangeRates;
use App\Settings\FeatureSettings;
use App\Settings\GeneralSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class BillForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->schema([
                        Tab::make(__('general.general'))
                            ->icon('heroicon-o-bars-4')
                            ->schema([
                                self::getFilesSection(),
                                self::getGeneralSection(),
                                self::getExpensesSection(),
                                self::getDescriptionsSection(),
                                self::getTimestampsSection(),
                            ]),
                        Tab::make(__('timeline.status_history'))
                            ->schema([
                                Timeline::make('status_history'),
                            ])
                            ->icon('heroicon-o-clock'),
                    ])->columnSpanFull(),
            ]);
    }

    public static function getFilesSection(): SpatieMediaLibraryFileUpload
    {
        return SpatieMediaLibraryFileUpload::make('files')
            ->collection('bills')
            ->directory('bills/files')
            ->multiple()
            ->previewable(true)
            ->responsiveImages(true)
            ->panelLayout('list')
            ->appendFiles()
            ->openable()
            ->downloadable()
            ->visibility('private')
            ->columnSpanFull()
            ->required()
            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
            ->maxSize(10000)
            ->maxFiles(5)
            ->minFiles(1)
            ->label(__('general.files'))
            ->hint(__('general.bill_scan_preffered'))
            ->imageEditor()
            ->hintIcon('heroicon-m-question-mark-circle', tooltip: __('general.file_upload_tooltip'));
    }

    public static function getGeneralSection(): Section
    {
        return Section::make()
            ->schema([
                Grid::make([
                    'default' => 1,
                    'sm' => 1,
                    'md' => 2,
                    'lg' => 2,
                ])->schema([
                    TextInput::make('title')
                        ->label(__('general.title'))
                        ->maxLength(250)
                        ->required()
                        ->helperText(__('general.bill_title_description')),
                    DatePicker::make('payment_deadline')
                        ->label(__('general.bill_payment_deadline'))
                        ->helperText(__('general.bill_payment_deadline_hint'))
                        ->nullable()
                        ->columnSpan(1),
                    Select::make('department_id')
                        ->label(__('general.department'))
                        ->required()
                        ->searchable()
                        ->exists('departments', 'id')
                        ->options(function (): array {
                            return Auth::user()->can('can-create-bills-for-other-departments')
                                ? Department::withoutTrashed()->pluck('name', 'id')->toArray()
                                : Auth::user()->getDepartmentsWithPermission('create-Bill')->pluck('name', 'id')->toArray();
                        })
                        ->afterStateHydrated(function (Select $component, $state) {
                            $options = $component->getOptions();
                            if (count($options) === 1) {
                                $component->state(array_key_first($options));
                            }
                        }),
                    Select::make('order_event_id')
                        ->label(__('general.order_event'))
                        ->required()
                        ->searchable()
                        ->exists('order_events', 'id')
                        ->options(function (): array {
                            return Auth::user()->can('can-always-order')
                                ? OrderEvent::withoutTrashed()->pluck('name', 'id')->toArray()
                                : OrderEvent::all()
                                    ->pluck('name', 'id')
                                    ->toArray();
                        })
                        ->afterStateHydrated(function (Select $component, $state) {
                            $options = $component->getOptions();
                            if (count($options) === 1) {
                                $component->state(array_key_first($options));
                            }
                        }),
                    Select::make('status')
                        ->options([
                            'done' => __('general.done'),
                            'on_hold' => __('general.on_hold'),
                            'checking' => __('general.checking'),
                            'processing' => __('general.processing'),
                            'open' => __('general.open'),
                            'rejected' => __('general.rejected'),
                        ])
                        ->default('open')
                        ->required()
                        ->searchable()
                        ->visible(fn () => Auth::user()->can('can-change-bill-status')),
                ]),
            ])
            ->description(__('general.general'))
            ->icon('heroicon-m-information-circle');
    }

    public static function getExpensesSection(): Section
    {
        return Section::make()
            ->schema([
                Grid::make([
                    'default' => 1,
                    'sm' => 1,
                    'md' => 2,
                    'lg' => 3,
                ])->schema([
                    Fieldset::make()
                        ->schema([
                            TextInput::make('value')
                                ->required()
                                ->numeric()
                                ->label(__('general.bill_amount'))
                                ->suffix(fn (?Bill $record, Component $livewire): ?string => app(FeatureSettings::class)->foreign_currency_bills
                                    ? null
                                    : ($record?->currency ?? self::settlementCurrency(null, $livewire)))
                                ->step(0.01)
                                ->minValue(config('constants.inputs.numeric.min'))
                                ->maxValue(config('constants.inputs.numeric.max'))
                                ->hintIcon('heroicon-m-question-mark-circle', tooltip: __('general.bill_amount_tooltip')),
                            Select::make('currency')
                                ->label(__('general.currency'))
                                ->visible(fn (?Bill $record): bool => $record !== null || app(FeatureSettings::class)->foreign_currency_bills)
                                ->disabled(fn (): bool => ! app(FeatureSettings::class)->foreign_currency_bills)
                                ->options(fn (?Bill $record, Component $livewire): array => self::currencyOptions($record, $livewire))
                                ->required()
                                ->searchable()
                                ->default(fn (Component $livewire): string => self::settlementCurrency(null, $livewire))
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, ?Bill $record, Component $livewire): void {
                                    $settlementCurrency = self::settlementCurrency($record, $livewire);

                                    if ($get('currency') === $settlementCurrency) {
                                        $set('exchange_rate_reference_date', null);
                                        $set('exchange_rate', '1');

                                        return;
                                    }

                                    if (app(FeatureSettings::class)->foreign_currency_bills) {
                                        self::suggestExchangeRate($get, $set, $settlementCurrency);
                                    }
                                }),
                            DatePicker::make('invoice_date')
                                ->label(__('general.bill_invoice_date'))
                                ->helperText(fn (Get $get, ?Bill $record, Component $livewire): ?string => self::needsExchangeRate($get, self::settlementCurrency($record, $livewire))
                                    ? __('general.bill_exchange_rate_date_help')
                                    : null)
                                ->nullable()
                                ->required(fn (Get $get, ?Bill $record, Component $livewire): bool => self::needsExchangeRate($get, self::settlementCurrency($record, $livewire))
                                    && ($record === null || $record->currency !== $get('currency') || $record->invoice_date !== null))
                                ->maxDate(fn (): string => ApplicationTime::now()->toDateString())
                                ->rule('date_format:Y-m-d')
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, ?Bill $record, Component $livewire): void {
                                    $settlementCurrency = self::settlementCurrency($record, $livewire);

                                    if (self::needsExchangeRate($get, $settlementCurrency)) {
                                        self::suggestExchangeRate($get, $set, $settlementCurrency);
                                    }
                                }),
                            Hidden::make('exchange_rate_reference_date')->dehydrated(false),
                            TextInput::make('exchange_rate')
                                ->visible(fn (?Bill $record): bool => app(FeatureSettings::class)->foreign_currency_bills
                                    || ($record !== null && $record->currency !== $record->settlement_currency))
                                ->required()
                                ->numeric()
                                ->default(1)
                                ->label(__('general.exchange_rate'))
                                ->step(0.00001)
                                ->minValue(0.00001)
                                ->maxValue(99999999.99999)
                                ->rule('decimal:0,5')
                                ->readOnly(fn (Get $get, ?Bill $record, Component $livewire): bool => ! self::needsExchangeRate($get, self::settlementCurrency($record, $livewire)))
                                ->helperText(fn (Get $get, ?Bill $record, Component $livewire): string => self::exchangeRateHelp($get, self::settlementCurrency($record, $livewire)))
                                ->suffixAction(Action::make('fetchExchangeRate')
                                    ->label(__('general.bill_fetch_exchange_rate'))
                                    ->tooltip(__('general.bill_fetch_exchange_rate'))
                                    ->icon('heroicon-o-arrow-path')
                                    ->visible(fn (Get $get, ?string $operation, ?Bill $record, Component $livewire): bool => $operation !== 'view'
                                        && self::needsExchangeRate($get, self::settlementCurrency($record, $livewire)))
                                    ->disabled(fn (Get $get, ?Bill $record, Component $livewire): bool => ! self::canFetchExchangeRate($get, self::settlementCurrency($record, $livewire)))
                                    ->action(fn (Get $get, Set $set, ?Bill $record, Component $livewire) => self::suggestExchangeRate($get, $set, self::settlementCurrency($record, $livewire), clearPreviousRate: false)))
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Set $set) => $set('exchange_rate_reference_date', null)),
                        ])
                        ->columns(1)
                        ->columnSpan(1),
                    Fieldset::make()
                        ->schema([
                            Checkbox::make('reimbursement_to_invoice_issuer')
                                ->label(__('general.reimbursement_to_invoice_issuer'))
                                ->reactive()
                                ->hintIcon('heroicon-m-question-mark-circle', tooltip: __('general.reimbursement_to_invoice_issuer_tooltip')),
                            Textarea::make('repayment_method')
                                ->label(__('general.repayment_method'))
                                ->placeholder(__('general.repayment_method_description'))
                                ->required()
                                ->maxLength(10000)
                                ->rows(5)
                                ->hidden(
                                    fn (callable $get) => $get('reimbursement_to_invoice_issuer') === true
                                )
                                ->dehydrated(true)
                                ->hintIcon('heroicon-m-question-mark-circle', tooltip: __('general.repayment_method_tooltip')),
                        ])
                        ->columns(1)
                        ->columnSpan(1),
                    Fieldset::make()
                        ->schema([
                            TextInput::make('advance_payment_value')
                                ->nullable()
                                ->numeric()
                                ->label(__('general.advance_payment'))
                                ->columnSpan(1)
                                ->step(0.01)
                                ->minValue(0)
                                ->maxValue(config('constants.inputs.numeric.max'))
                                ->hintIcon('heroicon-m-question-mark-circle', tooltip: __('general.advance_payment_tooltip')),
                            TextInput::make('advance_payment_receiver')
                                ->nullable()
                                ->datalist(User::all(['name'])->pluck('name'))
                                ->label(__('general.advance_payment_to'))
                                ->columnSpan(1)
                                ->maxLength(255),
                        ])
                        ->columns(1)
                        ->columnSpan(1),
                ]),
            ])
            ->description(__('general.expenses'))
            ->icon('heroicon-m-currency-euro');
    }

    /** @return array<string, string> */
    private static function currencyOptions(?Bill $record, Component $livewire): array
    {
        $options = GeneralSettings::currencyOptions();

        if ($record !== null) {
            $options[$record->currency] ??= $record->currency;
        }

        if (app(FeatureSettings::class)->foreign_currency_bills) {
            return $options;
        }

        $currency = $record?->currency ?? self::settlementCurrency(null, $livewire);

        return [$currency => $options[$currency]];
    }

    private static function settlementCurrency(?Bill $record, Component $livewire): string
    {
        return $record?->settlement_currency
            ?? ($livewire instanceof CreateBill ? $livewire->settlementCurrency : app(GeneralSettings::class)->system_currency);
    }

    private static function needsExchangeRate(Get $get, string $settlementCurrency): bool
    {
        return app(FeatureSettings::class)->foreign_currency_bills && filled($get('currency')) && $get('currency') !== $settlementCurrency;
    }

    private static function exchangeRateHelp(Get $get, string $settlementCurrency): string
    {
        $date = $get('exchange_rate_reference_date');

        return is_string($date) && filled($date)
            ? __('general.bill_exchange_rate_reference', ['date' => $date, 'currency' => $settlementCurrency])
            : __('general.bill_exchange_rate_units', ['currency' => $settlementCurrency]);
    }

    private static function canFetchExchangeRate(Get $get, string $settlementCurrency): bool
    {
        $invoiceDate = $get('invoice_date');

        return self::needsExchangeRate($get, $settlementCurrency) && is_string($get('currency'))
            && is_string($invoiceDate) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $invoiceDate)
            && $invoiceDate <= ApplicationTime::now()->toDateString();
    }

    private static function suggestExchangeRate(Get $get, Set $set, string $settlementCurrency, bool $clearPreviousRate = true): void
    {
        if ($clearPreviousRate) {
            $set('exchange_rate_reference_date', null);
            $set('exchange_rate', null);
        }

        if (! self::canFetchExchangeRate($get, $settlementCurrency)) {
            return;
        }

        $quote = app(BillExchangeRates::class)->forInvoice($get('currency'), $get('invoice_date'), $settlementCurrency);

        if ($quote === null) {
            Notification::make()->warning()->title(__('general.bill_exchange_rate_unavailable'))->send();

            return;
        }

        $set('exchange_rate', $quote['rate']);
        $set('exchange_rate_reference_date', $quote['date']);
    }

    public static function getDescriptionsSection(): Fieldset
    {
        return Fieldset::make()
            ->schema([
                Textarea::make('description')
                    ->label(__('general.description'))
                    ->maxLength(10000)
                    ->required()
                    ->helperText(__('general.bill_description_description'))
                    ->rows(6),
                Textarea::make('comment')
                    ->label(__('general.comment'))
                    ->maxLength(100000)
                    ->helperText(__('general.comment_description'))
                    ->rows(6),
            ])
            ->columns(2);
    }

    public static function getTimestampsSection(): Fieldset
    {
        return Fieldset::make('')
            ->schema([
                TextEntry::make('added_by')
                    ->label(__('general.added_by'))
                    ->state(fn (Model $record) => $record->addedBy?->name),
                TextEntry::make('edited_by')
                    ->label(__('general.edited_by'))
                    ->state(fn (Model $record) => $record->editedBy?->name),
                TextEntry::make('created_at')
                    ->label(__('general.created_at'))
                    ->state(fn (Model $record) => ApplicationTime::local($record->created_at)),
                TextEntry::make('updated_at')
                    ->label(__('general.updated_at'))
                    ->state(fn (Model $record) => ApplicationTime::local($record->updated_at)),
            ])
            ->hiddenOn(CreateBill::class)
            ->label(__('general.timestamps_and_users'));
    }
}
