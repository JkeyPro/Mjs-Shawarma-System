<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DeliveryZone extends Model
{
    protected $fillable = [
        'name',
        'fixed_delivery_fee',
        'is_active',
        'created_by_employee_id',
        'updated_by_employee_id',
    ];

    protected function casts(): array
    {
        return [
            'fixed_delivery_fee' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function barangays(): BelongsToMany
    {
        return $this->belongsToMany(Barangay::class, 'delivery_zone_barangays')
            ->withPivot('assigned_by_employee_id')
            ->withTimestamps();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by_employee_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'updated_by_employee_id');
    }
}
