<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeLocationAssignment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'employee_id',
        'location_id',
        'assigned_at',
        'revoked_at',
        'assigned_by_employee_id',
        'revoked_by_employee_id',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_by_employee_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'revoked_by_employee_id');
    }
}
