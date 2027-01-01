<?php

use App\Events\BillCreated;
use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Widgets\BillStats;
use App\Models\Bill;
use App\Models\Department;
use App\Models\OrderEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\BillExchangeRates;
use App\Settings\FeatureSettings;
use App\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    GeneralSettings::fake(['timezone' => 'Europe/Berlin']);
    $this->travelTo(CarbonImmutable::parse('2026-06-07 22:30:00', 'UTC'));
    Http::preventStrayRequests();
});

function actAsBillExchangeEditor(): void
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Master', 'web'));
    $user->givePermissionTo(Permission::findOrCreate('can-create-bills-for-other-departments', 'web'));
    test()->actingAs($user);

    Filament::setCurrentPanel(Filament::getPanel('app'));
    config(['livewire.temporary_file_upload.disk' => 'local']);
    Storage::fake('local');
    Storage::fake(config('media-library.disk_name'));
    Event::fake([BillCreated::class]);
}

test('the latest ECB observation on or before the invoice date is inverted, rounded and cached', function (): void {
    Http::fake(['https://data-api.ecb.europa.eu/service/data/EXR/D.USD.EUR.SP00.A*' => Http::response(<<<'CSV'
        CURRENCY,CURRENCY_DENOM,TIME_PERIOD,OBS_VALUE
        USD,EUR,2026-06-08,1.250
        USD,EUR,2026-06-05,1.164
        USD,EUR,2026-06-04,1.100
        GBP,EUR,2026-06-06,0.900
        USD,EUR,2026-06-07,0
        CSV)]);

    $lookup = app(BillExchangeRates::class);

    expect($lookup->forInvoice('USD', '2026-06-07'))->toBe(['rate' => '0.85911', 'date' => '2026-06-05'])
        ->and($lookup->forInvoice('USD', '2026-06-07'))->toBe(['rate' => '0.85911', 'date' => '2026-06-05']);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['startPeriod'] === '2026-05-24' && $request['endPeriod'] === '2026-06-07');
});

test('a new bill suggests a rate when the currency or invoice date changes and saves a manual correction', function (): void {
    actAsBillExchangeEditor();
    Http::fake([
        'https://data-api.ecb.europa.eu/service/data/EXR/D.USD.EUR.SP00.A*' => Http::response("CURRENCY,CURRENCY_DENOM,TIME_PERIOD,OBS_VALUE\nUSD,EUR,2026-06-04,1.100\nUSD,EUR,2026-06-05,1.164"),
        'https://data-api.ecb.europa.eu/service/data/EXR/D.GBP.EUR.SP00.A*' => Http::response("CURRENCY,CURRENCY_DENOM,TIME_PERIOD,OBS_VALUE\nGBP,EUR,2026-06-05,0.8"),
    ]);

    $page = Livewire::test(CreateBill::class)->assertFormSet(['currency' => 'EUR', 'exchange_rate' => 1]);
    Http::assertNothingSent();

    $page->set('data.currency', 'USD')->assertFormSet(['exchange_rate' => null])
        ->set('data.invoice_date', '2026-06-04')->assertFormSet(['exchange_rate' => '0.90909'])
        ->set('data.invoice_date', '2026-06-07')->assertFormSet(['exchange_rate' => '0.85911'])
        ->assertSee(__('general.bill_exchange_rate_reference', ['date' => '2026-06-05', 'currency' => 'EUR']))
        ->set('data.currency', 'GBP')->assertFormSet(['exchange_rate' => '1.25000'])
        ->set('data.exchange_rate', '1.23456')->assertDontSee(__('general.bill_exchange_rate_reference', ['date' => '2026-06-05', 'currency' => 'EUR']))
        ->set('data.files', [UploadedFile::fake()->image('invoice.png')])
        ->fillForm([
            'title' => 'New foreign bill',
            'department_id' => Department::factory()->create()->id,
            'order_event_id' => OrderEvent::factory()->create()->id,
            'value' => '100',
            'repayment_method' => 'Bank transfer',
            'description' => 'Expense reimbursement',
        ])
        ->call('create')->assertHasNoFormErrors();

    $bill = Bill::query()->where('title', 'New foreign bill')->sole();
    expect($bill->invoice_date->toDateString())->toBe('2026-06-07')
        ->and($bill->currency)->toBe('GBP')
        ->and($bill->exchange_rate)->toBe('1.23456');
    Http::assertSentCount(3);
});

