<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerAddress extends Model
{
    protected $fillable = [
        'customer_profile_id',
        'label',
        'recipient_full_name',
        'recipient_mobile_number',
        'full_address',
        'barangay_id',
        'landmark',
        'delivery_instructions',
        'latitude',
        'longitude',
        'map_pin_confirmed_at',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'map_pin_confirmed_at' => 'immutable_datetime',
        ];
    }

    public function customerProfile(): BelongsTo
    {
        return $this->belongsTo(CustomerProfile::class);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }
}
