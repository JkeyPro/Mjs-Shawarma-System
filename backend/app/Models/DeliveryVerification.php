<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DeliveryVerification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'delivery_attempt_id',
        'verification_type',
        'contact_method',
        'recorded_by_employee_id',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(DeliveryAttempt::class, 'delivery_attempt_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(DeliveryVerificationReview::class);
    }
}
