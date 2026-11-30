<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryVerificationReview extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'delivery_verification_id',
        'manager_employee_id',
        'decision',
        'reason',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function verification(): BelongsTo
    {
        return $this->belongsTo(DeliveryVerification::class, 'delivery_verification_id');
    }
}
