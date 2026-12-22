<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPromotion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'promotion_id',
        'code_snapshot',
        'name_snapshot',
        'type_snapshot',
        'discount_type_snapshot',
        'discount_value_snapshot',
        'eligible_subtotal_snapshot',
        'discount_amount_snapshot',
        'eligible_product_ids_snapshot',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'discount_value_snapshot' => 'decimal:2',
            'eligible_subtotal_snapshot' => 'decimal:2',
            'discount_amount_snapshot' => 'decimal:2',
            'eligible_product_ids_snapshot' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }
}
