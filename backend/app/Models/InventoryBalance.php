<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBalance extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'inventory_account_id',
        'ingredient_id',
        'on_hand_quantity',
        'reserved_quantity',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'on_hand_quantity' => 'decimal:6',
            'reserved_quantity' => 'decimal:6',
            'updated_at' => 'immutable_datetime',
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
