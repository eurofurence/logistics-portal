<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\OrderCalculationEntry;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderCalculationEntry>
 */
class OrderCalculationEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'department_id' => Department::factory(),
            'order_event_id' => OrderEvent::factory()->state([
                'is_active' => false,
                'added_by' => User::factory(),
                'edited_by' => User::factory(),
            ]),
            'description' => fake()->words(3, true),
            'amount_net' => fake()->randomFloat(2, -500, 500),
        ];
    }
}
