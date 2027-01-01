<?php

use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Widgets\OrderStats;
use App\Models\Department;
use App\Models\Order;
use App\Models\OrderArticle;
use App\Models\OrderCalculationEntry;
use App\Models\OrderEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Settings\GeneralSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    config(['cache.default' => 'array']);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(User::factory()->create());
});

function calculationRole(bool $canCreate): Role
{
    $role = Role::factory()->create();
    foreach (['view-any-Order', 'view-Order', ...($canCreate ? ['create-Order'] : [])] as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $role;
}

test('department colleagues manage shared entries after the order deadline through the order list', function () {
    $department = Department::factory()->create();
    $event = OrderEvent::factory()->create(['locked' => true, 'order_deadline' => now()->subDay()]);
    $role = calculationRole(true);
    $this->app['auth']->user()->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => $role->id]);

    $page = Livewire::withoutLazyLoading()->test(ListOrders::class)->loadTable();
    $stats = Livewire::test(OrderStats::class);

    $page->callAction('create_calculation_entry', [
        'description' => '<b>Externe Kosten</b>',
        'quantity' => 3,
        'amount_net' => '12,50',
        'order_event_id' => $event->id,
        'department_id' => $department->id,
    ])
        ->assertHasNoActionErrors()
        ->assertDispatched('order-calculation-entries-changed')
        ->assertSee('<b>Externe Kosten</b>')
        ->assertSee('12,50 €')
        ->assertSee('37,50 €')
        ->assertDontSeeHtml('<b>Externe Kosten</b>');
    $stats->dispatch('order-calculation-entries-changed')->assertSee('37.50€');
    $this->assertDatabaseCount('orders', 0);

    $entry = OrderCalculationEntry::query()->sole();
    expect($entry->amount_net)->toBe('12.50')
        ->and($entry->quantity)->toBe(3)
        ->and($entry->order_event_id)->toBe($event->id)
        ->and($entry->department_id)->toBe($department->id);
    expect($event->delete())->toBeFalse();

    $colleague = User::factory()->create();
    $colleague->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => $role->id]);
    $this->actingAs($colleague);

    $page = Livewire::test(ListOrders::class)->loadTable()->assertCanSeeTableRecords([$entry]);
    $key = $page->instance()->getTableRecordKey($entry);
    $table = $page->instance()->getTable();
    $rowAction = $table->getRecordAction($entry);
    expect($table->getRecordUrl($entry))->toBeNull()
        ->and($rowAction)->toBe('edit_calculation_entry');

    $page->callAction(TestAction::make($rowAction)->table($key), [
        'description' => 'Gutschrift',
        'quantity' => 2,
        'amount_net' => '-2,25',
    ])
        ->assertHasNoActionErrors()
        ->assertSee('-4,50 €')
        ->assertDispatched('order-calculation-entries-changed');
    $entry->refresh();
    expect($entry->amount_net)->toBe('-2.25')->and($entry->quantity)->toBe(2);

    $page->callAction(TestAction::make('delete_calculation_entry')->table($key))->assertHasNoActionErrors();
    $this->assertModelMissing($entry);
});

test('the net total includes matching calculation entries once even without matching orders', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $event = OrderEvent::factory()->create();
    $otherEvent = OrderEvent::factory()->create(['is_active' => false]);
    $role = calculationRole(false);
    $user = $this->app['auth']->user();
    $user->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => $role->id]);
    $user->departmentMemberships()->create(['department_id' => $otherDepartment->id, 'role_id' => $role->id]);

    $order = Order::factory()->create(['department_id' => $department->id, 'order_event_id' => $event->id, 'amount' => 2, 'price_net' => 50]);
    $matchingEntries = OrderCalculationEntry::factory()->for($department)->for($event, 'event')->createMany([
        ['amount_net' => '12.50', 'quantity' => 2],
        ['amount_net' => '-2.25', 'quantity' => 3],
    ]);
    $otherEventEntry = OrderCalculationEntry::factory()->for($department)->for($otherEvent, 'event')->create(['amount_net' => 45]);
    $otherDepartmentEntry = OrderCalculationEntry::factory()->for($otherDepartment)->for($event, 'event')->create(['amount_net' => 30]);
    expect($otherEventEntry->fresh()->quantity)->toBe(1);
    OrderCalculationEntry::factory()->for($event, 'event')->create(['amount_net' => 200]);

    $filters = [
        'order_event_id' => ['value' => $event->id],
        'department_id' => ['values' => [$department->id]],
    ];
    Livewire::withoutLazyLoading()->test(OrderStats::class, ['tableFilters' => $filters])->assertSee('118.25€');
    Livewire::test(OrderStats::class, ['tableFilters' => $filters, 'tableSearch' => 'no matching order'])->assertSee('18.25€');
    Livewire::test(ListOrders::class)
        ->loadTable()
        ->filterTable('department_id', $filters['department_id'])
        ->assertCanSeeTableRecords([...$matchingEntries, $order])
        ->assertCanNotSeeTableRecords([$otherDepartmentEntry, $otherEventEntry])
        ->filterTable('order_event_id', ['value' => $otherEvent->id])
        ->assertCanSeeTableRecords([$otherEventEntry])
        ->assertCanNotSeeTableRecords([...$matchingEntries, $order]);

    $filters['order_event_id']['invert'] = true;
    Livewire::test(OrderStats::class, ['tableFilters' => $filters])->assertSee('45.00€');
    $filters['order_event_id']['invert'] = false;
    $filters['department_id']['invert'] = true;
    Livewire::test(OrderStats::class, ['tableFilters' => $filters])->assertSee('30.00€');
});

