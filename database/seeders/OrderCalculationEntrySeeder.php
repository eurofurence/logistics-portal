<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\OrderCalculationEntry;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class OrderCalculationEntrySeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $user = User::factory()->create();
        $department = Department::factory()->create();
        $event = OrderEvent::factory()->create([
            'is_active' => false,
            'added_by' => $user->id,
            'edited_by' => $user->id,
        ]);

        OrderCalculationEntry::factory()
            ->for($department)
            ->for($event, 'event')
            ->createMany([
                ['description' => 'Zusatzkosten', 'amount_net' => '125.00'],
                ['description' => 'Gutschrift', 'amount_net' => '-25.00'],
            ]);
    }
}
