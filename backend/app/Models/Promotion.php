<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Promotion extends Model
{
    protected $fillable = [
        'code',
        'name',
        'type',
        'discount_type',
        'discount_value',
        'maximum_discount',
        'minimum_eligible_subtotal',
        'total_usage_limit',
        'per_customer_usage_limit',
        'customer_scope',
        'starts_at',
        'ends_at',
        'is_active',
        'online_only',
        'created_by_employee_id',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'maximum_discount' => 'decimal:2',
            'minimum_eligible_subtotal' => 'decimal:2',
            'total_usage_limit' => 'integer',
            'per_customer_usage_limit' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'is_active' => 'boolean',
            'online_only' => 'boolean',
        ];
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'promotion_products');
    }

    public function eligibleCustomers(): BelongsToMany
    {
        return $this->belongsToMany(CustomerProfile::class, 'promotion_customers');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(PromotionUsage::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by_employee_id');
    }
}