test('orders and calculation entries use the new default without mixing their amounts with historical currencies', function (): void {
    $department = Department::factory()->create();
    $event = OrderEvent::factory()->create();
    $user = auth()->user();
    $user->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => calculationRole(true)->id]);
    Order::factory()->create(['department_id' => $department->id, 'order_event_id' => $event->id, 'amount' => 1, 'price_net' => 50]);

    GeneralSettings::fake(['system_currency' => 'CHF']);

    $newOrder = Order::factory()->create(['department_id' => $department->id, 'order_event_id' => $event->id, 'amount' => 1, 'price_net' => 100]);
    $entry = OrderCalculationEntry::factory()->for($department)->for($event, 'event')->create(['amount_net' => '12.50']);
    $article = OrderArticle::factory()->create(['currency' => null]);

    expect($newOrder->currency)->toBe('CHF')->and($entry->currency)->toBe('CHF')->and($article->currency)->toBe('CHF');
    Livewire::withoutLazyLoading()->test(OrderStats::class)->assertSee('50.00€')->assertSee('112.50 CHF');
});

test('validates amounts and denies writes outside the writable departments or after rights are revoked', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $event = OrderEvent::factory()->create();
    $user = $this->app['auth']->user();
    $membership = $user->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => calculationRole(true)->id]);
    $readOnly = calculationRole(false);
    $user->departmentMemberships()->create(['department_id' => $otherDepartment->id, 'role_id' => $readOnly->id]);
    $entry = OrderCalculationEntry::factory()->for($department)->for($event, 'event')->create(['amount_net' => '18.30']);
    $readOnlyEntry = OrderCalculationEntry::factory()->for($otherDepartment)->for($event, 'event')->create();
    $data = ['description' => 'Externe Kosten', 'quantity' => 1.5, 'amount_net' => '10.123', 'order_event_id' => $event->id, 'department_id' => $department->id];

    Livewire::test(ListOrders::class)
        ->callAction('create_calculation_entry', $data)
        ->assertHasActionErrors(['amount_net', 'quantity']);
    Livewire::test(ListOrders::class)
        ->callAction('create_calculation_entry', [...$data, 'quantity' => 1, 'amount_net' => '10.00', 'department_id' => $otherDepartment->id])
        ->assertHasActionErrors(['department_id']);
    $this->assertDatabaseCount('order_calculation_entries', 2);

    $page = Livewire::test(ListOrders::class)->loadTable();
    $table = $page->instance()->getTable();
    expect($table->getRecordUrl($readOnlyEntry))->toBeNull()
        ->and($table->getRecordAction($readOnlyEntry))->toBeNull();
    $page->assertActionHidden(TestAction::make('edit_calculation_entry')->table($page->instance()->getTableRecordKey($readOnlyEntry)))
        ->mountAction(TestAction::make('edit_calculation_entry')->table($page->instance()->getTableRecordKey($entry)))
        ->fillForm(['description' => 'Geändert', 'amount_net' => '7.00'], 'mountedActionSchema0');
    $membership->update(['role_id' => $readOnly->id]);
    $page->callMountedAction();
    expect($entry->fresh()->amount_net)->toBe('18.30');
});

test('calculation rows share pagination with orders and cannot be used in order actions', function () {
    $department = Department::factory()->create();
    $event = OrderEvent::factory()->create();
    $this->app['auth']->user()->departmentMemberships()->create(['department_id' => $department->id, 'role_id' => calculationRole(true)->id]);
    $entry = OrderCalculationEntry::factory()->for($department)->for($event, 'event')->create(['amount_net' => '-15.50']);
    $orders = collect(range(1, 6))->map(fn (int $index): Order => Order::factory()->create([
        'name' => 'Bestellung '.$index,
        'department_id' => $department->id,
        'order_event_id' => $event->id,
        'amount' => 2,
        'price_net' => '5.75',
        'currency' => 'USD',
    ]));

    $page = Livewire::test(ListOrders::class)->loadTable()->sortTable('name')->set('tableRecordsPerPage', 5);
    $entryKey = $page->instance()->getTableRecordKey($entry);
    expect($page->instance()->getTable()->getRecordUrl($orders->first()))
        ->toBe(route('filament.app.resources.orders.view', ['record' => $orders->first()]));

    $page->assertCanSeeTableRecords([$entry, ...$orders->take(4)], inOrder: true)
        ->assertCanNotSeeTableRecords($orders->skip(4))
        ->assertTableColumnFormattedStateSet('unit_price_net', '5,75 $', $orders->first())
        ->assertTableColumnFormattedStateSet('price_net', '11,50 $', $orders->first())
        ->assertSee('-15,50 €')
        ->assertActionHidden(TestAction::make('approve')->table($entryKey))
        ->assertActionHidden(TestAction::make('edit')->table($entryKey))
        ->assertActionHidden(TestAction::make('edit_calculation_entry')->table($orders->first()));
    expect($page->instance()->getAllSelectableTableRecordKeys())->not->toContain($entryKey);

    $page->call('setPage', 2)
        ->assertCanSeeTableRecords($orders->skip(4), inOrder: true)
        ->assertCanNotSeeTableRecords([$entry, ...$orders->take(4)]);
});
