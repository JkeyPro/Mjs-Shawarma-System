<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = [
        'user_id',
        'employee_number',
        'full_name',
        'mobile_number',
        'hired_at',
        'terminated_at',
        'must_change_password',
    ];

    protected function casts(): array
    {
        return [
            'hired_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime',
            'must_change_password' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'employee_roles');
    }

    public function locationAssignments(): HasMany
    {
        return $this->hasMany(EmployeeLocationAssignment::class);
    }

    public function activeLocationAssignments(): HasMany
    {
        return $this->hasMany(EmployeeLocationAssignment::class)
            ->whereNull('revoked_at');
    }

    public function roleHistory(): HasMany
    {
        return $this->hasMany(EmployeeRoleHistory::class)->orderByDesc('occurred_at');
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(
            Location::class,
            'employee_location_assignments',
            'employee_id',
            'location_id'
        )->withPivot(['assigned_at', 'revoked_at', 'assigned_by_employee_id'])
            ->wherePivotNull('revoked_at');
    }

    public function hasRole(string $roleName): bool
    {
        return $this->roles()->where('name', $roleName)->exists();
    }

    public function hasPermission(string $permissionName): bool
    {
        return $this->roles()
            ->whereHas('permissions', function ($query) use ($permissionName): void {
                $query->where('name', $permissionName);
            })
            ->exists();
    }

    public function isAssignedToLocation(int|string $locationId): bool
    {
        return $this->activeLocationAssignments()
            ->where('location_id', $locationId)
            ->exists();
    }
}
