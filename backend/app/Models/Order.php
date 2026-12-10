<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $fillable = [
        'order_number',
        'order_channel',
        'customer_profile_id',
        'assigned_location_id',
        'assigned_mobile_cart_id',
        'customer_address_id',
        'status',
        'payment_status',
        'subtotal_snapshot',
        'product_discount_snapshot',
        'delivery_fee_snapshot',
        'free_delivery_discount_snapshot',
        'final_total_snapshot',
        'gcash_deadline_at',
        'submitted_at',
        'completed_at',
        'cancelled_at',
        'expired_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_snapshot' => 'decimal:2',
            'product_discount_snapshot' => 'decimal:2',
            'delivery_fee_snapshot' => 'decimal:2',
            'free_delivery_discount_snapshot' => 'decimal:2',
            'final_total_snapshot' => 'decimal:2',
            'gcash_deadline_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
        ];
    }

    public function customerProfile(): BelongsTo
    {
        return $this->belongsTo(CustomerProfile::class);
    }

    public function assignedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'assigned_location_id');
    }

    public function assignedMobileCart(): BelongsTo
    {
        return $this->belongsTo(MobileCart::class, 'assigned_mobile_cart_id');
    }

    public function customerAddress(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class);
    }

    public function deliveryAddressSnapshot(): HasOne
    {
        return $this->hasOne(OrderDeliveryAddressSnapshot::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function assignmentHistory(): HasMany
    {
        return $this->hasMany(OrderAssignmentHistory::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function promotions(): HasMany
    {
        return $this->hasMany(OrderPromotion::class);
    }

    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class)->orderBy('attempt_number');
    }

    public function deliveryVerifications(): HasMany
    {
        return $this->hasMany(DeliveryVerification::class);
    }

    public function posCashReturns(): HasMany
    {
        return $this->hasMany(PosCashReturn::class, 'order_id');
    }
}
