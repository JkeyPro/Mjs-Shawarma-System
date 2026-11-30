<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Refund extends Model
{
    protected $fillable = [
        'payment_id',
        'order_id',
        'status',
        'amount',
        'reason',
        'requested_by_employee_id',
        'requested_at',
        'reviewed_by_employee_id',
        'reviewed_at',
        'processing_started_at',
        'refunded_at',
        'actual_gcash_refund_reference',
        'completion_evidence_metadata',
        'completed_by_employee_id',
        'failed_at',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'requested_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'processing_started_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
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

    public function events(): HasMany
    {
        return $this->hasMany(RefundEvent::class);
    }
}
