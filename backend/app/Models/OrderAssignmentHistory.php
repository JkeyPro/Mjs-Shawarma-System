<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderAssignmentHistory extends Model
{
    public $timestamps = false;

    protected $table = 'order_assignment_history';

    protected $fillable = [
        'order_id',
        'previous_location_id',
        'previous_mobile_cart_id',
        'new_location_id',
        'new_mobile_cart_id',
        'inventory_account_id',
        'manager_employee_id',
        'assigned_by_employee_id',
        'assignment_method',
        'provider',
        'routing_profile',
        'returned_road_distance_meters',
        'reason',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'returned_road_distance_meters' => 'decimal:3',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
