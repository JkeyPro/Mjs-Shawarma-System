<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAttempt extends Model
{
    protected $fillable = [
        'payment_id',
        'order_id',
        'method',
        'status',
        'submitted_amount',
        'gcash_reference',
        'evidence_metadata',
        'submitted_by_customer_profile_id',
        'submitted_by_employee_id',
        'submitted_at',
        'reviewed_by_employee_id',
        'reviewed_location_id',
        'reviewed_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'submitted_amount' => 'decimal:2',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