test('an existing foreign bill without an invoice date keeps its stored rate and supports a manual rate after a failed lookup', function (): void {
    actAsBillExchangeEditor();
    Http::fake(['https://data-api.ecb.europa.eu/service/data/EXR/D.USD.EUR.SP00.A*' => Http::failedConnection()]);
    $bill = Bill::factory()->create(['currency' => 'USD', 'exchange_rate' => '0.87654', 'repayment_method' => 'Bank transfer']);
    $bill->addMedia(UploadedFile::fake()->image('invoice.png'))->toMediaCollection('bills');

    $page = Livewire::test(EditBill::class, ['record' => $bill->id])
        ->assertFormSet(['invoice_date' => null, 'exchange_rate' => '0.87654'])
        ->set('data.title', 'Updated legacy bill')->call('save')->assertHasNoFormErrors();
    Http::assertNothingSent();
    expect($bill->refresh()->title)->toBe('Updated legacy bill')
        ->and($bill->invoice_date)->toBeNull()
        ->and($bill->exchange_rate)->toBe('0.87654');

    $page->set('data.invoice_date', '2026-06-07')->assertFormSet(['exchange_rate' => null])
        ->assertNotified(__('general.bill_exchange_rate_unavailable'))
        ->set('data.exchange_rate', '0.80001')->call('save')->assertHasNoFormErrors();
    expect($bill->refresh()->invoice_date->toDateString())->toBe('2026-06-07')
        ->and($bill->exchange_rate)->toBe('0.80001');

    $page->set('data.currency', 'EUR')->assertFormSet(['exchange_rate' => '1'])
        ->call('save')->assertHasNoFormErrors();
    expect($bill->refresh()->exchange_rate)->toBe('1.00000');
});

test('new foreign bills require a date and reject dates after today in the portal timezone', function (): void {
    actAsBillExchangeEditor();
    Http::fake(['https://data-api.ecb.europa.eu/service/data/EXR/D.USD.EUR.SP00.A*' => Http::response('', 404)]);

    $page = Livewire::test(CreateBill::class)->set('data.currency', 'USD')->call('create')
        ->assertHasFormErrors(['invoice_date' => 'required', 'exchange_rate' => 'required'])
        ->set('data.invoice_date', '2026-06-09')->call('create')->assertHasFormErrors(['invoice_date']);

    Http::assertNothingSent();

    $page->set('data.invoice_date', '2026-06-08')->assertNotified(__('general.bill_exchange_rate_unavailable'));
    Http::assertSent(fn ($request): bool => $request['endPeriod'] === '2026-06-08');
});

test('the ECB lookup can be retried for a foreign bill and keeps a manual rate if the retry fails', function (): void {
    actAsBillExchangeEditor();
    Http::fakeSequence('https://data-api.ecb.europa.eu/service/data/EXR/D.USD.EUR.SP00.A*')
        ->pushStatus(503)
        ->pushStatus(503)
        ->push("CURRENCY,CURRENCY_DENOM,TIME_PERIOD,OBS_VALUE\nUSD,EUR,2026-06-05,1.164");

    $page = Livewire::test(CreateBill::class);
    $exchangeRateField = collect($page->instance()->getSchema('form')->getFlatFields())->first(fn ($field): bool => $field->getName() === 'exchange_rate');
    $fetchRate = TestAction::make('fetchExchangeRate')->schemaComponent(str($exchangeRateField->getKey())->after('form.')->toString(), 'form');

    $page->assertActionHidden($fetchRate)
        ->set('data.currency', 'USD')
        ->assertSee(__('general.bill_exchange_rate_date_help'))
        ->assertActionDisabled($fetchRate);
    Http::assertNothingSent();

    $page->set('data.invoice_date', '2026-06-07')->assertFormSet(['exchange_rate' => null])
        ->set('data.exchange_rate', '0.81234')
        ->callAction($fetchRate)->assertFormSet(['exchange_rate' => '0.81234'])
        ->callAction($fetchRate)->assertFormSet(['exchange_rate' => '0.85911'])
        ->assertSee(__('general.bill_exchange_rate_reference', ['date' => '2026-06-05', 'currency' => 'EUR']));
    Http::assertSentCount(3);
});

