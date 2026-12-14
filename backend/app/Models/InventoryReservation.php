<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryReservation extends Model
{
    protected $fillable = [
        'order_reference',
        'location_id',
        'mobile_cart_id',
        'ingredient_id',
        'reserved_quantity',
        'status',
        'reserved_at',
        'committed_at',
        'released_at',
        'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'reserved_quantity' => 'decimal:6',
            'reserved_at' => 'immutable_datetime',
            'committed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function mobileCart(): BelongsTo
    {
        return $this->belongsTo(MobileCart::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
