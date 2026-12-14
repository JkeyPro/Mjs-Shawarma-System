<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryContractorAssignment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'delivery_attempt_id',
        'order_id',
        'contractor_full_name',
        'contractor_mobile_number',
        'vehicle_type',
        'vehicle_plate_number',
        'assigning_employee_id',
        'assigned_at',
        'pickup_recorded_by_employee_id',
        'pickup_recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
            'pickup_recorded_at' => 'immutable_datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(DeliveryAttempt::class, 'delivery_attempt_id');
    }

    public function assigningEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigning_employee_id');
    }
}
