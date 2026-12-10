<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransaction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'inventory_account_id',
        'ingredient_id',
        'order_reference',
        'transaction_type',
        'quantity_change',
        'on_hand_before',
        'on_hand_after',
        'reserved_before',
        'reserved_after',
        'actor_type',
        'actor_id',
        'occurred_at',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'quantity_change' => 'decimal:6',
            'on_hand_before' => 'decimal:6',
            'on_hand_after' => 'decimal:6',
            'reserved_before' => 'decimal:6',
            'reserved_after' => 'decimal:6',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function inventoryAccount(): BelongsTo
    {
        return $this->belongsTo(InventoryAccount::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
