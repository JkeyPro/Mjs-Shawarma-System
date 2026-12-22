<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosCashReturn extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'payment_id',
        'amount',
        'reason',
        'returned_by_employee_id',
        'returned_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'returned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'returned_by_employee_id');
    }
}
