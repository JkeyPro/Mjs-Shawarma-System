<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefundEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'refund_id',
        'from_status',
        'to_status',
        'actor_employee_id',
        'reason',
        'event_metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'event_metadata' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }
}
