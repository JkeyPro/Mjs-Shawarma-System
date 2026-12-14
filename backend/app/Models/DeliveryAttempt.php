<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DeliveryAttempt extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'attempt_number',
        'outcome',
        'failure_reason',
        'recorded_by_employee_id',
        'recorded_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function contractorAssignment(): HasOne
    {
        return $this->hasOne(DeliveryContractorAssignment::class);
    }
}
