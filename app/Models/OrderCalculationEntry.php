<?php

namespace App\Models;

use App\Settings\GeneralSettings;
use Database\Factories\OrderCalculationEntryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderCalculationEntry extends Model
{
    /** @use HasFactory<OrderCalculationEntryFactory> */
    use HasFactory;

    protected $fillable = ['order_event_id', 'department_id', 'description', 'quantity', 'amount_net'];

    protected static function booted(): void
    {
        static::creating(function (self $entry): void {
            $entry->currency ??= app(GeneralSettings::class)->system_currency;
        });
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'amount_net' => 'decimal:2'];
    }

    public function totalNet(): float
    {
        return $this->quantity * (float) $this->amount_net;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(OrderEvent::class, 'order_event_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public static function visibleDepartments(User $user): Builder
    {
        return Department::query()->when(
            ! $user->can('can-see-all-orders'),
            fn (Builder $query): Builder => $query->whereKey($user->getDepartmentsWithPermission('view-Order')->pluck('id')->all()),
        );
    }

    public static function writableDepartments(User $user): Builder
    {
        return self::visibleDepartments($user)->when(
            ! $user->can('can-create-orders-for-other-departments'),
            fn (Builder $query): Builder => $query->whereKey($user->getDepartmentsWithPermission('create-Order')->pluck('id')->all()),
        );
    }
}
