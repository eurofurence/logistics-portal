<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\Order;
use App\Models\OrderCalculationEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class OrderCalculationEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny', Order::class);
    }

    public function create(User $user, ?Department $department = null): bool
    {
        return $this->viewAny($user)
            && OrderCalculationEntry::writableDepartments($user)
                ->when($department !== null, fn (Builder $query): Builder => $query->whereKey($department->getKey()))
                ->exists();
    }

    public function update(User $user, OrderCalculationEntry $entry): bool
    {
        return $this->viewAny($user)
            && $entry->event()->exists()
            && OrderCalculationEntry::writableDepartments($user)->whereKey($entry->department_id)->exists();
    }

    public function delete(User $user, OrderCalculationEntry $entry): bool
    {
        return $this->update($user, $entry);
    }
}
