<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MobileCart extends Model
{
    protected $table = 'mobile_carts';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status_changed_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
            'routing_coordinates_confirmed_at' => 'immutable_datetime',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
        ];
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(CartDeployment::class);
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