test('foreign pairs use rates from the latest publication date shared by both currencies', function (): void {
    actAsBillExchangeEditor();
    GeneralSettings::fake(['system_currency' => 'CHF', 'timezone' => 'Europe/Berlin']);
    Http::fake(['https://data-api.ecb.europa.eu/service/data/EXR/D.USD+CHF.EUR.SP00.A*' => Http::response(<<<'CSV'
        CURRENCY,CURRENCY_DENOM,TIME_PERIOD,OBS_VALUE
        USD,EUR,2026-06-05,1.25
        USD,EUR,2026-06-04,1.20
        CHF,EUR,2026-06-04,0.90
        CSV)]);

    Livewire::test(CreateBill::class)->assertFormSet(['currency' => 'CHF', 'exchange_rate' => 1])
        ->set('data.currency', 'USD')->set('data.invoice_date', '2026-06-07')
        ->assertFormSet(['exchange_rate' => '0.75000'])
        ->assertSee(__('general.bill_exchange_rate_reference', ['date' => '2026-06-04', 'currency' => 'CHF']));
    Http::assertSentCount(1);
});

test('disabling foreign currency bills enforces the system currency and preserves older bills', function (): void {
    actAsBillExchangeEditor();
    GeneralSettings::fake(['system_currency' => 'CHF', 'timezone' => 'Europe/Berlin']);
    FeatureSettings::fake(['foreign_currency_bills' => false]);

    $department = Department::factory()->create();
    $event = OrderEvent::factory()->create();
    $oldBill = Bill::factory()->create([
        'department_id' => $department->id, 'order_event_id' => $event->id,
        'value' => 200, 'currency' => 'USD', 'exchange_rate' => '0.85000', 'repayment_method' => 'Bank transfer',
    ]);
    $oldBill->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('bills');

    Livewire::test(EditBill::class, ['record' => $oldBill->id])
        ->assertFormSet(['currency' => 'USD', 'exchange_rate' => '0.85000'])
        ->set('data.title', 'Updated legacy bill')->set('data.exchange_rate', '0.95000')
        ->call('save')->assertHasNoFormErrors();

    expect($oldBill->refresh()->exchangeRateDescription())->toBe('1 USD = 0.85000 EUR');

    Livewire::test(CreateBill::class)->assertFormSet(['currency' => 'CHF', 'exchange_rate' => 1])
        ->set('data.files', [UploadedFile::fake()->image('new.png')])
        ->fillForm([
            'title' => 'CHF bill', 'department_id' => $department->id, 'order_event_id' => $event->id,
            'value' => '100', 'repayment_method' => 'Bank transfer', 'description' => 'Expense reimbursement',
        ])
        ->set('data.currency', 'USD')->call('create')->assertHasFormErrors(['currency'])
        ->set('data.currency', 'CHF')->call('create')->assertHasNoFormErrors();

    $newBill = Bill::query()->where('title', 'CHF bill')->sole();
    expect($newBill->currency)->toBe('CHF')->and($newBill->exchangeRateDescription())->toBe('1 CHF = 1.00000 CHF');

    Livewire::withoutLazyLoading()->test(BillStats::class)->assertSee('170.00 EUR')->assertSee('100.00 CHF');
    Http::assertNothingSent();
});

test('a change of system currency requires a new bill form to be reopened', function (): void {
    actAsBillExchangeEditor();
    $page = Livewire::test(CreateBill::class)->assertFormSet(['currency' => 'EUR']);
    GeneralSettings::fake(['system_currency' => 'CHF', 'timezone' => 'Europe/Berlin']);

    $page->call('create')->assertHasFormErrors(['currency'])->assertSee(__('general.bill_system_currency_changed'));
    $this->assertDatabaseCount('bills', 0);
});
