<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    protected $table = 'locations';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'closed_at' => 'immutable_datetime',
            'routing_coordinates_confirmed_at' => 'immutable_datetime',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
        ];
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(CartDeployment::class);
    }

    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeLocationAssignment::class);
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(
            Employee::class,
            'employee_location_assignments',
            'location_id',
            'employee_id'
        )->withPivot(['assigned_at', 'revoked_at', 'assigned_by_employee_id'])
            ->wherePivotNull('revoked_at');
    }

    public function inventoryAccounts(): HasMany
    {
        return $this->hasMany(InventoryAccount::class);
    }

    public function inventoryReservations(): HasMany
    {
        return $this->hasMany(InventoryReservation::class);
    }
}
